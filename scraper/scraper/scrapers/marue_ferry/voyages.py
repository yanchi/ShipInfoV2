"""
港別情報（FR-006、utils/port_notice.py）:
- 船ステータスが欠航・運休・便なし → 全港そのまま
- 抜粋と船別詳細ページの本文から、言及された港を 抜港（寄港いたしません等）→ skipped、港変更・条件付 → delayed にする
- 「臨時便運航」は operating として読む（運休・条件付などの語があればそちらが先）
- 船ブロックのタグは全部読む（一番重いものが船のステータス。条件付・スケジュール変更かどうかは別に持つ）
- タグは船の全便ぶんをまとめたもの（「■10月20日(火)那覇発上り便…条件付き運航」「■10月21日(水)鹿児島新港発
  下り便…欠航」のように便ごとの状態が抜粋に並ぶ）。抜粋に便が2つ以上あり、その便（始発港の出港日・上り/下り）の
  行があれば、船のステータスの代わりにその行の状態を使う（航路単位も同じ）。行が無ければ船のステータスのまま（安全側）
- 便と行の照合は出港日の一致が先。途中の港から書いた行（「名瀬発下り便」）だけ、出港日〜下船日の範囲でも合わせる
- 抜粋に便の行があるのに今の便に合う行が無いとき（公式は変更のある便に行を書く）:
  出港前なら operating（港別情報は当てない）。ただしタグのほうが行より重い・条件付の行が無いなど、
  行の無い便の変更かもしれないときは船のタグのまま（voyage_tag_heavier_than_lines）。
  出港済みなら、公式は過ぎた便の行を消すので、前回記録したその港のステータスに戻す
- 先の便には港別情報を当てない（便の行の状態を全港に出す）。ただし船の詳細ページの見出し（h4）の便の行が
  ちょうど1つで、本文にほかの日付・方向の便が出てこなければ、本文はその便だけの告知なので、その便（方向が同じで
  見出しの日付が始発港の出港日）の確定の抜港だけは当てる（specs/23-marue-future-voyage-skip）
- 詳細ページが1便だけの告知なら、その便の行の書き込む出港・着の時刻は本文の港ごとの時刻にする
  （同じ日の中の変更だけ。便の判定は便検索の時刻のまま。specs/24-marue-detail-times）
- 船が条件付だけ（スケジュール変更・遅延のタグが無い）で港別情報がある → 言及の無い港は operating。
  港別情報が無い → 全港 delayed（port_notice_unmatched）。
  スケジュール変更・遅延のタグもある船は言及の無い港も船のステータスのまま（時刻が変わっているため）
- 抜港の港の検索結果に日時が無い（「－」）・0件でも、今の便がその港を抜港とする日なら
  skipped（時刻なし）の行を作る。「便なし」や行の欠落にしない
- skipped は港の行だけ。航路単位（operation_statuses）には書かない
"""

import re
from dataclasses import replace
from datetime import date, datetime, timedelta

from sqlalchemy import func, select

from scraper.db.models import (
    DepartureStatus,
    OperationStatusEnum,
)
from scraper.scrapers.marue_ferry.common import (
    SEARCH_ROWS,
    SEVERITY,
    SAME_VOYAGE,
    SearchRow,
    VoyageStatus,
    ShipInfo,
    RecordedVoyage,
    VOYAGE_LINE,
    DETAIL_STOP,
    DETAIL_TIME_PART,
    AnnouncedVoyage,
    nearest_date,
)
from scraper.scrapers.marue_ferry.state import MarueState
from scraper.utils.port_notice import (
    PortNotice,
    detail_body,
    detail_heading,
    extract_notice_text,
    extract_port_notices,
)


# 本文の便の書き方（「12月21日(月)那覇発/上り便」「10/5(月)鹿児島新港18:00発／下り便」）。
# 日付から方向までに「。」・改行を挟まないものだけ
BODY_VOYAGE = re.compile(
    r"(?P<month>\d{1,2})(?:月|/)(?P<day>\d{1,2})日?\s*[(（][^)）]*[)）]"
    r"[^。\n]{0,30}?(?P<direction>上り|下り)便"
)


