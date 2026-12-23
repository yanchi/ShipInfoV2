"""折り返し運航の告知（specs/27-turnback-voyage）。

「12/24(木)北埠頭(鹿児島本港)16:00発⇒喜界島折り返し運航《鹿児島⇒喜界⇒鹿児島》」のように、
始発港を出た便が途中の港で引き返す告知を、抜粋・詳細ページの見出しと本文から読む。

- 折り返す便（始発港の出港日・方向）：折り返し港とそれより先の港 → skipped、手前の港 → delayed
- 船が終点で折り返して走るはずだった反対方向の便（始発港 ＝ 折り返す便の終点、出港日 ＝ 終点の着日）：
  折り返し港より手前の港 → skipped、折り返し港とそれより先の港 → delayed
  （告知の経路しだいで寄らないこともあるが、抜港とは言い切れないので条件付・遅延にする）
- status_detail は告知の行
- 誤判定より取りこぼし: 仮定の文・始発港から書いていない告知・航路に無い港・終点で折り返す告知は読まない。
  1つの便に違う折り返し港の告知が2つあれば、その便は読まない
- 便は (航路, 港の出港日) から始発港の出港日を出して合わせる（同じ航路を1日に2回走らない。SAME_VOYAGE と同じ前提）

時刻（specs/28-turnback-times）:
- 条件付・遅延にした行の出港時刻は、告知にその港・その日の「HH:MM発」がちょうど1つあればその時刻
  （「12/25(金)喜界3:00着/3:30発」→ 喜界の 12/25 上りは 3:30 発）。船に折り返しの告知が1つのときだけ読む
- 着の時刻は書かない（None。画面に出ない）。折り返す便は終点に着かず、反対方向の便は戻る日が便検索の着の日と
  違うことがあり、DB の着日時から始発港の出港日を出す決まり（24-marue-detail-times R3）を崩すため
"""

import re
from dataclasses import replace
from datetime import date, datetime, timedelta

from scraper.db.models import OperationStatusEnum, RouteStop
from scraper.scrapers.marue_ferry.common import (
    TURNBACK,
    TURNBACK_TIME,
    TurnbackVoyage,
    nearest_date,
)
from scraper.scrapers.marue_ferry.state import MarueState
from scraper.utils.port_notice import detail_body, detail_heading

# 仮定・案内の文（port_notice の除外と同じ語）
_HYPOTHETICAL = ("場合", "ことがあります", "可能性", "問い合わせ")


