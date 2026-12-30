"""
AmamiKaiun（奄美海運）スクレイパーのテスト（specs/20-amami-kaiun-route）。

公式ページは 2026-11-24 に保存した fixture（tests/fixtures/amami/）を使う。便検索は marue のテストと同じく
実際の検索結果ページの tbody を差し替えて作る。
"""

import re
from contextlib import ExitStack, contextmanager
from dataclasses import replace
from datetime import date, datetime
from unittest.mock import patch

import pytest
import requests
import responses as resp_mock
from sqlalchemy import select

from scraper.db.models import (
    DepartureStatus,
    OperationStatusEnum,
    Route,
    ScraperLog,
    ScraperStatusEnum,
)
from scraper.scrapers import SCRAPER_REGISTRY
from scraper.scrapers.amami_kaiun import AmamiKaiun
from scraper.scrapers.marue_ferry import MarueFerry
from tests.conftest import read_fixture, setup_port_master
from tests.test_marue_ferry import fixed_now, mock_search, search_calls, search_html

NOW = datetime(2026, 11, 24, 12, 0)
AMAMI_URL = "https://www.aline-ferry.com/amami/"
AMAMI_DETAIL = "https://www.aline-ferry.com/status/route-amami/ferry-amami/29552/"
KIKAI_DETAIL = "https://www.aline-ferry.com/status/route-amami/ferry-kikai/29555/"

# 港コード
KAGOSHIMA, KIKAI, NAZE, KONIYA, HETONO = "50", "75", "70", "77", "79"

D1124 = "2026年11月24日"
D1125 = "2026年11月25日"

AMAMI_EXCERPT = "11/23(月)鹿児島発　下り便　　11/24(火)平土野発　上り便　　　欠航"
KIKAI_EXCERPT = (
    "11/24(火)鹿児島発/下り便　11/25(水)平土野発/上り便　平土野港(徳之島)条件付き運航"
)


@pytest.fixture(autouse=True)
def no_sleep():
    with patch("scraper.scrapers.marue_ferry.fetch.time.sleep") as sleep:
        yield sleep


@contextmanager
def amami_now(now: datetime = NOW):
    """marue_ferry と amami_kaiun の date.today() / datetime.now() を固定する。"""

    class _Date(date):
        @classmethod
        def today(cls):
            return now.date()

    with ExitStack() as stack:
        stack.enter_context(fixed_now(now))
        stack.enter_context(patch("scraper.scrapers.amami_kaiun.date", _Date))
        yield


def amami(ship, dep, arr):
    return (ship, dep, arr, "奄美海運")


def amami_html(**ships: tuple[list[str], str]) -> str:
    """保存した /amami/ の船ブロックのタグと抜粋を差し替える。ships は 船名=(タグの一覧, 抜粋)。"""
    html = read_fixture("amami/amami_20261124.html")
    for ship, (tags, excerpt) in ships.items():
        spans = "".join(f"<span>{t}</span>" for t in tags)
        pattern = (
            rf'({re.escape(ship)}</div>.*?<div class="tag-list">).*?(</div>\s*'
            rf'<div class="situation-excerpt">).*?(</div>)'
        )
        html, n = re.subn(
            pattern, rf"\g<1>{spans}\g<2>{excerpt}\g<3>", html, count=1, flags=re.S
        )
        assert n == 1, ship
    return html


def mock_amami(html: str | None = None):
    resp_mock.add(
        resp_mock.GET, AMAMI_URL, body=html or read_fixture("amami/amami_20261124.html")
    )
    resp_mock.add(
        resp_mock.GET,
        AMAMI_DETAIL,
        body=read_fixture("amami/ship_detail_amami_20261124.html"),
    )
    resp_mock.add(
        resp_mock.GET,
        KIKAI_DETAIL,
        body=read_fixture("amami/ship_detail_kikai_20261124.html"),
    )


# 2026-11-24 の便（時刻は公式の時刻表どおり）
# - フェリーきかい：11/24 鹿児島発の下り便（11/25 平土野着）、11/25 平土野発の上り便（11/26 鹿児島着）
# - フェリーあまみ：11/24 平土野発の上り便（11/25 鹿児島着）
SEARCHES = {
    (KAGOSHIMA, HETONO, D1124): search_html(
        [amami("フェリーきかい", "2026年11月24日 17:30", "2026年11月25日 12:20")]
    ),
    (KIKAI, HETONO, D1125): search_html(
        [amami("フェリーきかい", "2026年11月25日 05:00", "2026年11月25日 12:20")]
    ),
    (NAZE, HETONO, D1125): search_html(
        [amami("フェリーきかい", "2026年11月25日 07:30", "2026年11月25日 12:20")]
    ),
    (KONIYA, HETONO, D1125): search_html(
        [amami("フェリーきかい", "2026年11月25日 10:00", "2026年11月25日 12:20")]
    ),
    (HETONO, KAGOSHIMA, D1124): search_html(
        [amami("フェリーあまみ", "2026年11月24日 12:50", "2026年11月25日 08:30")]
    ),
    (KONIYA, KAGOSHIMA, D1124): search_html(
        [amami("フェリーあまみ", "2026年11月24日 15:30", "2026年11月25日 08:30")]
    ),
    (NAZE, KAGOSHIMA, D1124): search_html(
        [amami("フェリーあまみ", "2026年11月24日 18:20", "2026年11月25日 08:30")]
    ),
    (KIKAI, KAGOSHIMA, D1124): search_html(
        [amami("フェリーあまみ", "2026年11月24日 21:00", "2026年11月25日 08:30")]
    ),
    (HETONO, KAGOSHIMA, D1125): search_html(
        [amami("フェリーきかい", "2026年11月25日 12:50", "2026年11月26日 08:30")]
    ),
    (KONIYA, KAGOSHIMA, D1125): search_html(
        [amami("フェリーきかい", "2026年11月25日 15:30", "2026年11月26日 08:30")]
    ),
    (NAZE, KAGOSHIMA, D1125): search_html(
        [amami("フェリーきかい", "2026年11月25日 18:20", "2026年11月26日 08:30")]
    ),
    (KIKAI, KAGOSHIMA, D1125): search_html(
        [amami("フェリーきかい", "2026年11月25日 21:00", "2026年11月26日 08:30")]
    ),
}


