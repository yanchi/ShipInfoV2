"""
AmamiKaiun (奄美海運) scraper. 鹿児島〜喜界〜知名航路（今は平土野まで。知名は 2025年6月から寄港休止）。

公式サイトはマルエーフェリーと同じ A"LINE のサイトで、運航状況ページの船ブロック・便検索・船の詳細ページの
作りも同じなので、MarueFerry を継いで会社ごとに違う値だけを上書きする
（Constitution 2.2.0 のディレクトリ規約・specs/20-amami-kaiun-route research R2・R3）。

- 運航状況ページ: https://www.aline-ferry.com/amami/
- 便検索の会社名: 「奄美海運」（マルエー・マリックスの行は他社の便）
- 他社運航の目印は付けない（その日に奄美海運の便が無くても、検索に出るマルエーの便は別の航路の便）
- 臨時便は読まない（範囲外）

抜粋の便の行の書き方がマルエーと違う（research R5）。1行に便を並べて、最後に状態を1つ書く:

    11/23(月)鹿児島発　下り便　　11/24(火)平土野発　上り便　　　欠航
    11/24(火)鹿児島発/下り便　11/25(水)平土野発/上り便　平土野港(徳之島)条件付き運航

状態の文に港の名前がある条件付は、その港だけ条件付にする（FR-014。VoyageStatus.conditional_ports）。
"""

import re
from datetime import date

from scraper.db.models import OperationStatusEnum
from scraper.scrapers.marue_ferry import MarueFerry, VoyageStatus
from scraper.scrapers.marue_ferry.common import nearest_date

# 便の参照「11/23(月)鹿児島発　下り便」「11/24(火)鹿児島発/下り便」
AMAMI_VOYAGE_REF = re.compile(
    r"(?P<month>\d{1,2})/(?P<day>\d{1,2})\s*[(（][^)）]*[)）]"
    r"\s*(?P<place>[^/／\s]*?発)[\s/／]*(?P<direction>上り|下り)便"
)

# 状態の文から取り除く括弧書き（「平土野港(徳之島)」の島名）
PARENTHESES = re.compile(r"\([^()]*\)|（[^（）]*）")


class AmamiKaiun(MarueFerry):
    ROUTE_ORIGINS = ("鹿児島", "平土野")
    STATUS_URL = "https://www.aline-ferry.com/amami/"
    OWN_COMPANY_WORD = "奄美海運"
    OPERATED_BY_SCRAPER = None
    EXTRA_VOYAGES = False

    def _parse_voyages(self, excerpt: str) -> tuple[VoyageStatus, ...]:
        """抜粋の便ごとの行。マルエーの書き方で読めればそれ、読めなければ奄美海運の書き方で読む。"""
        voyages = super()._parse_voyages(excerpt)
        if voyages:
            return voyages
        return self._parse_amami_voyages(excerpt)

    def _parse_amami_voyages(self, excerpt: str) -> tuple[VoyageStatus, ...]:
        """便の参照を順に拾い、参照のあとの空白でない文字（次の参照の手前まで）を、それまでの参照全部の状態にする。"""
        # 年は今日にいちばん近い日付になる年（マルエーの _parse_voyages と同じ）
        today = getattr(self, "_valid_date", None) or date.today()
        refs = list(AMAMI_VOYAGE_REF.finditer(excerpt))
        voyages: list[VoyageStatus] = []
        pending: list[re.Match[str]] = []
        for i, ref in enumerate(refs):
            pending.append(ref)
            end = refs[i + 1].start() if i + 1 < len(refs) else len(excerpt)
            text = excerpt[ref.end() : end].strip()
            # 状態のない便参照はまとめる。中点・読点・スラッシュだけも
            # 便参照の区切り（2026-12-24 のきかい）であり、状態ではない。
            if not text or re.fullmatch(r"[\s・、,，/／]+", text):
                continue
            voyages.extend(self._amami_voyage_statuses(pending, text, today))
            pending = []
        if pending:
            self._log.warning(
                "voyage_status_missing", text=excerpt[pending[0].start() :][:80]
            )
        return tuple(voyages)

    def _amami_voyage_statuses(
        self, refs: list[re.Match[str]], text: str, today: date
    ) -> list[VoyageStatus]:
        """状態の文 text を refs の便全部に当てる。読めなければ警告して空。"""
        words = PARENTHESES.sub("", text)
        status, conditional, schedule_changed = self._classify(
            [w for w in re.split(r"[・、\s]+", words) if w]
        )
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
