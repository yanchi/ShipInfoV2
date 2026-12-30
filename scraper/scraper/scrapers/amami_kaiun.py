"""
AmamiKaiun (奄美海運) scraper. 鹿児島〜喜界〜知名航路（今は平土野まで。知名は 2025年6月から寄港休止）。

公式サイトはマルエーフェリーと同じ A"LINE のサイトで、運航状況ページの船ブロック・便検索・船の詳細ページの
作りも同じなので、MarueFerry を継いで会社ごとに違う値だけを上書きする
（Constitution 2.2.0 のディレクトリ規約・specs/20-amami-kaiun-route research R2・R3）。

- 運航状況ページ: https://www.aline-ferry.com/amami/
- 便検索の会社名: 「奄美海運」（マルエー・マリックスの行は他社の便）
- 他社運航の目印は付けない（その日に奄美海運の便が無くても、検索に出るマルエーの便は別の航路の便）
- 臨時便は船の詳細ページの《臨時便運航》の時刻の行から読む（_parse_extra_voyages。2026-12-30）

抜粋の便の行の書き方がマルエーと違う（research R5）。1行に便を並べて、最後に状態を1つ書く:

    11/23(月)鹿児島発　下り便　　11/24(火)平土野発　上り便　　　欠航
    11/24(火)鹿児島発/下り便　11/25(水)平土野発/上り便　平土野港(徳之島)条件付き運航

状態の文に港の名前がある条件付は、その港だけ条件付にする（FR-014。VoyageStatus.conditional_ports）。

年末年始（2026-12-30）は、状態を見出しにして便を後ろに並べ、臨時便も同じ抜粋にまとめた:

    【欠航】12/31(木)鹿児島発/下り便　1/1(金)平土野発/上り便　【臨時便】1/2(土)鹿児島(11:00)発(喜界折り返し)

【…】で区切り、見出しが状態の語なら、後ろに状態の無い便の参照はその状態にする。【臨時便…】の区切りは
定期便の行にしない（「臨時」の語で定期便を運航にしない）。臨時便そのものは詳細ページの本文から読む:

    《臨時便運航》
    1月2日(土)鹿児島本港(北埠頭)11:00発 ↓ 1月2日(土)喜界22:00着/22:20発 ↓ 1月3日(日)鹿児島本港(北埠頭)9:30着

始発港に戻る3港の並びは、マルエーの表形式の折り返し臨時便と同じく、往路（下り）と復路（上り）の2便にする。
"""

import re
from datetime import date

from bs4 import BeautifulSoup

from scraper.db.models import OperationStatusEnum
from scraper.scrapers.marue_ferry import (
    ExtraParse,
    ExtraVoyage,
    MarueFerry,
    VoyageStatus,
)
from scraper.scrapers.marue_ferry.common import nearest_date

# 便の参照「11/23(月)鹿児島発　下り便」「11/24(火)鹿児島発/下り便」
AMAMI_VOYAGE_REF = re.compile(
    r"(?P<month>\d{1,2})/(?P<day>\d{1,2})\s*[(（][^)）]*[)）]"
    r"\s*(?P<place>[^/／\s]*?発)[\s/／]*(?P<direction>上り|下り)便"
)

# 状態の文から取り除く括弧書き（「平土野港(徳之島)」の島名）
PARENTHESES = re.compile(r"\([^()]*\)|（[^（）]*）")

# 抜粋の見出し「【欠航】」「【臨時便】」。split すると [前, 見出し1, 本文1, 見出し2, 本文2, …]
HEADING = re.compile(r"【([^【】\n]{1,20})】")

# 詳細ページの臨時便の時刻の行「1月2日(土)鹿児島本港(北埠頭)11:00発」「1月2日(土)喜界22:00着/22:20発」
AMAMI_EXTRA_STOP = re.compile(
    r"^(?P<month>\d{1,2})月\s*(?P<day>\d{1,2})日\s*[(（](?P<weekday>[日月火水木金土])[)）]\s*"
    r"(?P<port>[^\d\s/／]+?)\s*"
    r"(?:(?P<arr>\d{1,2})[:：](?P<arr_min>\d{2})\s*着)?\s*[/／]?\s*"
    r"(?:(?P<dep>\d{1,2})[:：](?P<dep_min>\d{2})\s*発)?$"
)