@pytest.fixture
def amami_with_ports(db_session, marue_ferry_company, amami_kaiun_company):
    ports = setup_port_master(db_session, marue_ferry_company, amami_kaiun_company)
    return amami_kaiun_company, ports


def routes_of(db_session, company):
    routes = (
        db_session.execute(select(Route).where(Route.ferry_company_id == company.id))
        .scalars()
        .all()
    )
    return next(r for r in routes if r.origin_port == "鹿児島"), next(
        r for r in routes if r.origin_port == "平土野"
    )


def run_amami(db_session, company_id):
    scraper = AmamiKaiun(db_session, company_id)
    with amami_now():
        records = scraper.parse(scraper.fetch())
        departures = scraper.parse_departures()
    return scraper, records, departures


def find(departures, route, port, d):
    rows = [
        r
        for r in departures
        if r["route_id"] == route.id
        and r["port_id"] == port.id
        and r["departure_date"] == d
    ]
    assert len(rows) == 1, rows
    return rows[0]


# ---------------------------------------------------------------------------
# 抜粋の便の行（research R5）
# ---------------------------------------------------------------------------


@pytest.fixture
def scraper(db_session, amami_with_ports):
    company, _ = amami_with_ports
    s = AmamiKaiun(db_session, company.id)
    s._valid_date = date(2026, 11, 24)
    return s


def test_parse_two_voyages_one_status(scraper):
    voyages = scraper._parse_voyages(AMAMI_EXCERPT)
    assert [(v.departure_date, v.direction, v.status) for v in voyages] == [
        (date(2026, 11, 23), "下り", OperationStatusEnum.cancelled),
        (date(2026, 11, 24), "上り", OperationStatusEnum.cancelled),
    ]
    assert all(v.conditional_ports == frozenset() for v in voyages)
    assert not any(v.from_midway for v in voyages)


def test_parse_conditional_with_port(scraper, amami_with_ports):
    _, ports = amami_with_ports
    voyages = scraper._parse_voyages(KIKAI_EXCERPT)
    assert [(v.departure_date, v.direction) for v in voyages] == [
        (date(2026, 11, 24), "下り"),
        (date(2026, 11, 25), "上り"),
    ]
    for v in voyages:
        assert v.status == OperationStatusEnum.delayed
        assert v.conditional
        assert v.conditional_ports == frozenset({ports["平土野"].id})


def test_parse_status_per_voyage(scraper):
    voyages = scraper._parse_voyages(
        "11/24(火)鹿児島発/下り便 欠航　11/25(水)平土野発/上り便 条件付運航"
    )
    assert [(v.direction, v.status) for v in voyages] == [
        ("下り", OperationStatusEnum.cancelled),
        ("上り", OperationStatusEnum.delayed),
    ]
    assert voyages[1].conditional_ports == frozenset()


def test_parse_marue_style_uses_parent(scraper):
    voyages = scraper._parse_voyages(
        "■11月23日(月)鹿児島新港18：00発/下り便…条件付き運航"
    )
    assert len(voyages) == 1
    assert voyages[0].direction == "下り"
    assert voyages[0].conditional_ports == frozenset()


def test_parse_without_status_is_dropped(scraper, capture_logs):
    assert scraper._parse_voyages("11/24(火)鹿児島発/下り便") == ()
    assert any(e["event"] == "voyage_status_missing" for e in capture_logs)


def test_parse_midway_voyage(scraper):
    voyages = scraper._parse_voyages("11/25(水)名瀬発/上り便　欠航")
    assert len(voyages) == 1
    assert voyages[0].from_midway


@pytest.fixture
def capture_logs():
    import structlog

    with structlog.testing.capture_logs() as logs:
        yield logs


# ---------------------------------------------------------------------------
# 港の行（contracts/scraper-records.md）
# ---------------------------------------------------------------------------


@resp_mock.activate
def test_departures_match_contract(db_session, amami_with_ports):
    company, ports = amami_with_ports
    down, up = routes_of(db_session, company)
    mock_search(SEARCHES)
    mock_amami()

    _, records, departures = run_amami(db_session, company.id)

    d24, d25 = date(2026, 11, 24), date(2026, 11, 25)
    # フェリーきかい 11/24 下り便：平土野は終点なので行が無く、全港 operating
    assert find(departures, down, ports["鹿児島"], d24)["status"] == (
        OperationStatusEnum.operating
    )
    for name in ("喜界", "名瀬", "古仁屋"):
        row = find(departures, down, ports[name], d25)
        assert row["status"] == OperationStatusEnum.operating, name
        assert row["status_detail"] is None
    # フェリーきかい 11/25 上り便：平土野だけ delayed
    hetono = find(departures, up, ports["平土野"], d25)
    assert hetono["status"] == OperationStatusEnum.delayed
    assert hetono["status_detail"] == KIKAI_EXCERPT
    for name in ("古仁屋", "名瀬", "喜界"):
        row = find(departures, up, ports[name], d25)
        assert row["status"] == OperationStatusEnum.operating, name
        assert row["status_detail"] is None
    # フェリーあまみ 11/24 上り便：全港 cancelled
    for name in ("平土野", "古仁屋", "名瀬", "喜界"):
        row = find(departures, up, ports[name], d24)
        assert row["ship_name"] == "フェリーあまみ"
        assert row["status"] == OperationStatusEnum.cancelled, name
        assert row["status_detail"] == AMAMI_EXCERPT

    # 航路単位：source_url は /amami/。下りは鹿児島の行と同じ operating、上りは平土野の行と同じ cancelled
    by_route = {r["route_id"]: r for r in records}
    assert by_route[down.id]["source_url"] == AMAMI_URL
    assert by_route[down.id]["status"] == OperationStatusEnum.operating
    assert by_route[up.id]["status"] == OperationStatusEnum.cancelled

    # 臨時便の行は作らない
    assert all(r["source_url"] != KIKAI_DETAIL for r in departures)
    # 便検索の終点は平土野（下り）・鹿児島（上り）
    calls = search_calls()
    assert (KAGOSHIMA, HETONO, "2026年11月24日") in calls
    assert (HETONO, KAGOSHIMA, "2026年11月24日") in calls
    assert all(end in (HETONO, KAGOSHIMA) for _, end, _ in calls)


