"""運航状況テキストからの港別情報の抽出（research R4）。"""

import pytest
from bs4 import BeautifulSoup

from scraper.db.models import Port
from scraper.utils.port_notice import (
    detail_body,
    extract_notice_text,
    extract_port_notices,
)
from scraper.utils.ports import PortResolver
from tests.conftest import PORTS, read_fixture


@pytest.fixture
def resolver():
    return PortResolver(
        [Port(id=i, name=n, aliases=a) for i, (n, a, _) in enumerate(PORTS, start=1)]
    )


def _names(notices, resolver):
    by_id = {p.id: p.name for p in resolver.ports}
    return {by_id[n.port_id]: n for n in notices}


def test_normal_detail_page_has_no_notices(resolver):
    """平常時の詳細ページ（定型の注意書きを含む全文）では誤検出しない。"""
    html = read_fixture("marue/ship_detail_normal.html")
    text = extract_notice_text("通常運航致しております。", html)
    assert "台風の影響や" not in text
    assert "平土野" not in text
    assert extract_port_notices(text, resolver) == []


def test_normal_detail_full_text_has_no_notices(resolver):
    """念のため、注意書きまで含めたページ全文でも0件（仮定・案内の文を除外できている）。"""
    archive = BeautifulSoup(
        read_fixture("marue/ship_detail_normal.html"), "lxml"
    ).select_one("div.status-archive")
    full = "\n".join(p.get_text(" ", strip=True) for p in archive.find_all("p"))
    assert "港変更" in full and "抜港" in full
    assert extract_port_notices(full, resolver) == []


def test_body_is_taken_up_to_boilerplate():
    html = read_fixture("marue/ship_detail_normal.html").replace(
        "<p>通常運航致しております。</p>",
        "<p>気象荒天のため条件付運航。</p><p>与論港は抜港となります。</p>",
        1,
    )
    text = extract_notice_text("抜粋", html)
    assert text.splitlines() == [
        "抜粋",
        "気象荒天のため条件付運航。",
        "与論港は抜港となります。",
    ]


def test_body_is_taken_to_the_end_when_boilerplate_marker_missing():
    """定型の注意書きが無いページは status-archive の終わりまで読む。"""
    html = (
        "<div class='status-archive'><h4>見出し</h4><p>和泊港は条件付寄港。</p></div>"
        "<p>外の段落</p>"
    )
    assert extract_notice_text("抜粋", html) == "抜粋\n和泊港は条件付寄港。"
    assert extract_notice_text("抜粋", None) == "抜粋"


def test_excerpt_only_when_detail_has_no_heading():
    html = "<div class='status-archive'><p>和泊港は条件付寄港。</p></div>"
    assert extract_notice_text("抜粋", html) == "抜粋"


def test_skip_ports_on_detail_page_without_boilerplate_20261220(resolver):
    """保存版 2026-12-20：あけぼの 12/19 鹿児島発下りは亀徳・和泊・与論・本部が抜港、名瀬が条件付。

    この日の詳細ページには定型の注意書き（「台風の影響や」）が無い。
    """
    html = read_fixture("marue/ship_detail_akebono_20261220.html")
    assert "台風の影響や" not in html
    text = extract_notice_text(
        "■12月19日（土）下り便…スケジュール変更と条件付き運航", html
    )

    notices = _names(extract_port_notices(text, resolver), resolver)

    assert {name: n.kind for name, n in notices.items()} == {
        "亀徳": "skip",
        "和泊": "skip",
        "与論": "skip",
        "本部": "skip",
        "名瀬": "conditional",
    }


@pytest.mark.parametrize(
    "text", ["条件付寄港地: 和泊港、与論港", "和泊港・与論港は条件付寄港。"]
)
def test_conditional_ports(resolver, text):
    found = _names(extract_port_notices(text, resolver), resolver)
    assert set(found) == {"和泊", "与論"}
    assert all(n.kind == "conditional" for n in found.values())
    assert all(n.sentence for n in found.values())