class TurnbackMixin(MarueState):
    _turnback_cache: tuple[TurnbackVoyage, ...]

    def _turnbacks(self) -> tuple[TurnbackVoyage, ...]:
        """全船の折り返し運航の告知（1回の実行で1度だけ読む）。"""
        if not hasattr(self, "_turnback_cache"):
            self._turnback_cache = self._read_turnbacks()
        return self._turnback_cache

    def _read_turnbacks(self) -> tuple[TurnbackVoyage, ...]:
        today = getattr(self, "_valid_date", None) or date.today()
        details = getattr(self, "_ship_details", {})
        found: dict[tuple[str, int, date], TurnbackVoyage | None] = {}
        texts: dict[str, str] = {}
        for ship in getattr(self, "_ships", {}).values():
            parts = [ship.excerpt or ""]
            html = details.get(ship.name)
            if html:
                parts += [detail_heading(html) or "", detail_body(html) or ""]
            texts[ship.name] = "\n".join(parts)
            for line in texts[ship.name].split("\n"):
                line = line.strip()
                if not line or any(w in line for w in _HYPOTHETICAL):
                    continue
                for m in TURNBACK.finditer(line):
                    voyage = self._turnback_voyage(ship.name, m, line, today)
                    if voyage is None:
                        continue
                    key = (voyage.ship_name, voyage.route_id, voyage.departure_date)
                    if key not in found:
                        found[key] = voyage
                        continue
                    cur = found[key]
                    if cur is not None and cur.turn_port_id != voyage.turn_port_id:
                        self._log.warning(
                            "turnback_conflict",
                            ship=ship.name,
                            route_id=voyage.route_id,
                            date=str(voyage.departure_date),
                        )
                        found[key] = None
        voyages = [v for v in found.values() if v is not None]
        # 時刻は、船に折り返しの告知が1つのときだけ（どの便の時刻か分かるように）
        return tuple(
            replace(v, times=self._read_turnback_times(texts[v.ship_name], today))
            if sum(w.ship_name == v.ship_name for w in voyages) == 1
            else v
            for v in voyages
        )

    def _read_turnback_times(
        self, text: str, today: date
    ) -> tuple[tuple[int, datetime | None, datetime | None], ...]:
        """告知の「M/D(曜)港HH:MM着/HH:MM発」→ (port_id, 着, 発) の並び。港が読めない・時刻の無いものは捨てる。"""
        times: list[tuple[int, datetime | None, datetime | None]] = []
        for m in TURNBACK_TIME.finditer(text):
            if m.group("arr") is None and m.group("dep") is None:
                continue
            d = nearest_date(int(m.group("month")), int(m.group("day")), today)
            ports = self._resolver.find_occurrences(m.group("port"))
            if d is None or not ports:
                continue

            def at(hour: str | None, minute: str | None) -> datetime | None:
                if hour is None or minute is None:
                    return None
                h, mi = int(hour), int(minute)
                if h > 23 or mi > 59:
                    return None
                return datetime(d.year, d.month, d.day, h, mi)

            entry = (
                ports[-1][2].id,
                at(m.group("arr"), m.group("arr_min")),
                at(m.group("dep"), m.group("dep_min")),
            )
            if (entry[1] is not None or entry[2] is not None) and entry not in times:
                times.append(entry)
        return tuple(times)

    def _turnback_times(
        self,
        ship_name: str,
        route_id: int,
        port_id: int,
        d: date,
        departure_at: datetime | None,
        arrival_at: datetime | None,
    ) -> tuple[datetime | None, datetime | None]:
        """折り返し運航で条件付・遅延にした行の (出港, 着)。それ以外の行は渡した時刻のまま（28-turnback-times）。"""
        found = self._turnback_match(ship_name, route_id, port_id, d)
        if found is None or found[0] != OperationStatusEnum.delayed:
            return departure_at, arrival_at
        departures = {
            dep
            for p, _, dep in found[1].times
            if p == port_id and dep is not None and dep.date() == d
        }
        if len(departures) == 1:
            departure_at = next(iter(departures))
        return departure_at, None

    def _turnback_voyage(
        self, ship_name: str, m: re.Match[str], line: str, today: date
    ) -> TurnbackVoyage | None:
        """正規表現の一致 → TurnbackVoyage。始発港・折り返し港が航路に合わなければ None（警告）。"""
        departure_date = nearest_date(int(m.group("month")), int(m.group("day")), today)
        origins = self._resolver.find_occurrences(m.group("origin"))
        turns = self._resolver.find_occurrences(m.group("turn"))
        if departure_date is None or not origins or not turns:
            self._log.warning("turnback_unreadable", ship=ship_name, text=line[:80])
            return None
        origin_id, turn_id = origins[-1][2].id, turns[-1][2].id
        for route in (r for r in self._routes if r):
            stops = self._stops.get(route.id, [])
            if len(stops) < 3 or stops[0].port_id != origin_id:
                continue
            if turn_id not in [s.port_id for s in stops[1:-1]]:
                break
            return TurnbackVoyage(ship_name, route.id, departure_date, turn_id, line)
        self._log.warning("turnback_not_on_route", ship=ship_name, text=line[:80])
        return None

    def _return_route(self, route_id: int) -> tuple[int, list[RouteStop]] | None:
        """route_id の終点を始発港とする反対方向の航路 (route_id, 寄港順)。無ければ None。"""
        stops = self._stops.get(route_id, [])
        for route in (r for r in self._routes if r and r.id != route_id):
            other = self._stops.get(route.id, [])
            if stops and other and other[0].port_id == stops[-1].port_id:
                return route.id, other
        return None

    def _turnback_status(
        self, ship_name: str | None, route_id: int, port_id: int, d: date
    ) -> tuple[OperationStatusEnum, str] | None:
        """この航路・港・出港日の行が折り返し運航にかかれば (skipped か delayed, 告知の行)。"""
        found = self._turnback_match(ship_name, route_id, port_id, d)
        return (found[0], found[1].sentence) if found else None

    def _turnback_match(
        self, ship_name: str | None, route_id: int, port_id: int, d: date
    ) -> tuple[OperationStatusEnum, TurnbackVoyage] | None:
        """この航路・港・出港日の行がかかる折り返し運航の告知と、その港の状態（skipped か delayed）。

        ship_name が None なら船を問わない（便検索が0件・日時なしの行）。
        """
        for tb in self._turnbacks():
            if ship_name is not None and tb.ship_name != ship_name:
                continue
            stops = self._stops.get(tb.route_id, [])
            if route_id == tb.route_id:
                index = self._voyage_index(stops, port_id, d, tb.departure_date)
                turn = self._stop_index(stops, tb.turn_port_id)
                if index is None or turn is None:
                    continue
                skipped = index >= turn
            else:
                back = self._return_route(tb.route_id)
                if back is None or back[0] != route_id:
                    continue
                back_stops = back[1]
                # 反対方向の便の始発港の出港日 ＝ 折り返す便の終点の着日
                back_date = tb.departure_date + timedelta(
                    days=stops[-1].day_offset - stops[0].day_offset
                )
                index = self._voyage_index(back_stops, port_id, d, back_date)
                turn = self._stop_index(back_stops, tb.turn_port_id)
                if index is None or turn is None:
                    continue
                skipped = index < turn
            status = (
                OperationStatusEnum.skipped if skipped else OperationStatusEnum.delayed
            )
            return status, tb
        return None

    @staticmethod
    def _stop_index(stops: list[RouteStop], port_id: int) -> int | None:
        return next((i for i, s in enumerate(stops) if s.port_id == port_id), None)

    def _voyage_index(
        self, stops: list[RouteStop], port_id: int, d: date, origin_date: date
    ) -> int | None:
        """出港日 d のこの港の行が、始発港を origin_date に出る便のものなら寄港順の位置（終点は除く）。"""
        index = self._stop_index(stops[:-1], port_id)
        if index is None:
            return None
        offset = stops[index].day_offset - stops[0].day_offset
        return index if d - timedelta(days=offset) == origin_date else None

    def _turnback_search_dates(self) -> set[tuple[int, int, date]]:
        """折り返す便と反対方向の便の、全港（終点を除く）の (route_id, port_id, 出港日)。"""
        keys: set[tuple[int, int, date]] = set()
        for tb in self._turnbacks():
            stops = self._stops.get(tb.route_id, [])
            voyages = [(tb.route_id, stops, tb.departure_date)]
            back = self._return_route(tb.route_id)
            if back is not None and stops:
                voyages.append(
                    (
                        back[0],
                        back[1],
                        tb.departure_date
                        + timedelta(days=stops[-1].day_offset - stops[0].day_offset),
                    )
                )
            for route_id, route_stops, origin_date in voyages:
                for stop in route_stops[:-1]:
                    keys.add(
                        (
                            route_id,
                            stop.port_id,
                            origin_date
                            + timedelta(
                                days=stop.day_offset - route_stops[0].day_offset
                            ),
                        )
                    )
        return keys