@resp_mock.activate
def test_single_line_with_port_does_not_use_tag(db_session, amami_with_ports):
    """抜粋の行が1つ（1便だけ）でも、港の名前つきの条件付ならタグ（スケジュール変更）で全港 delayed にしない。"""
    company, ports = amami_with_ports
    down, up = routes_of(db_session, company)
    mock_search(SEARCHES)
    mock_amami(
        amami_html(
            **{
                "フェリーきかい": (
                    ["スケジュール変更", "条件付運航"],
                    "11/24(火)鹿児島発/下り便　平土野港(徳之島)条件付き運航",
                ),
            }
        )
    )

    _, _, departures = run_amami(db_session, company.id)

    d24, d25 = date(2026, 11, 24), date(2026, 11, 25)
    assert find(departures, down, ports["鹿児島"], d24)["status"] == (
        OperationStatusEnum.operating
    )
    for name in ("喜界", "名瀬", "古仁屋"):
        assert find(departures, down, ports[name], d25)["status"] == (
            OperationStatusEnum.operating
        )


@resp_mock.activate
def test_future_single_line_with_port(db_session, amami_with_ports):
    """先の便の行が1つだけでも、港の名前つきの条件付ならその港だけ delayed。"""
    company, ports = amami_with_ports
    _, up = routes_of(db_session, company)
    mock_search(SEARCHES)
    excerpt = "11/25(水)平土野発/上り便　平土野港(徳之島)条件付き運航"
    mock_amami(
        amami_html(**{"フェリーきかい": (["スケジュール変更", "条件付運航"], excerpt)})
    )

    _, _, departures = run_amami(db_session, company.id)

    d25 = date(2026, 11, 25)
    hetono = find(departures, up, ports["平土野"], d25)
    assert hetono["status"] == OperationStatusEnum.delayed
    assert hetono["status_detail"] == excerpt
    for name in ("古仁屋", "名瀬", "喜界"):
        assert find(departures, up, ports[name], d25)["status"] == (
            OperationStatusEnum.operating
        )


@resp_mock.activate
def test_no_amami_voyage_is_no_service_without_operator(db_session, amami_with_ports):
    """奄美海運の便が無く、マリックス・マルエーの行だけの日は no_service で、他社運航の目印は付けない。"""
    company, ports = amami_with_ports
    _, up = routes_of(db_session, company)
    searches = dict(SEARCHES)
    searches[(NAZE, KAGOSHIMA, D1124)] = search_html(
        [
            ("※下記参照", "－", "－", "マリックスライン㈱"),
            (
                "フェリー波之上",
                "2026年11月24日 18:00",
                "2026年11月25日 08:30",
                "マルエーフェリー",
            ),
        ]
    )
    mock_search(searches)
    mock_amami()

    _, _, departures = run_amami(db_session, company.id)

    row = find(departures, up, ports["名瀬"], date(2026, 11, 24))
    assert row["ship_name"] == ""
    assert row["status"] == OperationStatusEnum.no_service
    assert row["operated_by_company_id"] is None


@resp_mock.activate
def test_ship_not_in_blocks_is_unknown(db_session, amami_with_ports, capture_logs):
    company, ports = amami_with_ports
    down, _ = routes_of(db_session, company)
    searches = dict(SEARCHES)
    searches[(KAGOSHIMA, HETONO, D1124)] = search_html(
        [amami("フェリーしらない", "2026年11月24日 17:30", "2026年11月25日 12:20")]
    )
    mock_search(searches)
    mock_amami()

    _, _, departures = run_amami(db_session, company.id)

    row = find(departures, down, ports["鹿児島"], date(2026, 11, 24))
    assert row["status"] == OperationStatusEnum.unknown
    assert any(e["event"] == "ship_not_found" for e in capture_logs)


def test_registry():
    assert SCRAPER_REGISTRY["AmamiKaiun"] is AmamiKaiun


@resp_mock.activate
def test_marue_ignores_amami_rows(db_session, amami_with_ports, marue_ferry_company):
    """マルエーが同じ鹿児島→名瀬の検索を読んでも、奄美海運の船の行は作らない（FR-008）。"""
    mixed = read_fixture("amami/search_mixed_20261126.html")
    mock_search(
        {("50", "83", "2026年11月26日"): mixed, ("70", "83", "2026年11月26日"): mixed}
    )
    resp_mock.add(
        resp_mock.GET,
        "https://www.aline-ferry.com/kagoshima/",
        body=read_fixture("marue/kagoshima.html"),
    )
    resp_mock.add(
        resp_mock.GET,
        re.compile(r"https://www\.aline-ferry\.com/status/route-kagoshima/.*"),
        body=read_fixture("marue/ship_detail_normal.html"),
    )
    scraper = MarueFerry(db_session, marue_ferry_company.id)
    with fixed_now(datetime(2026, 11, 24, 12, 0)):
        scraper.fetch()
        departures = scraper.parse_departures()

    ships = {r["ship_name"] for r in departures}
    assert not ships & {"フェリーあまみ", "フェリーきかい"}