class AmamiKaiun(MarueFerry):
    ROUTE_ORIGINS = ("鹿児島", "平土野")
    STATUS_URL = "https://www.aline-ferry.com/amami/"
    OWN_COMPANY_WORD = "奄美海運"
    OPERATED_BY_SCRAPER = None

    def _parse_voyages(self, excerpt: str) -> tuple[VoyageStatus, ...]:
        """抜粋の便ごとの行。マルエーの書き方で読めればそれ、読めなければ奄美海運の書き方で読む。"""
        voyages = super()._parse_voyages(excerpt)
        if voyages:
            return voyages
        return self._parse_amami_voyages(excerpt)

    def _parse_amami_voyages(self, excerpt: str) -> tuple[VoyageStatus, ...]:
        """【…】の見出しで区切って読む。見出しが無ければ抜粋全体を1つの区切りとして読む。"""
        parts = HEADING.split(excerpt)
        voyages = list(self._parse_amami_refs(parts[0], None))
        for label, body in zip(parts[1::2], parts[2::2]):
            if "臨時便" in label:
                continue  # 臨時便の参照は定期便の行にしない（臨時便は詳細ページから読む）
            heading = label if self._parse_status_text(label) is not None else None
            voyages.extend(self._parse_amami_refs(body, heading))
        return tuple(voyages)

    def _parse_amami_refs(
        self, text: str, heading: str | None
    ) -> tuple[VoyageStatus, ...]:
        """便の参照を順に拾い、参照のあとの空白でない文字（次の参照の手前まで）を、それまでの参照全部の状態にする。

        heading は見出しの状態の語（【欠航】の「欠航」）。後ろに状態の無い参照は見出しの状態にする。
        """
        # 年は今日にいちばん近い日付になる年（マルエーの _parse_voyages と同じ）
        today = getattr(self, "_valid_date", None) or date.today()
        refs = list(AMAMI_VOYAGE_REF.finditer(text))
        voyages: list[VoyageStatus] = []
        pending: list[re.Match[str]] = []
        for i, ref in enumerate(refs):
            pending.append(ref)
            end = refs[i + 1].start() if i + 1 < len(refs) else len(text)
            status_text = text[ref.end() : end].strip()
            # 状態のない便参照はまとめる。中点・読点・スラッシュだけも
            # 便参照の区切り（2026-12-24 のきかい）であり、状態ではない。
            if not status_text or re.fullmatch(r"[\s・、,，/／]+", status_text):
                continue
            voyages.extend(
                self._amami_voyage_statuses(pending, status_text, today, heading)
            )
            pending = []
        if pending and heading is not None:
            voyages.extend(self._amami_voyage_statuses(pending, heading, today))
        elif pending:
            self._log.warning(
                "voyage_status_missing", text=text[pending[0].start() :][:80]
            )
        return tuple(voyages)

    def _amami_voyage_statuses(
        self,
        refs: list[re.Match[str]],
        text: str,
        today: date,
        heading: str | None = None,
    ) -> list[VoyageStatus]:
        """状態の文 text を refs の便全部に当てる。読めなければ見出しの状態、それも無ければ警告して空。"""
        words = PARENTHESES.sub("", text)
        status, conditional, schedule_changed = self._classify(
            [w for w in re.split(r"[・、\s]+", words) if w]
        )
        if status is None and heading is not None:
            return self._amami_voyage_statuses(refs, heading, today)
        if status is None:
            self._log.warning("unknown_voyage_status", text=text[:80])
            return []
        ports = (
            frozenset(p.id for p in self._resolver.find_all(text))
            if status == OperationStatusEnum.delayed and conditional
            else frozenset()
        )
        result: list[VoyageStatus] = []
        for ref in refs:
            departure_date = nearest_date(
                int(ref.group("month")), int(ref.group("day")), today
            )
            if departure_date is None:
                continue
            result.append(
                VoyageStatus(
                    departure_date,
                    ref.group("direction"),
                    status,
                    conditional,
                    schedule_changed,
                    from_midway=self._is_from_midway(
                        ref.group("place"), ref.group("direction")
                    ),
                    conditional_ports=ports,
                )
            )
        return result

    # ------------------------------------------------------------------
    # 臨時便（詳細ページの《臨時便運航》。2026-12-30）
    # ------------------------------------------------------------------

    def _parse_extra_voyages(
        self, detail_html: str | None, ship_name: str
    ) -> ExtraParse | None:
        """マルエーの書き方の臨時便に、奄美海運の《臨時便運航》の時刻の行を足す。

        読めない《臨時便運航》は警告を出して入れず、complete を False にする（前回の行を消さない）。
        """
        parsed = super()._parse_extra_voyages(detail_html, ship_name)
        if parsed is None:
            return None
        voyages = list(parsed.voyages)
        complete = parsed.complete
        for lines in self._amami_extra_sections(detail_html or ""):
            built = self._build_amami_extra(ship_name, lines)
            if built is None:
                self._log.warning(
                    "extra_voyage_unreadable",
                    ship=ship_name,
                    heading="《臨時便運航》",
                    line=" / ".join(lines)[:120],
                )
                complete = False
            else:
                voyages.extend(built)
        return ExtraParse(tuple(voyages), complete)

    @staticmethod
    def _amami_extra_sections(detail_html: str) -> list[list[str]]:
        """《臨時便…》から次の《…》・【…】・お問い合わせの手前までの、日付で始まる行（区切りごと）。"""
        archive = BeautifulSoup(detail_html, "lxml").select_one("div.status-archive")
        if archive is None:
            return []
        sections: list[list[str]] = []
        current: list[str] | None = None
        for p in archive.find_all("p"):
            for line in p.get_text("\n", strip=True).replace("\xa0", " ").splitlines():
                line = line.strip()
                if line.startswith("《臨時便"):
                    current = []
                    sections.append(current)
                elif line.startswith(("《", "【", "お問い合わせ", "お問合せ")):
                    current = None
                elif current is not None and re.match(r"\d{1,2}月\s*\d{1,2}日", line):
                    current.append(line)
        return sections

    def _build_amami_extra(
        self, ship_name: str, lines: list[str]
    ) -> tuple[ExtraVoyage, ...] | None:
        """時刻の行 → 臨時便。始発港に戻る3港は往路と復路の2便、ほかは始発・終点が合う航路の1便。"""
        stops: list[tuple[str, str]] = []
        for line in lines:
            m = AMAMI_EXTRA_STOP.match(line)
            if m is None or (m.group("arr") is None and m.group("dep") is None):
                return None
            times = [
                f"{int(h)}:{mi}({kind})"
                for h, mi, kind in (
                    (m.group("arr"), m.group("arr_min"), "入港"),
                    (m.group("dep"), m.group("dep_min"), "出港"),
                )
                if h is not None
            ]
            head = (
                f"{int(m.group('month'))}月{int(m.group('day'))}日"
                f"({m.group('weekday')}){m.group('port')}"
            )
            stops.append((head, "/".join(times)))
        if len(stops) == 3:
            first = self._resolver.resolve(AMAMI_EXTRA_STOP.match(lines[0])["port"])
            last = self._resolver.resolve(AMAMI_EXTRA_STOP.match(lines[-1])["port"])
            if first is not None and last is not None and first.id == last.id:
                return self._build_roundtrip_extra(ship_name, "《臨時便運航》", stops)
        joined = [f"{head} {times}" for head, times in stops]
        direction = self._extra_direction_from_endpoints(joined)
        if not direction:
            return None
        voyage = self._build_extra_voyage(
            ship_name, "《臨時便運航》", direction, joined
        )
        return (voyage,) if voyage is not None else None