def test_skip_port(resolver):
    found = _names(extract_port_notices("与論港は抜港", resolver), resolver)
    assert set(found) == {"与論"}
    assert found["与論"].kind == "skip"


def test_port_change(resolver):
    found = _names(
        extract_port_notices("亀徳港から平土野港へ港変更", resolver), resolver
    )
    assert set(found) == {"亀徳"}
    assert found["亀徳"].kind == "change"
    assert found["亀徳"].change_to == "平土野港"


def test_hypothetical_sentence_is_ignored(resolver):
    assert (
        extract_port_notices("港変更がある場合、亀徳港から平土野港になります", resolver)
        == []
    )
    assert extract_port_notices("与論港は抜港になる可能性があります。", resolver) == []


def test_skip_wins_over_conditional_for_same_port(resolver):
    found = _names(
        extract_port_notices("与論港は条件付寄港。与論港は抜港。", resolver), resolver
    )
    assert found["与論"].kind == "skip"


def test_mixed_kinds_in_one_sentence(resolver):
    found = _names(
        extract_port_notices("与論港は抜港、和泊港は条件付寄港", resolver), resolver
    )
    assert found["与論"].kind == "skip"
    assert found["和泊"].kind == "conditional"


def test_ports_not_on_route_only(resolver):
    assert extract_port_notices("茶花港は抜港", resolver) == []


@pytest.mark.parametrize(
    "text,expected",
    [
        ("10月1日鹿児島新港発のフェリー波之上は与論港を抜港致します", {"与論": "skip"}),
        ("本日那覇港発の便は名瀬港から古仁屋港へ変更", {"名瀬": "change"}),
        ("那覇港向けの便は和泊港に条件付寄港します", {"和泊": "conditional"}),
        ("鹿児島行きの便は与論港は抜港", {"与論": "skip"}),
        # 港名と「発」のあいだに時刻があっても便の説明（保存版 2026-11-04 の抜粋）
        ("■11月4日(水)那覇港07：00発/上り便…条件付き運航", {}),
        ("那覇港 07:00発の便は与論港に条件付寄港", {"与論": "conditional"}),
        ("那覇港7時発の便は与論港に条件付寄港", {"与論": "conditional"}),
    ],
)
def test_voyage_description_ports_are_not_targets(resolver, text, expected):
    """「〇〇港発の便」のように便を説明しているだけの港には判定を付けない。"""
    found = _names(extract_port_notices(text, resolver), resolver)
    assert {name: n.kind for name, n in found.items()} == expected


@pytest.mark.parametrize(
    "text,expected",
    [
        (
            "鹿児島新港を出港し、名瀬港・亀徳港に寄港後、与論港は抜港して那覇港へ向かいます。",
            {"与論": "skip"},
        ),
        ("与論港は抜港して那覇港へ向かいます", {"与論": "skip"}),
        (
            "和泊港、与論港は条件付寄港となります",
            {"和泊": "conditional", "与論": "conditional"},
        ),
        (
            "条件付寄港地: 和泊港、与論港、亀徳港",
            {"和泊": "conditional", "与論": "conditional", "亀徳": "conditional"},
        ),
        ("名瀬港に寄港後、和泊港は条件付寄港", {"和泊": "conditional"}),
        ("港変更：亀徳港から平土野港へ", {"亀徳": "change"}),
    ],
)
def test_only_ports_tied_to_keyword_are_targets(resolver, text, expected):
    """キーワードと結びついた港だけを対象にし、航路の説明に出てくるだけの港は判定しない。"""
    found = _names(extract_port_notices(text, resolver), resolver)
    assert {name: n.kind for name, n in found.items()} == expected