@resp_mock.activate
def test_amami_failure_does_not_stop_marue(
    db_session, amami_with_ports, marue_ferry_company
):
    """/amami/ が取れなくても、同じ回のマルエーは行を書く（FR-010）。"""
    company, _ = amami_with_ports
    resp_mock.add(resp_mock.GET, AMAMI_URL, status=500)
    resp_mock.add(
        resp_mock.GET,
        "https://www.aline-ferry.com/kagoshima/",
        body=read_fixture("marue/kagoshima.html"),
    )
    resp_mock.add(
        resp_mock.GET,
        re.compile(r"https://www\.aline-ferry\.com/status/route-kagoshima/.*"),
        body=read_fixture("marue/ship_detail_normal.html"),
    )
    mock_search(
        {
            ("50", "83", D1124): search_html(
                [
                    (
                        "フェリー波之上",
                        "2026年11月24日 18:00",
                        "2026年11月25日 19:00",
                        "マルエーフェリー",
                    )
                ]
            )
        }
    )

    with amami_now():
        AmamiKaiun(db_session, company.id).run()
        MarueFerry(db_session, marue_ferry_company.id).run()
    db_session.commit()

    logs = {
        log.ferry_company_id: log.status
        for log in db_session.execute(select(ScraperLog)).scalars()
        if log.finished_at is not None
    }
    assert logs[company.id] == ScraperStatusEnum.failed
    assert logs[marue_ferry_company.id] == ScraperStatusEnum.success
    marue_rows = db_session.execute(
        select(DepartureStatus).where(DepartureStatus.ship_name == "フェリー波之上")
    ).scalars()
    assert list(marue_rows)


# ---------------------------------------------------------------------------
# 折り返し運航（specs/27-turnback-voyage）
# 2026-12-23 のフェリーあまみの告知（12/24 鹿児島発の下り便が喜界島で引き返す）
# ---------------------------------------------------------------------------

TURNBACK_LINE = (
    "12/24(木)北埠頭(鹿児島本港)16:00発⇒喜界島折り返し運航《鹿児島⇒喜界⇒鹿児島》"
)
TB_NOW = datetime(2026, 12, 23, 18, 42)
D1223, D1224, D1225 = "2026年12月23日", "2026年12月24日", "2026年12月25日"


def amami_detail(heading: str, paragraphs: list[str]) -> str:
    """保存したあまみの詳細ページの見出し（h4）と本文の段落を差し替える。"""
    html = read_fixture("amami/ship_detail_amami_20261124.html")
    html, n = re.subn(r"<h4>.*?</h4>", f"<h4>{heading}</h4>", html, count=1)
    assert n == 1
    body = "".join(f"<p>{p}</p>" for p in paragraphs)
    html, n = re.subn(
        r"<p>《欠航案内》</p>.*?(</div>\s*<p><time)",
        rf"{body}\g<1>",
        html,
        count=1,
        flags=re.S,
    )
    assert n == 1
    return html


TURNBACK_DETAIL_LINES = (
    "12/24(木)北埠頭(鹿児島本港)16:00発<br />12/25(金)喜界3:00着/3:30発"
    "<br />12/25(金)北埠頭(鹿児島本港)15:00着"
)


def mock_turnback(
    excerpt: str = TURNBACK_LINE,
    tags=("スケジュール変更",),
    detail_lines: str = TURNBACK_DETAIL_LINES,
):
    resp_mock.add(
        resp_mock.GET,
        AMAMI_URL,
        body=amami_html(
            **{
                "フェリーあまみ": (list(tags), excerpt),
                "フェリーきかい": (["通常運航"], ""),
            }
        ),
    )
    resp_mock.add(
        resp_mock.GET,
        AMAMI_DETAIL,
        body=amami_detail(
            TURNBACK_LINE,
            [
                "海上荒天が予想される為、運航スケジュールを変更いたします。",
                detail_lines,
            ],
        ),
    )
    resp_mock.add(
        resp_mock.GET,
        KIKAI_DETAIL,
        body=read_fixture("amami/ship_detail_kikai_20261124.html"),
    )


def down_voyage(ship, day, next_day):
    """鹿児島 day 16:00 発 → 喜界・名瀬・古仁屋 next_day → 平土野 next_day 12:20 着。"""
    arr = f"{next_day} 12:20"
    return {
        (KAGOSHIMA, HETONO, day): search_html([amami(ship, f"{day} 16:00", arr)]),
        (KIKAI, HETONO, next_day): search_html([amami(ship, f"{next_day} 05:00", arr)]),
        (NAZE, HETONO, next_day): search_html([amami(ship, f"{next_day} 07:30", arr)]),
        (KONIYA, HETONO, next_day): search_html(
            [amami(ship, f"{next_day} 10:00", arr)]
        ),
    }


def up_voyage(ship, day, next_day):
    """平土野 day 12:50 発 → 古仁屋・名瀬・喜界 day → 鹿児島 next_day 08:30 着。"""
    arr = f"{next_day} 08:30"
    return {
        (HETONO, KAGOSHIMA, day): search_html([amami(ship, f"{day} 12:50", arr)]),
        (KONIYA, KAGOSHIMA, day): search_html([amami(ship, f"{day} 15:30", arr)]),
        (NAZE, KAGOSHIMA, day): search_html([amami(ship, f"{day} 18:20", arr)]),
        (KIKAI, KAGOSHIMA, day): search_html([amami(ship, f"{day} 21:00", arr)]),
    }


# あまみ：12/23 上り（12/24 鹿児島着）→ 12/24 下り（折り返し）→ 12/25 上り（走らない）
# きかい：12/23 下り → 12/24 上り
TB_SEARCHES = {
    **up_voyage("フェリーあまみ", D1223, D1224),
    **down_voyage("フェリーあまみ", D1224, D1225),
    **up_voyage("フェリーあまみ", D1225, "2026年12月26日"),
    **down_voyage("フェリーきかい", D1223, D1224),
    **up_voyage("フェリーきかい", D1224, D1225),
}


def run_turnback(db_session, company_id, now: datetime = TB_NOW):
    scraper = AmamiKaiun(db_session, company_id)
    with amami_now(now):
        records = scraper.parse(scraper.fetch())
        departures = scraper.parse_departures()
    return scraper, records, departures