class VoyagesMixin(MarueState):
    @staticmethod
    def _skipped_record(base: dict, ship_name: str, detail: str) -> dict:
        """時刻なしの抜港の行。"""
        return {
            **base,
            "ship_name": ship_name,
            "status": OperationStatusEnum.skipped,
            "status_detail": detail,
            "scheduled_departure_at": None,
            "scheduled_arrival_at": None,
            "operated_by_company_id": None,
        }

    def _skipped_on_any_current_voyage(
        self, route_id: int, port_id: int, d: date
    ) -> tuple[str, str] | None:
        """今の便のどれかが、この航路のこの港をこの日に抜港とするなら (船名, 告知の文)。"""
        for ship_name in sorted(self._current_voyage):
            detail = self._skipped_on_current_voyage(ship_name, route_id, port_id, d)
            if detail is not None:
                return ship_name, detail
        return None

    def _skipped_on_current_voyage(
        self, ship_name: str, route_id: int, port_id: int, d: date
    ) -> str | None:
        """その船の今の便が同じ航路にあり、その港が抜港で、出港日が d なら告知の文（無ければ None）。

        出港日 ＝ 今の便の下船日 −（終点の day_offset − その港の day_offset）
        """
        cur = self._current_voyage.get(ship_name)
        if cur is None or cur[0] != route_id:
            return None
        ship = getattr(self, "_ships", {}).get(ship_name)
        if ship is not None:
            ship = self._for_current_voyage(ship)
        if ship is not None and ship.use_recorded:
            # 港別情報は見ない。航行中の抜港は、前回その港に付けた skipped をそのまま保つ
            status, detail = self._recorded_voyage(
                ship_name, route_id, cur[1]
            ).ports.get((port_id, d), (None, None))
            if status == OperationStatusEnum.skipped and detail:
                return detail
            if not ship.tag_over_recorded:
                return None  # 港別情報は見ない
            ship = self._ships[ship_name]  # タグのほうが重い。タグ＋港別情報で決める
        if (
            ship is None
            or ship.assumed_operating
            or ship.status
            in (
                None,
                OperationStatusEnum.cancelled,
                OperationStatusEnum.suspended,
                OperationStatusEnum.no_service,
            )
        ):
            return None
        notice = next(
            (
                n
                for n in self._ship_notices(ship)
                if n.port_id == port_id and n.kind == "skip"
            ),
            None,
        )
        if notice is None:
            return None
        departure_date = self._departure_date(route_id, cur[1], port_id)
        return notice.sentence if departure_date == d else None

    def _recorded_voyages(
        self, now: datetime, searched: list[tuple[str, int, datetime]]
    ) -> list[tuple[str, int, datetime]]:
        """前回までに記録した、まだ着いていない便の (船名, route_id, 下船日時)。

        同じ船・同じ航路で下船日時が24時間以内なら同じ便とみなす（1往復に2日以上かかるので、
        同じ航路を1日に2回走ることはない）。今回の検索に出てくる便は検索のほうを使い、
        記録した行どうしで時刻が違えば、最後に確認した行の時刻を使う。
        """
        route_ids = [r.id for r in self._routes if r]
        if not route_ids:
            return []
        rows = self.session.execute(
            select(
                DepartureStatus.ship_name,
                DepartureStatus.route_id,
                DepartureStatus.scheduled_arrival_at,
                func.max(DepartureStatus.checked_at).label("checked_at"),
            )
            .where(
                DepartureStatus.route_id.in_(route_ids),
                SEARCH_ROWS,
                DepartureStatus.ship_name != "",
                DepartureStatus.scheduled_arrival_at > now,
            )
            .group_by(
                DepartureStatus.ship_name,
                DepartureStatus.route_id,
                DepartureStatus.scheduled_arrival_at,
            )
            .order_by(func.max(DepartureStatus.checked_at).desc())
        ).all()

        accepted = list(searched)
        result: list[tuple[str, int, datetime]] = []
        for r in rows:
            if any(
                ship == r.ship_name
                and route_id == r.route_id
                and abs(arrival - r.scheduled_arrival_at) < SAME_VOYAGE
                for ship, route_id, arrival in accepted
            ):
                continue
            voyage = (r.ship_name, r.route_id, r.scheduled_arrival_at)
            accepted.append(voyage)
            result.append(voyage)
        return result

    def _future_voyage_status(
        self,
        ship_name: str,
        ships: dict[str, ShipInfo],
        route_id: int,
        port_id: int,
        row: SearchRow,
    ) -> tuple[OperationStatusEnum | None, str | None]:
        """今の便より後の便の行：抜粋にその便の行があればその状態（全港同じ）、無ければ運航予定。

        港別情報は使わない（FR-004。どの便の話か書いていないことが多い）。ただし詳細ページがこの便だけの
        告知なら、確定の抜港だけは当てる（specs/23-marue-future-voyage-skip FR-001）。
        行に港の名前つきの条件付（conditional_ports）があれば、その港だけ delayed・ほかは operating
        （specs/20-amami-kaiun-route FR-014）。
        """
        ship = ships.get(ship_name)
        if ship is None or not ship.voyages or row.arrival_at is None:
            return None, None
        origin_date = self._departure_date(route_id, row.arrival_at)
        if origin_date is None:
            return None, None
        line = self._voyage_line(ship, route_id, origin_date, row.arrival_at.date())
        if line is None:
            return None, None
        if len(ship.voyages) >= 2 or line.conditional_ports:
            ship = replace(ship, status=line.status)
        if ship.status not in (
            None,
            OperationStatusEnum.cancelled,
            OperationStatusEnum.suspended,
            OperationStatusEnum.no_service,
        ):
            skip = self._announced_skips(ship.name, route_id, origin_date).get(port_id)
            if skip is not None:
                return OperationStatusEnum.skipped, skip
        line_status = self._line_port_status(ship, line.conditional_ports, port_id)
        if line_status is not None:
            return line_status
        if ship.status is None:
            return None, None
        return ship.status, self._ship_detail_text(ship)

    def _announced_for(
        self, ship_name: str, route_id: int, origin_date: date
    ) -> AnnouncedVoyage | None:
        """詳細ページがこの便（方向・始発港の出港日）だけの告知なら、その告知。違えば None。"""
        announced = self._announced_voyage(ship_name)
        if announced is None or (announced.departure_date, announced.direction) != (
            origin_date,
            self._directions.get(route_id),
        ):
            return None
        return announced

    def _announced_skips(
        self, ship_name: str, route_id: int, origin_date: date
    ) -> dict[int, str]:
        """詳細ページがこの便だけの告知なら、本文の確定の抜港（port_id → 文）。

        見出し（h4）の便の行がちょうど1つで、本文にほかの日付・方向の便が出てこないときだけ（23 R1・R2）。
        抜粋は全便ぶんの行が並ぶので使わない。
        """
        announced = self._announced_for(ship_name, route_id, origin_date)
        return announced.skips if announced else {}

    def _detail_times(
        self, ship_name: str, route_id: int, port_id: int, d: date, row: SearchRow
    ) -> tuple[datetime | None, datetime | None]:
        """書き込む (出港, 着) の時刻。詳細ページがこの便だけの告知なら本文の時刻（24-marue-detail-times）。

        本文の時刻の日付が便検索の時刻と違う日なら便検索の時刻のまま（便は着日時で見分けるため。R3）。
        """
        departure_at, arrival_at = row.departure_at, row.arrival_at
        if arrival_at is None:
            return departure_at, arrival_at
        origin_date = self._departure_date(route_id, arrival_at)
        announced = (
            self._announced_for(ship_name, route_id, origin_date)
            if origin_date
            else None
        )
        if announced is None:
            return departure_at, arrival_at
        stops = self._stops.get(route_id, [])
        terminal = stops[-1].port_id if stops else None

        def pick(
            new: datetime | None, old: datetime | None, kind: str
        ) -> datetime | None:
            if new is None or old is None or new == old:
                return old
            if new.date() != old.date():
                self._log.warning(
                    "detail_time_date_mismatch",
                    ship=ship_name,
                    route_id=route_id,
                    port_id=port_id,
                    date=str(d),
                    kind=kind,
                    search=str(old),
                    detail=str(new),
                )
                return old
            return new

        departure_at = pick(
            announced.times.get(port_id, (None, None))[1], departure_at, "departure"
        )
        if terminal is not None:
            arrival_at = pick(
                announced.times.get(terminal, (None, None))[0], arrival_at, "arrival"
            )
        return departure_at, arrival_at

    def _announced_voyage(self, ship_name: str) -> AnnouncedVoyage | None:
        """詳細ページの告知の便と本文の港別の内容。便が1つと言えなければ None（船ごとに1回）。"""
        if not hasattr(self, "_announced"):
            self._announced = {}
        if ship_name not in self._announced:
            self._announced[ship_name] = self._read_announced_voyage(ship_name)
        return self._announced[ship_name]

    def _read_announced_voyage(self, ship_name: str) -> AnnouncedVoyage | None:
        html = getattr(self, "_ship_details", {}).get(ship_name)
        if not html:
            return None
        heading = detail_heading(html) or ""
        body = detail_body(html) or ""
        today = getattr(self, "_valid_date", None) or date.today()

        def voyages(pattern: re.Pattern[str], text: str) -> set[tuple[date, str]]:
            found = set()
            for m in pattern.finditer(text):
                d = nearest_date(int(m.group("month")), int(m.group("day")), today)
                if d is not None:
                    found.add((d, m.group("direction")))
            return found

        lines = list(VOYAGE_LINE.finditer(heading))
        if len(lines) != 1:
            return None
        voyage = next(iter(voyages(VOYAGE_LINE, heading)), None)
        if voyage is None or voyages(BODY_VOYAGE, body) - {voyage}:
            return None
        skips = {
            n.port_id: n.sentence
            for n in extract_port_notices(body, self._resolver)
            if n.kind == "skip"
        }
        return AnnouncedVoyage(
            voyage[0], voyage[1], skips, self._read_detail_times(body, today)
        )

    def _read_detail_times(
        self, body: str, today: date
    ) -> dict[int, tuple[datetime | None, datetime | None]]:
        """本文の時刻の行 → port_id → (入港, 出港)。2回出てくる港は捨てる（R4）。"""
        times: dict[int, tuple[datetime | None, datetime | None]] = {}
        seen: set[int] = set()
        for line in body.split("\n"):
            m = DETAIL_STOP.match(line.strip())
            if m is None:
                continue
            d = nearest_date(int(m.group("month")), int(m.group("day")), today)
            occurrences = self._resolver.find_occurrences(m.group("port"))
            if d is None or not occurrences:
                continue
            port_id = occurrences[-1][2].id
            if port_id in seen:
                times.pop(port_id, None)
                continue
            seen.add(port_id)
            parts: dict[str, datetime] = {}
            for hour, minute, kind in DETAIL_TIME_PART.findall(m.group("times")):
                if int(hour) > 23 or int(minute) > 59:
                    break
                parts[kind] = datetime(d.year, d.month, d.day, int(hour), int(minute))
            else:
                times[port_id] = (parts.get("入港"), parts.get("出港"))
        return times

    def _line_port_status(
        self, ship: ShipInfo, ports: frozenset[int], port_id: int
    ) -> tuple[OperationStatusEnum, str | None] | None:
        """港の名前つきの条件付の行（FR-014）：書いてある港は delayed（詳細は抜粋）、ほかの港は operating。

        行が条件付でない（欠航・運休など）・港の名前が無ければ None（今まで通りの決め方）。
        """
        if not ports or ship.status != OperationStatusEnum.delayed:
            return None
        if port_id in ports:
            return OperationStatusEnum.delayed, ship.excerpt or None
        return OperationStatusEnum.operating, None

    def _current_voyage_status(
        self,
        ship_name: str,
        ships: dict[str, ShipInfo],
        route_id: int,
        port_id: int,
        d: date,
        departure_at: datetime | None,
    ) -> tuple[OperationStatusEnum, str | None]:
        """今の便の行のステータス：船ステータス（船ブロックに無ければ unknown）に港別情報を重ねる（FR-006）。"""
        ship = ships.get(ship_name)
        if ship is None or ship.status is None:
            self._log.warning(
                "ship_not_found", ship=ship_name, route_id=route_id, port_id=port_id
            )
            return OperationStatusEnum.unknown, None

        original = ship
        ship = self._for_current_voyage(ship)
        if (
            ship.use_recorded
            and ship.tag_over_recorded
            and (departure_at is None or departure_at > datetime.now())
        ):
            ship = original  # まだ出港していない港は、タグのほうが重いのでタグ＋港別情報で決める
        if ship.use_recorded:
            # 港別情報は見ない。前回その港に付けたステータスのまま（無ければその便で一番重いもの）
            arrival_at = self._current_voyage[ship_name][1]
            recorded = self._recorded_voyage(ship_name, route_id, arrival_at)
            status, detail = recorded.ports.get(
                (port_id, d), (ship.status, recorded.worst_detail)
            )
            # 以前読めなかった別便の告知を船タグで誤適用した行だけ取り消す。
            # 出港済みの行は保存時の freeze で維持する。
            if (
                status == OperationStatusEnum.cancelled
                and detail == original.excerpt
                and original.voyages
                and not ship.tag_over_recorded
                and all(
                    v.direction != self._directions[route_id] for v in original.voyages
                )
                and any(
                    st == OperationStatusEnum.operating
                    for st, _ in recorded.ports.values()
                )
            ):
                return OperationStatusEnum.operating, None
            return status, detail
        if ship.assumed_operating:
            return OperationStatusEnum.operating, None
        line_status = self._line_port_status(ship, ship.line_ports, port_id)
        if line_status is not None:
            return line_status
        if ship.status in (
            OperationStatusEnum.cancelled,
            OperationStatusEnum.suspended,
            OperationStatusEnum.no_service,
        ):
            return ship.status, self._ship_detail_text(ship)

        notices = self._ship_notices(ship)
        notice = next((n for n in notices if n.port_id == port_id), None)
        if notice is not None:
            status = (
                OperationStatusEnum.skipped
                if notice.kind == "skip"
                else OperationStatusEnum.delayed
            )
            detail = notice.sentence
            if notice.change_to and notice.change_to not in detail:
                detail += f"（変更先：{notice.change_to}）"
            return status, detail
        if ship.conditional and not ship.schedule_changed and notices:
            # 条件付の理由は言及された港にあるとみなす（遅延・スケジュール変更の船は全港そのまま）
            return OperationStatusEnum.operating, None
        return ship.status, self._ship_detail_text(ship)

    def _ship_notices(self, ship: ShipInfo) -> list[PortNotice]:
        """船ごとの港別情報（1回の実行で1度だけ抜き出す）。"""
        if ship.name not in self._notices:
            text = extract_notice_text(
                ship.excerpt, getattr(self, "_ship_details", {}).get(ship.name)
            )
            notices = extract_port_notices(text, self._resolver)
            if ship.conditional and not notices:
                self._log.warning(
                    "port_notice_unmatched", ship=ship.name, text=text[:200]
                )
            self._notices[ship.name] = notices
        return self._notices[ship.name]

    def _for_current_voyage(self, ship: ShipInfo) -> ShipInfo:
        """船の今の便の状態にした ShipInfo（今の便が分からなければそのまま）。"""
        cur = getattr(self, "_current_voyage", {}).get(ship.name)
        if cur is None:
            return ship
        route_id, arrival_at = cur
        origin_date = self._departure_date(route_id, arrival_at)
        if origin_date is None:
            return ship
        return self._for_voyage(ship, route_id, origin_date, arrival_at)

    def _departure_date(
        self, route_id: int, arrival_at: datetime, port_id: int | None = None
    ) -> date | None:
        """下船日時の便が、port_id の港（省略すれば始発港）を出る日。

        出港日 ＝ 下船日 −（終点の day_offset − その港の day_offset）。航路や港が分からなければ None。
        """
        stops = self._stops.get(route_id, [])
        start = (
            stops[0]
            if port_id is None and stops
            else next((s for s in stops if s.port_id == port_id), None)
        )
        if start is None:
            return None
        return arrival_at.date() - timedelta(
            days=stops[-1].day_offset - start.day_offset
        )

    def _for_voyage(
        self,
        ship: ShipInfo,
        route_id: int,
        origin_date: date,
        arrival_at: datetime | None,
    ) -> ShipInfo:
        """今の便（始発港の出港日・方向・下船日時）の状態にした ShipInfo。

        タグは全便ぶんなので、別の便の「欠航」が付いていることがある。
        - 便の行が0、またはタグが読めない船 → 船のまま
        - 行が合う → 行が1つだけならタグ（抜粋の文より確か）、2つ以上なら行の状態
        - 行が1つ以上あるのに合わない（公式は変更のある便に行を書く。FR-011）
          - 出港前 → 通常運航。ただし行の無い便の変更かもしれないとき（タグのほうが重い等）は船のまま
          - 出港済み → 前回記録したステータス（公式は過ぎた便の行を消すので、行が無いのは根拠にならない）
        港の行ごとに何度も呼ばれるので、結果は (船名, route_id, 出港日, 下船日時) でキャッシュする（警告も1回）。
        """
        if ship.status is None or not ship.voyages:
            return ship
        if not hasattr(self, "_voyage_cache"):
            self._voyage_cache = {}
        key = (ship.name, route_id, origin_date, arrival_at)
        if key not in self._voyage_cache:
            self._voyage_cache[key] = self._match_voyage(
                ship, route_id, origin_date, arrival_at
            )
        return self._voyage_cache[key]

    def _voyage_line(
        self, ship: ShipInfo, route_id: int, origin_date: date, arrival_date: date
    ) -> VoyageStatus | None:
        """その便（始発港の出港日〜下船日・方向）に合う抜粋の行。無ければ None。

        1. 出港日が同じ行を優先する
        2. 無ければ、途中の港から書いた行だけ、出港日〜下船日の範囲で合わせる（R1・R7）
        """
        direction = self._directions.get(route_id)
        same_direction = [v for v in ship.voyages if v.direction == direction]
        exact = next(
            (v for v in same_direction if v.departure_date == origin_date), None
        )
        if exact is not None:
            return exact
        return next(
            (
                v
                for v in same_direction
                if v.from_midway and origin_date <= v.departure_date <= arrival_date
            ),
            None,
        )

    def _match_voyage(
        self,
        ship: ShipInfo,
        route_id: int,
        origin_date: date,
        arrival_at: datetime | None,
    ) -> ShipInfo:
        arrival_date = arrival_at.date() if arrival_at else origin_date
        voyage = self._voyage_line(ship, route_id, origin_date, arrival_date)
        if voyage is not None:
            # 行が1つだけならタグ（抜粋の文より確か）。ただし港の名前つきの条件付の行は、
            # タグ（「スケジュール変更」など）で全港 delayed にしない（FR-014）
            if len(ship.voyages) < 2 and not voyage.conditional_ports:
                return ship
            return replace(
                ship,
                status=voyage.status,
                conditional=voyage.conditional,
                schedule_changed=voyage.schedule_changed,
                line_ports=voyage.conditional_ports,
            )

        def warn(assumed: str) -> None:
            self._log.warning(
                "voyage_not_in_excerpt",
                ship=ship.name,
                route_id=route_id,
                date=str(origin_date),
                assumed=assumed,
            )

        worst_line = max(SEVERITY.get(v.status, 0) for v in ship.voyages)
        tag_heavier = SEVERITY.get(ship.status, 0) > worst_line
        conditional_missing = ship.conditional and not any(
            v.conditional for v in ship.voyages
        )
        # 行の無い便の変更（欠航・条件付）がどこかにあり、今の便かもしれない
        tag_unsafe = tag_heavier or conditional_missing
        if tag_unsafe:
            self._log.warning(
                "voyage_tag_heavier_than_lines",
                ship=ship.name,
                route_id=route_id,
                date=str(origin_date),
                tag=ship.status.value,
                heaviest_line=max(
                    (v.status for v in ship.voyages),
                    key=lambda st: SEVERITY.get(st, 0),
                ).value,
                reason="tag_heavier" if tag_heavier else "conditional_missing",
            )

        if self._voyage_departed(ship.name, route_id, origin_date, arrival_at):
            recorded = self._recorded_voyage(ship.name, route_id, arrival_at)
            if recorded.worst is None:
                warn("ship_status")
                return ship
            warn("recorded")
            return replace(
                ship,
                status=recorded.worst,
                use_recorded=True,
                tag_over_recorded=tag_unsafe,
            )

        if tag_unsafe:
            return ship
        warn("operating")
        return replace(
            ship,
            status=OperationStatusEnum.operating,
            conditional=False,
            schedule_changed=False,
            assumed_operating=True,
        )

    def _voyage_departed(
        self,
        ship_name: str,
        route_id: int,
        origin_date: date,
        arrival_at: datetime | None,
    ) -> bool:
        """その便がもう出港したか（R7）。始発の出港日が今日より前、または一番早い乗船日時が今以前。"""
        if arrival_at is None:
            return False
        if origin_date < getattr(self, "_valid_date", date.today()):
            return True
        times = [
            row.departure_at
            for (rid, _, _), rows in getattr(self, "_searches", {}).items()
            if rid == route_id
            for row in rows or []
            if not row.is_other_company
            and row.ship_name == ship_name
            and row.arrival_at == arrival_at
            and row.departure_at is not None
        ]
        times.extend(self._recorded_voyage(ship_name, route_id, arrival_at).departures)
        return bool(times) and min(times) <= datetime.now()

    def _recorded_voyage(
        self, ship_name: str, route_id: int, arrival_at: datetime
    ) -> RecordedVoyage:
        """前回までに記録したその便の行。同じ船・同じ航路で下船日時の差が24時間未満なら同じ便（1回の実行で1度だけ引く）。"""
        if not hasattr(self, "_recorded_cache"):
            self._recorded_cache = {}
        key = (ship_name, route_id, arrival_at)
        if key not in self._recorded_cache:
            rows = self.session.execute(
                select(
                    DepartureStatus.port_id,
                    DepartureStatus.departure_date,
                    DepartureStatus.status,
                    DepartureStatus.status_detail,
                    DepartureStatus.scheduled_departure_at,
                ).where(
                    DepartureStatus.ship_name == ship_name,
                    DepartureStatus.route_id == route_id,
                    DepartureStatus.scheduled_arrival_at > arrival_at - SAME_VOYAGE,
                    DepartureStatus.scheduled_arrival_at < arrival_at + SAME_VOYAGE,
                    SEARCH_ROWS,
                )
            ).all()
            ports = {
                (r.port_id, r.departure_date): (
                    OperationStatusEnum(r.status),
                    r.status_detail,
                )
                for r in rows
                if r.status is not None
            }
            known = [(st, detail) for st, detail in ports.values() if st in SEVERITY]
            heaviest = max(known, key=lambda x: SEVERITY[x[0]]) if known else None
            self._recorded_cache[key] = RecordedVoyage(
                ports=ports,
                departures=tuple(
                    r.scheduled_departure_at
                    for r in rows
                    if r.scheduled_departure_at is not None
                ),
                worst=heaviest[0] if heaviest else None,
                worst_detail=heaviest[1] if heaviest else None,
            )
        return self._recorded_cache[key]