@pytest.mark.parametrize(
    "text,expected",
    [
        ("鹿児島航路は気象荒天のため条件付運航となります", {}),
        ("鹿児島新港を出港後亀徳港から平土野港へ", {"亀徳": ("change", "平土野港")}),
        ("鹿児島新港を出港後与論港は抜港", {"与論": ("skip", None)}),
        (
            "名瀬港と亀徳港は条件付寄港",
            {"名瀬": ("conditional", None), "亀徳": ("conditional", None)},
        ),
        (
            "条件付寄港地: 和泊港・与論港",
            {"和泊": ("conditional", None), "与論": ("conditional", None)},
        ),
    ],
)
def test_keyword_targets_only_adjacent_ports(resolver, text, expected):
    """キーワードの直前（無ければ直後）の港と、それに列挙でつながる港だけを対象にする。"""
    found = _names(extract_port_notices(text, resolver), resolver)
    assert {name: (n.kind, n.change_to) for name, n in found.items()} == expected


# ---------------------------------------------------------------------------
# 抜港の言い回し・括弧書き（specs/9-marue-port-skip research R2・R3）
# ---------------------------------------------------------------------------


@pytest.mark.parametrize(
    "text",
    [
        "与論港には寄港いたしません。",
        "与論港には寄港致しません。",
        "与論港には寄港しません。",
        "与論港への寄港を取りやめます。",
        "与論港への寄港を取り止めます。",
        "与論港の寄港は見合わせます。",
        "与論港は寄港中止。",
    ],
)
def test_skip_expressions(resolver, text):
    notices = _names(extract_port_notices(text, resolver), resolver)
    assert list(notices) == ["与論"]
    assert notices["与論"].kind == "skip"


@pytest.mark.parametrize(
    "text",
    [
        "※和泊港(沖永良部島)・与論港(与論島)には寄港いたしません。",
        "※和泊港（沖永良部島）・与論港（与論島）には寄港いたしません。",
    ],
)
def test_skip_list_with_parentheses(resolver, text):
    notices = _names(extract_port_notices(text, resolver), resolver)
    assert set(notices) == {"和泊", "与論"}
    assert all(n.kind == "skip" for n in notices.values())
    assert all(
        n.sentence == text.rstrip("。") for n in notices.values()
    )  # 括弧を残した元の文


def test_comma_inside_parentheses_does_not_split_clause(resolver):
    text = "スケジュール変更および条件付き運航(港変更や抜港、入出港時間などの変更を含む)といたします"
    assert extract_port_notices(text, resolver) == []


@pytest.mark.parametrize(
    "text",
    [
        "天候により与論港に寄港しない場合があります。",
        "与論港に寄港しないことがあります。",
    ],
)
def test_hypothetical_skip_is_ignored(resolver, text):
    assert extract_port_notices(text, resolver) == []


def test_skip_wins_over_conditional_and_same_port_is_one_notice(resolver):
    text = "※条件付寄港地 : 与論港。\n10月6日(火)与論港 抜港。\n与論港には寄港いたしません。"
    notices = extract_port_notices(text, resolver)
    assert len(notices) == 1
    assert notices[0].kind == "skip"


def test_skip_inside_parentheses_is_not_picked_up(resolver):
    """括弧の中は読まない（取りこぼし優先。拾えなくても船のステータスで出る）。"""
    assert extract_port_notices("条件付運航（与論港は抜港）", resolver) == []


@pytest.mark.parametrize(
    "text",
    [
        "・条件付寄港地 : 徳之島(亀徳港)、沖永良部島(和泊港)、与論島(与論港)",
        "・条件付寄港地 : 徳之島（亀徳港）、沖永良部島（和泊港）、与論島（与論港）",
        "・条件付寄港地 : 徳之島(亀徳港)・沖永良部島(和泊港)・与論島(与論港)",
    ],
)
def test_conditional_list_with_island_then_port_in_parentheses(resolver, text):
    """「島名(港名)」の書き方でも括弧の中の港を拾う（括弧の外の島名は読まない）。"""
    notices = _names(extract_port_notices(text, resolver), resolver)
    assert set(notices) == {"亀徳", "和泊", "与論"}
    assert all(n.kind == "conditional" for n in notices.values())
    assert all(n.sentence == text for n in notices.values())  # 括弧を残した元の文