@resp_mock.activate
def test_turnback_skips_ports_beyond_turn(db_session, amami_with_ports):
    """12/24 鹿児島発が喜界島折り返し：名瀬 12/25 下り・平土野 12/25 上りなどが抜港になる（2026-12-23 の不一致）。"""
    company, ports = amami_with_ports
    down, up = routes_of(db_session, company)
    mock_search(TB_SEARCHES)
    mock_turnback()

    _, _, departures = run_turnback(db_session, company.id)

    d24, d25 = date(2026, 12, 24), date(2026, 12, 25)
    # 折り返す便（12/24 鹿児島発の下り）：鹿児島は出るので条件付・遅延、喜界から先は寄らない
    kagoshima = find(departures, down, ports["鹿児島"], d24)
    assert kagoshima["status"] == OperationStatusEnum.delayed
    assert kagoshima["status_detail"] == TURNBACK_LINE
    for name in ("喜界", "名瀬", "古仁屋"):
        row = find(departures, down, ports[name], d25)
        assert row["ship_name"] == "フェリーあまみ"
        assert row["status"] == OperationStatusEnum.skipped, name
        assert row["status_detail"] == TURNBACK_LINE
    # 終点で折り返すはずだった 12/25 平土野発の上り：喜界より手前は寄らない。喜界は出る（時刻が変わる）
    for name in ("平土野", "古仁屋", "名瀬"):
        row = find(departures, up, ports[name], d25)
        assert row["ship_name"] == "フェリーあまみ"
        assert row["status"] == OperationStatusEnum.skipped, name
        assert row["status_detail"] == TURNBACK_LINE
    kikai = find(departures, up, ports["喜界"], d25)
    assert kikai["status"] == OperationStatusEnum.delayed
    assert kikai["status_detail"] == TURNBACK_LINE
    # 時刻は告知の「12/25(金)喜界3:00着/3:30発」。着は書かない（28-turnback-times）
    assert kikai["scheduled_departure_at"] == datetime(2026, 12, 25, 3, 30)
    assert kikai["scheduled_arrival_at"] is None
    assert kagoshima["scheduled_departure_at"] == datetime(2026, 12, 24, 16, 0)
    assert kagoshima["scheduled_arrival_at"] is None
    # 別の船・別の便は変えない（きかいの 12/24 上りは先の便なので運航予定のまま）
    for name in ("平土野", "古仁屋", "名瀬", "喜界"):
        row = find(departures, up, ports[name], d24)
        assert row["ship_name"] == "フェリーきかい"
        assert row["status"] is None, name


@resp_mock.activate
def test_turnback_without_search_row_is_skipped(db_session, amami_with_ports):
    """便検索に寄らない港の便が無くても（0件）、便なしにせず時刻なしの抜港の行にする。"""
    company, ports = amami_with_ports
    down, _ = routes_of(db_session, company)
    searches = dict(TB_SEARCHES)
    del searches[(NAZE, HETONO, D1225)]
    mock_search(searches)
    mock_turnback()

    _, _, departures = run_turnback(db_session, company.id)

    row = find(departures, down, ports["名瀬"], date(2026, 12, 25))
    assert row["status"] == OperationStatusEnum.skipped
    assert row["ship_name"] == "フェリーあまみ"
    assert row["status_detail"] == TURNBACK_LINE
    assert row["scheduled_departure_at"] is None


@resp_mock.activate
def test_turnback_keeps_cancelled_voyage(db_session, amami_with_ports):
    """抜粋の行で便全体が欠航なら、折り返しの告知があっても欠航のまま。"""
    company, ports = amami_with_ports
    down, _ = routes_of(db_session, company)
    mock_search(TB_SEARCHES)
    mock_turnback(
        excerpt="12/24(木)鹿児島発　下り便　　12/25(金)平土野発　上り便　　　欠航",
        tags=("欠航",),
    )

    _, _, departures = run_turnback(db_session, company.id)

    for name in ("喜界", "名瀬", "古仁屋"):
        row = find(departures, down, ports[name], date(2026, 12, 25))
        assert row["status"] == OperationStatusEnum.cancelled, name


@resp_mock.activate
def test_turnback_route_status_today(db_session, amami_with_ports):
    """今日始発港を出る便に折り返しがあれば、航路単位は条件付・遅延（始発港の検索が0件でも）。"""
    company, _ = amami_with_ports
    _, up = routes_of(db_session, company)
    searches = dict(TB_SEARCHES)
    del searches[(HETONO, KAGOSHIMA, D1225)]
    mock_search(searches)
    mock_turnback()

    _, records, _ = run_turnback(db_session, company.id, datetime(2026, 12, 25, 10, 0))

    by_route = {r["route_id"]: r for r in records}
    assert by_route[up.id]["status"] == OperationStatusEnum.delayed
    assert by_route[up.id]["status_detail"] == TURNBACK_LINE


def test_turnback_parse(scraper, amami_with_ports):
    """告知の行の読み方：始発港・方向・折り返し港。仮定の文・航路に無い港・終点の港は読まない。"""
    _, ports = amami_with_ports
    down, up = (r for r in scraper._routes)
    scraper._ships = {
        "フェリーあまみ": scraper._parse_ships(amami_html())["フェリーあまみ"]
    }
    scraper._ship_details = {}

    def read(excerpt):
        scraper._ships = {
            "フェリーあまみ": replace(scraper._ships["フェリーあまみ"], excerpt=excerpt)
        }
        scraper.__dict__.pop("_turnback_cache", None)
        return [
            (t.route_id, t.departure_date, t.turn_port_id) for t in scraper._turnbacks()
        ]

    assert read(TURNBACK_LINE) == [(down.id, date(2026, 12, 24), ports["喜界"].id)]
    assert read("11/25(水)平土野発/上り便 名瀬折り返し運航") == [
        (up.id, date(2026, 11, 25), ports["名瀬"].id)
    ]
    assert read(TURNBACK_LINE.replace("運航", "運航となる場合があります")) == []
    assert read("12/24(木)鹿児島16:00発⇒那覇折り返し運航") == []
    assert read("12/24(木)鹿児島16:00発⇒平土野折り返し運航") == []
    assert read("12/24(木)名瀬発⇒喜界島折り返し運航") == []


@resp_mock.activate
def test_turnback_search_keys(db_session, amami_with_ports):
    """2日先以降でも、折り返す便と反対方向の便のキーは間隔に関係なく検索する。"""
    company, ports = amami_with_ports
    down, up = routes_of(db_session, company)
    mock_turnback()
    scraper = AmamiKaiun(db_session, company.id)
    resp = requests.get(AMAMI_URL)
    scraper._valid_date = date(2026, 12, 23)
    scraper._ships = scraper._parse_ships(resp.text)
    scraper._ship_details = {"フェリーあまみ": requests.get(AMAMI_DETAIL).text}

    keys = scraper._voyage_search_keys([down, up])

    d25 = date(2026, 12, 25)
    for name in ("喜界", "名瀬", "古仁屋"):
        assert (down.id, ports[name].id, d25) in keys
    for name in ("平土野", "古仁屋", "名瀬", "喜界"):
        assert (up.id, ports[name].id, d25) in keys


def test_turnback_times_parse(scraper, amami_with_ports):
    """告知の時刻の読み方：<br> でつながった1行から港ごとの着・発を読む（28-turnback-times）。"""
    _, ports = amami_with_ports
    text = (
        "12/24(木)北埠頭(鹿児島本港)16:00発 12/25(金)喜界3:00着/3:30発 "
        "12/25(金)北埠頭(鹿児島本港)15:00着"
    )
    assert scraper._read_turnback_times(text, date(2026, 12, 23)) == (
        (ports["鹿児島"].id, None, datetime(2026, 12, 24, 16, 0)),
        (ports["喜界"].id, datetime(2026, 12, 25, 3, 0), datetime(2026, 12, 25, 3, 30)),
        (ports["鹿児島"].id, datetime(2026, 12, 25, 15, 0), None),
    )
    # 時刻の無い日付・読めない時刻は捨てる
    assert (
        scraper._read_turnback_times("12/24(木)鹿児島発　下り便", date(2026, 12, 23))
        == ()
    )
    assert (
        scraper._read_turnback_times("12/25(金)喜界25:00発", date(2026, 12, 23)) == ()
    )


@resp_mock.activate
def test_turnback_time_other_day_is_not_used(db_session, amami_with_ports):
    """告知の出港の日付が行の出港日と違えば、便検索の時刻のまま（着は書かない）。"""
    company, ports = amami_with_ports
    _, up = routes_of(db_session, company)
    mock_search(TB_SEARCHES)
    mock_turnback(
        detail_lines="12/24(木)北埠頭(鹿児島本港)16:00発<br />12/26(土)喜界3:30発"
    )

    _, _, departures = run_turnback(db_session, company.id)

    kikai = find(departures, up, ports["喜界"], date(2026, 12, 25))
    assert kikai["status"] == OperationStatusEnum.delayed
    assert kikai["scheduled_departure_at"] == datetime(2026, 12, 25, 21, 0)
    assert kikai["scheduled_arrival_at"] is None


@pytest.mark.parametrize(
    "separator", ["  ", "　", "・", " ・ ", "、", ",", "，", "／", "/", "\n"]
)
@pytest.mark.parametrize("status", ["欠航", "平土野港(徳之島)条件付き運航"])
def test_shared_status_with_reference_separators(scraper, separator, status):
    """便参照の区切りだけで状態を確定しない。実例の空白・中点と派生の表記ゆれ。"""
    excerpt = (
        "12/25(金)北埠頭(鹿児島本港)発/下り便"
        f"{separator}12/26(土)平土野(徳之島)発/上り便　{status}"
    )
    expected = (
        OperationStatusEnum.cancelled
        if status == "欠航"
        else OperationStatusEnum.delayed
    )
    voyages = scraper._parse_voyages(excerpt)
    assert [(v.departure_date, v.direction, v.status) for v in voyages] == [
        (date(2026, 12, 25), "下り", expected),
        (date(2026, 12, 26), "上り", expected),
    ]
    assert not any(v.from_midway for v in voyages)


@pytest.mark.parametrize("separator", ["・", "、", "　"])
def test_shared_status_does_not_cross_explicit_or_unknown_status(scraper, separator):
    """独立した状態、または未解析の文は次の便の状態を逆流させない。"""
    refs = (
        "12/24(木)鹿児島発/下り便 通常運航"
        f"{separator}12/25(金)平土野発/上り便 未確認の告知"
        f"{separator}12/26(土)鹿児島発/下り便 欠航"
    )
    voyages = scraper._parse_voyages(refs)
    assert [(v.departure_date.day, v.direction, v.status) for v in voyages] == [
        (24, "下り", OperationStatusEnum.operating),
        (26, "下り", OperationStatusEnum.cancelled),
    ]