def _naminoue_with_boilerplate() -> str:
    """臨時便の詳細ページ（保存版 2026-10-26）の status-archive の最後に定型の注意書きを足す。"""
    html = read_fixture("marue/ship_detail_naminoue_20261026.html")
    anchor = "(西川運輸)</u></p>"
    assert html.count(anchor) == 1
    return html.replace(
        anchor, anchor + "<p>台風の影響や荒天の場合は欠航となる場合があります。</p>"
    )


def test_extra_voyage_announcement_is_not_read_as_port_notice(resolver):
    """FR-015：臨時便の「寄港いたしません」は、定期便の抜港として読まない。"""
    html = _naminoue_with_boilerplate()
    assert "台風の影響や" in html

    text = extract_notice_text("", html)

    assert "気象・海象荒天の影響により" in text
    assert "【欠航】" in text
    for dropped in ("【臨時便", "寄港いたしません", "乗船手続き", "13時00分"):
        assert dropped not in text, dropped
    assert extract_port_notices(text, resolver) == []


def test_extra_voyage_skipping_does_not_hide_the_boilerplate_marker():
    """【臨時便】の直後に定型の注意書きが来ても、本文を返す（マーカーを飛ばさない）。"""
    html = (
        '<div class="status-archive"><h4>x</h4>'
        "<p>本文です。</p><p>【臨時便(上り)】</p>"
        "<p>10月28日(水)那覇港　05:00(出港)</p>"
        "<p>台風の影響や荒天の場合は…</p></div>"
    )

    assert extract_notice_text("", html) == "本文です。"


def test_heading_line_is_joined_with_next_line(resolver):
    """「・条件付寄港地 :」の見出しの行は、次の行（港の列挙）とつなげて読む。"""
    text = "・条件付寄港地 :\n11月4日(水)07:00那覇発/上り便　与論港(与論島)、和泊港(沖永良部島)、亀徳港(徳之島)"

    notices = _names(extract_port_notices(text, resolver), resolver)

    assert set(notices) == {"与論", "和泊", "亀徳"}
    assert all(n.kind == "conditional" for n in notices.values())
    assert all(n.sentence.startswith("・条件付寄港地 :") for n in notices.values())


def test_empty_heading_followed_by_heading_is_dropped(resolver):
    """中身が空の見出し（「・抜港地 :」）のすぐ後ろが見出しなら、前の見出しはつながない。"""
    text = "・抜港地 :\n・条件付寄港地 :\n与論港、和泊港"

    notices = _names(extract_port_notices(text, resolver), resolver)

    assert {name: n.kind for name, n in notices.items()} == {
        "与論": "conditional",
        "和泊": "conditional",
    }


def test_conditional_ports_on_detail_page_20261104(resolver):
    """保存版 2026-11-04：波之上の 11/4 那覇発上りは与論・和泊・亀徳が条件付寄港（那覇は便の説明）。"""
    text = extract_notice_text(
        "■11月4日(水)那覇港07：00発/上り便…条件付き運航",
        read_fixture("marue/ship_detail_naminoue_20261104.html"),
    )

    notices = _names(extract_port_notices(text, resolver), resolver)

    assert {name: n.kind for name, n in notices.items()} == {
        "与論": "conditional",
        "和泊": "conditional",
        "亀徳": "conditional",
    }


def test_amami_extra_voyage_section_is_not_read_as_port_notice(resolver):
    """奄美海運の《臨時便運航》（2026-12-30）の喜界折り返しの時刻は港別情報にしない。欠航の案内は読む。"""
    html = read_fixture("amami/ship_detail_amami_20261230.html")

    text = detail_body(html)

    assert "海上荒天が予想される為" in text
    for dropped in ("《臨時便運航》", "喜界折り返し", "22:20発", "9:30着"):
        assert dropped not in text, dropped
    assert extract_port_notices(text, resolver) == []