@resp_mock.activate
def test_20261224_mixed_turnback_and_cancelled_voyages(db_session, amami_with_ports):
    """公式の実例を一緒に再生し、出港日と翌日寄港の既存行を全港で検証する。"""
    from scraper.scrapers.marue_ferry import SEARCH_URL

    company, ports = amami_with_ports
    down, up = routes_of(db_session, company)
    now = datetime(2026, 12, 24, 16, 1)
    d25, d26 = date(2026, 12, 25), date(2026, 12, 26)
    ship = "フェリーきかい"
    for name, day, hour, minute in (
        ("鹿児島", d25, 17, 30),
        ("喜界", d26, 5, 0),
        ("名瀬", d26, 7, 30),
        ("古仁屋", d26, 10, 0),
    ):
        db_session.add(
            DepartureStatus(
                route_id=down.id,
                port_id=ports[name].id,
                departure_date=day,
                ship_name=ship,
                status=OperationStatusEnum.operating,
                scheduled_departure_at=datetime.combine(
                    day, datetime.min.time()
                ).replace(hour=hour, minute=minute),
                scheduled_arrival_at=datetime(2026, 12, 26, 12, 20),
                content_hash="x" * 64,
                source_url=SEARCH_URL,
                scraped_at=now,
                checked_at=now,
            )
        )
    db_session.commit()
    day26, day27 = "2026年12月26日", "2026年12月27日"
    searches = {
        **TB_SEARCHES,
        **down_voyage(ship, D1225, day26),
        **up_voyage(ship, day26, day27),
    }
    searches[(KAGOSHIMA, HETONO, D1225)] = search_html(
        [amami(ship, D1225 + " 17:30", day26 + " 12:20")]
    )
    mock_search(searches)
    resp_mock.add(
        resp_mock.GET,
        AMAMI_URL,
        body=read_fixture("amami/amami_20261224_excerpt.html"),
    )
    for url, name in (
        ("https://www.aline-ferry.com/status/route-amami/ferry-amami/29837/", "amami"),
        ("https://www.aline-ferry.com/status/route-amami/ferry-kikai/29550/", "kikai"),
    ):
        resp_mock.add(
            resp_mock.GET,
            url,
            body=read_fixture(f"amami/ship_detail_{name}_20261224.html"),
        )
    scraper = AmamiKaiun(db_session, company.id)
    with amami_now(now):
        scraper.parse(scraper.fetch())
        departures = scraper.parse_departures()
        scraper._upsert_departures(departures)
    for route, name, day in (
        (down, "鹿児島", d25),
        *((down, name, d26) for name in ("喜界", "名瀬", "古仁屋")),
        *((up, name, d26) for name in ("平土野", "古仁屋", "名瀬", "喜界")),
    ):
        row = find(departures, route, ports[name], day)
        assert row["ship_name"] == ship
        assert row["status"] == OperationStatusEnum.cancelled, (route.id, name, day)
        stored = db_session.execute(
            select(DepartureStatus).where(
                DepartureStatus.route_id == route.id,
                DepartureStatus.port_id == ports[name].id,
                DepartureStatus.departure_date == day,
                DepartureStatus.ship_name == ship,
            )
        ).scalar_one()
        assert stored.status == OperationStatusEnum.cancelled
    # 別船の折り返し・抜港を欠航に変えない。
    for name in ("名瀬", "古仁屋"):
        row = find(departures, down, ports[name], d25)
        assert row["ship_name"] == "フェリーあまみ"
        assert row["status"] == OperationStatusEnum.skipped
    row = find(departures, up, ports["喜界"], d25)
    assert row["ship_name"] == "フェリーあまみ"
    assert row["status"] == OperationStatusEnum.delayed
    assert row["scheduled_departure_at"] == datetime(2026, 12, 25, 3, 30)


def test_reference_separators_without_status_still_warn(scraper, capture_logs):
    assert (
        scraper._parse_voyages("12/25(金)鹿児島発/下り便・12/26(土)平土野発/上り便・")
        == ()
    )
    assert any(e["event"] == "voyage_status_missing" for e in capture_logs)


# ---------------------------------------------------------------------------
# 2026-12-30 年末年始：見出しの【欠航】と【臨時便】がまとまった告知
# ---------------------------------------------------------------------------

AMAMI_1230 = (
    "【欠航】12/31(木)鹿児島発/下り便　1/1(金)平土野発/上り便　　　　"
    "【臨時便】1/2(土)鹿児島(11:00)発(喜界折り返し)　《鹿児島⇒喜界⇒鹿児島》"
)
KIKAI_1230 = "【欠航】1/1(金)鹿児島発/下り便　1/2(土)平土野(徳之島)発/上り便"
NOW_1230 = datetime(2026, 12, 30, 12, 10)
D1229, D1230, D1231 = "2026年12月29日", "2026年12月30日", "2026年12月31日"
D0101, D0102, D0103 = "2027年01月01日", "2027年01月02日", "2027年01月03日"
SEARCHES_1230 = {
    # きかい：12/29 下り（今日 喜界・名瀬・古仁屋）→ 今日の上り（今の便。欠航ではない）
    **down_voyage("フェリーきかい", D1229, D1230),
    **up_voyage("フェリーきかい", D1230, D1231),
    # あまみ：12/31 下り・1/1 上りは欠航。便検索には定期便として出る
    **down_voyage("フェリーあまみ", D1231, D0101),
    **up_voyage("フェリーあまみ", D0101, D0102),
    # きかい：1/1 下り・1/2 上りは欠航
    **down_voyage("フェリーきかい", D0101, D0102),
    **up_voyage("フェリーきかい", D0102, D0103),
}


@pytest.mark.parametrize(
    ("excerpt", "expected"),
    [
        (
            AMAMI_1230,
            [(date(2026, 12, 31), "下り"), (date(2027, 1, 1), "上り")],
        ),
        (
            KIKAI_1230,
            [(date(2027, 1, 1), "下り"), (date(2027, 1, 2), "上り")],
        ),
    ],
)
def test_20261230_heading_status_before_references(
    db_session, amami_with_ports, excerpt, expected
):
    """【欠航】のように状態が便の参照の前にある。【臨時便】以降は定期便の状態にしない。"""
    company, _ = amami_with_ports
    s = AmamiKaiun(db_session, company.id)
    s._valid_date = date(2026, 12, 30)
    voyages = s._parse_voyages(excerpt)
    assert [(v.departure_date, v.direction) for v in voyages] == expected
    assert all(v.status == OperationStatusEnum.cancelled for v in voyages)
    assert not any(v.from_midway for v in voyages)


def test_heading_status_does_not_override_explicit_status(scraper):
    """見出しの中でも、便の後ろに状態があればそちらを使う。"""
    voyages = scraper._parse_voyages(
        "【運航状況】11/24(火)鹿児島発/下り便 条件付運航　11/25(水)平土野発/上り便 欠航"
    )
    assert [(v.direction, v.status) for v in voyages] == [
        ("下り", OperationStatusEnum.delayed),
        ("上り", OperationStatusEnum.cancelled),
    ]


def test_extra_only_heading_is_not_regular_voyage(scraper, capture_logs):
    """【臨時便】だけの告知の参照は定期便の行にしない（臨時便の語で運航にしない）。"""
    assert (
        scraper._parse_voyages("【臨時便】11/25(水)鹿児島発/下り便　臨時便運航") == ()
    )


@resp_mock.activate
def test_20261230_new_year_cancellations_and_turnaround_extra(
    db_session, amami_with_ports
):
    """公式の実例（2026-12-30）：あまみ 12/31 下り・1/1 上り欠航と 1/2 喜界折り返し臨時便、きかい 1/1 下り・1/2 上り欠航。"""
    from scraper.scrapers.marue_ferry import SEARCH_URL

    company, ports = amami_with_ports
    down, up = routes_of(db_session, company)
    # 前の回までに記録した、きかい 12/29 下り（航行中。喜界・名瀬・古仁屋は今日出港済み）
    for name, day, hour, minute in (
        ("鹿児島", date(2026, 12, 29), 17, 30),
        ("喜界", date(2026, 12, 30), 5, 0),
        ("名瀬", date(2026, 12, 30), 7, 30),
        ("古仁屋", date(2026, 12, 30), 10, 0),
    ):
        db_session.add(
            DepartureStatus(
                route_id=down.id,
                port_id=ports[name].id,
                departure_date=day,
                ship_name="フェリーきかい",
                status=OperationStatusEnum.operating,
                scheduled_departure_at=datetime.combine(
                    day, datetime.min.time()
                ).replace(hour=hour, minute=minute),
                scheduled_arrival_at=datetime(2026, 12, 30, 12, 20),
                content_hash="x" * 64,
                source_url=SEARCH_URL,
                scraped_at=NOW_1230,
                checked_at=NOW_1230,
            )
        )
    db_session.commit()
    mock_search(SEARCHES_1230)
    resp_mock.add(
        resp_mock.GET, AMAMI_URL, body=read_fixture("amami/amami_20261230_excerpt.html")
    )
    for url, name in (
        (AMAMI_DETAIL, "amami"),
        ("https://www.aline-ferry.com/status/route-amami/ferry-kikai/29550/", "kikai"),
    ):
        resp_mock.add(
            resp_mock.GET,
            url,
            body=read_fixture(f"amami/ship_detail_{name}_20261230.html"),
        )
    scraper = AmamiKaiun(db_session, company.id)
    with amami_now(NOW_1230):
        records = scraper.parse(scraper.fetch())
        departures = scraper.parse_departures()
        scraper._upsert_departures(departures)

    d30, d31 = date(2026, 12, 30), date(2026, 12, 31)
    j1, j2 = date(2027, 1, 1), date(2027, 1, 2)
    regular = [r for r in departures if r["source_url"] != AMAMI_DETAIL]

    def regular_row(route, name, day):
        return find(regular, route, ports[name], day)

    # 欠航の便は全港 cancelled（始発港と翌日寄港の港）
    cancelled = [
        ("フェリーあまみ", down, "鹿児島", d31),
        *(("フェリーあまみ", down, n, j1) for n in ("喜界", "名瀬", "古仁屋")),
        *(("フェリーあまみ", up, n, j1) for n in ("平土野", "古仁屋", "名瀬", "喜界")),
        ("フェリーきかい", down, "鹿児島", j1),
        *(("フェリーきかい", down, n, j2) for n in ("喜界", "名瀬", "古仁屋")),
        *(("フェリーきかい", up, n, j2) for n in ("平土野", "古仁屋", "名瀬", "喜界")),
    ]
    for ship, route, name, day in cancelled:
        row = regular_row(route, name, day)
        assert row["ship_name"] == ship, (route.id, name, day)
        assert row["status"] == OperationStatusEnum.cancelled, (ship, name, day)

    # 欠航の告知に無いきかいの便（今日着く 12/29 下り・今日出る 12/30 上り）は欠航にしない
    for name in ("喜界", "名瀬", "古仁屋"):
        row = regular_row(down, name, d30)
        assert row["ship_name"] == "フェリーきかい"
        assert row["status"] == OperationStatusEnum.operating, name
    for name in ("平土野", "古仁屋", "名瀬", "喜界"):
        row = regular_row(up, name, d30)
        assert row["ship_name"] == "フェリーきかい"
        assert row["status"] is None, name  # 運航予定（次の便）
    by_route = {r["route_id"]: r for r in records}
    assert by_route[up.id]["status"] == OperationStatusEnum.operating

    # 1/2 の臨時便：鹿児島 11:00 発（下り、喜界 22:00 着）と喜界 22:20 発（上り、1/3 鹿児島 9:30 着）
    extra = [r for r in departures if r["source_url"] == AMAMI_DETAIL]
    assert sorted(
        (
            r["route_id"],
            r["port_id"],
            r["departure_date"],
            r["scheduled_departure_at"],
            r["scheduled_arrival_at"],
        )
        for r in extra
    ) == sorted(
        [
            (
                down.id,
                ports["鹿児島"].id,
                j2,
                datetime(2027, 1, 2, 11, 0),
                datetime(2027, 1, 2, 22, 0),
            ),
            (
                up.id,
                ports["喜界"].id,
                j2,
                datetime(2027, 1, 2, 22, 20),
                datetime(2027, 1, 3, 9, 30),
            ),
        ]
    )
    for r in extra:
        assert r["ship_name"] == "フェリーあまみ"
        assert r["status"] == OperationStatusEnum.extra
        assert r["actual_arrival_port_id"] in (ports["喜界"].id, ports["鹿児島"].id)
    stored = (
        db_session.execute(
            select(DepartureStatus).where(DepartureStatus.source_url == AMAMI_DETAIL)
        )
        .scalars()
        .all()
    )
    assert len(stored) == 2
