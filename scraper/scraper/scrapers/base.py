import enum
import hashlib
import json
from abc import ABC, abstractmethod
from datetime import datetime
from functools import cached_property

import structlog
from sqlalchemy import delete, or_, select
from sqlalchemy.orm import Session

from scraper.db.models import (
    DepartureStatus,
    OperationStatus,
    Route,
    RouteStop,
    ScraperLog,
    ScraperStatusEnum,
)
from scraper.utils.http import create_session
from scraper.utils.ports import PortResolver

log = structlog.get_logger()


class BaseScraper(ABC):
    """Abstract base class for all ferry company scrapers."""

    company_id: int

    def __init__(
        self, session: Session, company_id: int, *, retry_post: bool = False
    ) -> None:
        self.session = session
        self.company_id = company_id
        self.http = create_session(retry_post=retry_post)
        self._log = log.bind(scraper=self.__class__.__name__, company_id=company_id)
        # この回に1行も書かない便の replace_source（parse_departures() が入れる。ルール6）
        self.unwritten_sources: list[tuple] = []

    @abstractmethod
    def fetch(self) -> str:
        """Fetch raw HTML from the ferry company website."""
        ...

    @abstractmethod
    def parse(self, html: str) -> list[dict]:
        """
        Parse HTML into a list of operation status dicts.

        Each dict must contain:
            - route_id: int
            - status: OperationStatusEnum
            - valid_date: date
            - scraped_at: datetime
        Optional keys:
            - status_detail: str
            - departure_time: datetime
            - arrival_time: datetime
            - source_url: str
        """
        ...

    def parse_departures(self) -> list[dict]:
        """
        港別（出発港 × 出港日 × 船）のレコードを返す。fetch() / parse() の後に呼ばれる。
        港別に対応していない会社はデフォルトの [] のまま。

        Each dict must contain:
            - route_id: int
            - port_id: int
            - departure_date: date
            - status: OperationStatusEnum | None（None = 運航予定）
        Optional keys:
            - ship_name: str（便が無い行は ""）
            - status_detail: str
            - scheduled_departure_at / scheduled_arrival_at: datetime
            - operated_by_company_id: int（他社が運航している no_service 行）
            - source_url: str
            - skips_ports_after: bool（臨時便の行：この港を出たあと、運航の最後の港までに抜港がある。既定 False）
            - freeze_after_departure: bool（出港済みの行を更新・作成しない）
            - replace_scope: (route_id, port_id, departure_date)（このキーで今回に無い船の行を消す）
            - replace_source: (route_id, port_id, source_url)（同じ便の行のうち、今回書かなかった日付・船の行を消す。
              出港済みの行を残すのは freeze_after_departure の便だけ。route_id・port_id が None なら絞らない）

        この回に1行も書かない便（同じキーの別の便に負けた便など）の replace_source は、レコードに
        混ぜずに self.unwritten_sources に入れる。ルール6で、その便の古い行が全部消える。
        """
        return []

    def run(self) -> None:
        started_at = datetime.now()
        scraper_log = ScraperLog(
            ferry_company_id=self.company_id,
            started_at=started_at,
            status=ScraperStatusEnum.running,
        )
        self.session.add(scraper_log)
        self.session.flush()

        try:
            html = self.fetch()
            records = self.parse(html)
            created, updated = self._upsert(records, html)
            # 航路単位の DB エラーはここで出す（港別の SAVEPOINT の中で出ると港別のエラー扱いになるため）
            self.session.flush()
        except Exception as exc:
            # flush に失敗した Session はロールバックしないとコミットできないので、
            # 今回の書き込みを捨てて failed のログだけ残す
            self.session.rollback()
            self.session.add(
                ScraperLog(
                    ferry_company_id=self.company_id,
                    started_at=started_at,
                    finished_at=datetime.now(),
                    status=ScraperStatusEnum.failed,
                    error_message=str(exc),
                )
            )
            self._log.error("scraper_error", error=str(exc))
            return

        departures_error = None
        try:
            # 港別の処理は SAVEPOINT の中で行い、失敗してもここだけ戻す
            with self.session.begin_nested():
                departures = self.parse_departures()
                d_created, d_updated = self._upsert_departures(departures)
                self.session.flush()
            self._log.info("departures_done", created=d_created, updated=d_updated)
        except Exception as exc:
            departures_error = f"departures: {exc}"
            self._log.error("departures_error", error=str(exc))

        scraper_log.status = ScraperStatusEnum.success
        scraper_log.finished_at = datetime.now()
        scraper_log.records_created = created
        scraper_log.records_updated = updated
        scraper_log.error_message = departures_error
        self._log.info("scraper_done", created=created, updated=updated)

    def _upsert(self, records: list[dict], html: str) -> tuple[int, int]:
        """Insert or update operation_statuses; skip if raw HTML unchanged."""
        created = updated = 0
        html_hash = hashlib.sha256(html.encode()).hexdigest()

        for rec in records:
            existing = self.session.execute(
                select(OperationStatus).where(
                    OperationStatus.route_id == rec["route_id"],
                    OperationStatus.valid_date == rec["valid_date"],
                )
            ).scalar_one_or_none()

            if existing:
                if existing.raw_html_hash == html_hash:
                    continue  # No change
                existing.status = rec["status"]
                existing.status_detail = rec.get("status_detail")
                existing.departure_time = rec.get("departure_time")
                existing.arrival_time = rec.get("arrival_time")
                existing.scraped_at = rec.get("scraped_at", datetime.now())
                existing.source_url = rec.get("source_url")
                existing.raw_html_hash = html_hash
                updated += 1
            else:
                status = OperationStatus(
                    route_id=rec["route_id"],
                    status=rec["status"],
                    status_detail=rec.get("status_detail"),
                    departure_time=rec.get("departure_time"),
                    arrival_time=rec.get("arrival_time"),
                    valid_date=rec["valid_date"],
                    scraped_at=rec.get("scraped_at", datetime.now()),
                    source_url=rec.get("source_url"),
                    raw_html_hash=html_hash,
                )
                self.session.add(status)
                created += 1

        return created, updated

    # ------------------------------------------------------------------
    # 港別（departure_statuses）
    # ------------------------------------------------------------------

    @staticmethod
    def _departure_hash(rec: dict) -> str:
        """status・status_detail・ship_name・各日時・operated_by（・skips_ports_after）の SHA-256。

        skips_ports_after は True のときだけ足す。列を足す前の行（False）のハッシュを変えず、
        最初の回に全部の行を書き直さないため（16-extra-skip-flag research R4）。
        """

        def norm(v):
            if isinstance(v, enum.Enum):
                return v.value
            if hasattr(
                v, "isoformat"
            ):  # date / datetime（テストで差し替えたサブクラスも含む）
                return v.isoformat()
            return v

        payload = [
            norm(rec.get("status")),
            rec.get("status_detail"),
            rec.get("ship_name") or "",
            norm(rec.get("scheduled_departure_at")),
            norm(rec.get("scheduled_arrival_at")),
            rec.get("operated_by_company_id"),
        ]
        if rec.get("skips_ports_after"):
            payload.append(True)
        if rec.get("actual_arrival_port_id") is not None:
            payload.append({"actual_arrival_port_id": rec["actual_arrival_port_id"]})
        return hashlib.sha256(
            json.dumps(payload, ensure_ascii=False).encode()
        ).hexdigest()

    def _upsert_departures(self, records: list[dict]) -> tuple[int, int]:
        """departure_statuses を更新する（data-model.md の更新ルール1〜5）。

        1. 行が無い → INSERT
        2. content_hash が同じ → checked_at だけ更新
        3. content_hash が違う → 内容と scraped_at・checked_at を更新
        4. freeze_after_departure で出港済み → 既存行は一切更新しない。既存行が無ければ INSERT しない
           （出港済みかは今回の出港予定で判定する。遅延で後ろにずれた便は、まだ更新する）
        5. replace_scope があれば、そのキーで今回に無い ship_name の行を消す（出港済みの行は残す）。
           消すのは同じ source_url の行だけ（別の出どころの行は、同じ航路・港・日付でも消さない）
        6. replace_source (route_id, port_id, source_url) があれば、その source_url（＝同じ便）の行のうち、
           今回その replace_source で書かなかったキー (route_id, port_id, departure_date, ship_name) の行を
           消す。route_id・port_id が None ならその列では絞らない（便の行が航路・港をまたいでも消せる）。遅延で出港日がずれたときに、前の日付の行を
           残さないため。古い行は同じ便の新しい情報で置き換わったものなので、出港予定を
           過ぎていても消す（元の出港時刻の後に遅延が発表されることがある）。
           ただし freeze_after_departure の便は、ルール4に合わせて出港済みの行を残す。
           self.unwritten_sources の replace_source は、書いたキーが無いものとして扱う

        ルール5・6で消す前に flush する（本番の SessionLocal は autoflush=False。同じ回に上書きした
        行を、古い source_url で消さないため）。
        """
        now = datetime.now()
        created = updated = 0
        scopes: dict[tuple, set[str]] = {}
        sources: dict[tuple, set[tuple]] = {}
        frozen_sources: set[tuple] = set()
        processed: set[tuple] = set()

        for source in self.unwritten_sources:
            sources.setdefault(tuple(source), set())

        for rec in records:
            source = rec.get("replace_source")
            ship_name = rec.get("ship_name") or ""
            key = (rec["route_id"], rec["port_id"], rec["departure_date"], ship_name)
            scope = rec.get("replace_scope")
            if scope is not None:
                scopes.setdefault((*scope, rec.get("source_url")), set()).add(ship_name)
            if source is not None:
                sources.setdefault(tuple(source), set()).add(key)
                if rec.get("freeze_after_departure"):
                    frozen_sources.add(tuple(source))
            if key in processed:
                self._log.warning("departure_duplicate_key", key=[str(k) for k in key])
                continue
            processed.add(key)

            status = rec.get("status")
            status_value = status.value if isinstance(status, enum.Enum) else status
            content_hash = self._departure_hash(rec)
            freeze = bool(rec.get("freeze_after_departure"))

            existing = self.session.execute(
                select(DepartureStatus).where(
                    DepartureStatus.route_id == key[0],
                    DepartureStatus.port_id == key[1],
                    DepartureStatus.departure_date == key[2],
                    DepartureStatus.ship_name == key[3],
                )
            ).scalar_one_or_none()

            if existing is not None:
                # 出港したかは、今回取れた出港予定（遅延で後ろにずれていればそちら）で判定する
                departure_at = (
                    rec.get("scheduled_departure_at") or existing.scheduled_departure_at
                )
                if freeze and departure_at is not None and departure_at < now:
                    continue  # 出港済みで確定（checked_at も進めない）
                if existing.content_hash == content_hash:
                    existing.checked_at = now
                    # 同じ内容を別の便が書いた。出どころは書き換える（古い便のルール6で消されないため）
                    existing.source_url = rec.get("source_url")
                    continue
                existing.status = status_value
                existing.status_detail = rec.get("status_detail")
                existing.scheduled_departure_at = rec.get("scheduled_departure_at")
                existing.scheduled_arrival_at = rec.get("scheduled_arrival_at")
                existing.actual_arrival_port_id = rec.get("actual_arrival_port_id")
                existing.operated_by_company_id = rec.get("operated_by_company_id")
                existing.skips_ports_after = bool(rec.get("skips_ports_after"))
                existing.source_url = rec.get("source_url")
                existing.content_hash = content_hash
                existing.scraped_at = now
                existing.checked_at = now
                updated += 1
            else:
                dep_at = rec.get("scheduled_departure_at")
                if freeze and dep_at is not None and dep_at < now:
                    continue  # 出港後の初回取得は、今の船ステータスを過去の便に当てはめない
                self.session.add(
                    DepartureStatus(
                        route_id=key[0],
                        port_id=key[1],
                        departure_date=key[2],
                        ship_name=ship_name,
                        status=status_value,
                        status_detail=rec.get("status_detail"),
                        scheduled_departure_at=dep_at,
                        scheduled_arrival_at=rec.get("scheduled_arrival_at"),
                        actual_arrival_port_id=rec.get("actual_arrival_port_id"),
                        operated_by_company_id=rec.get("operated_by_company_id"),
                        skips_ports_after=bool(rec.get("skips_ports_after")),
                        source_url=rec.get("source_url"),
                        content_hash=content_hash,
                        scraped_at=now,
                        checked_at=now,
                    )
                )
                created += 1

        self.session.flush()

        for (route_id, port_id, departure_date, source_url), names in scopes.items():
            self.session.execute(
                delete(DepartureStatus)
                .where(
                    DepartureStatus.route_id == route_id,
                    DepartureStatus.port_id == port_id,
                    DepartureStatus.departure_date == departure_date,
                    DepartureStatus.source_url == source_url,
                    DepartureStatus.ship_name.not_in(names),
                    or_(
                        DepartureStatus.scheduled_departure_at.is_(None),
                        DepartureStatus.scheduled_departure_at >= now,
                    ),
                )
                .execution_options(synchronize_session="fetch")
            )

        for source, written in sources.items():
            route_id, port_id, source_url = source
            query = select(DepartureStatus).where(
                DepartureStatus.source_url == source_url
            )
            if route_id is not None:
                query = query.where(DepartureStatus.route_id == route_id)
            if port_id is not None:
                query = query.where(DepartureStatus.port_id == port_id)
            if source in frozen_sources:
                query = query.where(
                    or_(
                        DepartureStatus.scheduled_departure_at.is_(None),
                        DepartureStatus.scheduled_departure_at >= now,
                    )
                )
            stale = self.session.execute(query).scalars()
            for row in stale:
                key = (row.route_id, row.port_id, row.departure_date, row.ship_name)
                if key not in written:
                    self.session.delete(row)

        return created, updated


def _is_abstract(cls: type) -> bool:
    """抽象メソッドが残っているか。__init_subclass__ の時点では __abstractmethods__ がまだ親のままなので自前で見る。"""
    return any(
        getattr(getattr(cls, name, None), "__isabstractmethod__", False)
        for name in dir(cls)
    )


class TwoWayScraper(BaseScraper):
    """下り・上りの2航路を持つ会社のスクレイパー。航路・寄港順・港名の引き当てを遅延ロードする。

    ROUTE_ORIGINS を決めないと、具体クラス（抽象メソッドが残っていないクラス）を定義した時点で
    TypeError になる。mixin や中間の抽象クラスは決めなくてよい（具体クラスが継いでいればよい）。

    cached_property のキャッシュは run() の頭で _reset_caches() を呼んで捨てる
    （同じインスタンスで run() をもう一度呼んでも、DB を読み直す）。
    """

    # (下りの始発港, 上りの始発港)。routes.origin_port と比べる
    ROUTE_ORIGINS: tuple[str, str]

    def __init_subclass__(cls, **kwargs) -> None:
        super().__init_subclass__(**kwargs)
        if _is_abstract(cls):
            return
        origins = getattr(cls, "ROUTE_ORIGINS", None)
        if (
            not isinstance(origins, tuple)
            or len(origins) != 2
            or not all(isinstance(o, str) and o for o in origins)
            or origins[0] == origins[1]
        ):
            raise TypeError(
                f"{cls.__name__}.ROUTE_ORIGINS には (下りの始発港, 上りの始発港) の"
                f"2つの違う港名を入れること（今は {origins!r}）"
            )

    def run(self) -> None:
        self._reset_caches()
        super().run()

    def _reset_caches(self) -> None:
        """このクラス（と親）の cached_property のキャッシュを全部捨てる。"""
        for klass in type(self).__mro__:
            for name, attr in vars(klass).items():
                if isinstance(attr, cached_property):
                    self.__dict__.pop(name, None)

    @cached_property
    def _routes(self) -> tuple[Route | None, Route | None]:
        """(down_route, up_route)。origin_port で判定。無い方向は None。

        同じ始発港の有効な航路が2件以上あれば、id がいちばん小さい航路を使って警告を出す。
        """
        routes = (
            self.session.execute(
                select(Route)
                .where(
                    Route.ferry_company_id == self.company_id,
                    Route.active.is_(True),
                )
                .order_by(Route.id)
            )
            .scalars()
            .all()
        )
        picked: list[Route | None] = []
        for origin in self.ROUTE_ORIGINS:
            matched = [r for r in routes if r.origin_port == origin]
            if len(matched) > 1:
                self._log.warning(
                    "route_ambiguous",
                    origin_port=origin,
                    route_ids=[r.id for r in matched],
                    used=matched[0].id,
                )
            picked.append(matched[0] if matched else None)
        return picked[0], picked[1]

    @cached_property
    def _stops(self) -> dict[int, list[RouteStop]]:
        """route_id → 寄港順（stop_order 昇順）。_routes の航路だけ。"""
        route_ids = [r.id for r in self._routes if r]
        if not route_ids:
            return {}
        rows = (
            self.session.execute(
                select(RouteStop)
                .where(RouteStop.route_id.in_(route_ids))
                .order_by(RouteStop.route_id, RouteStop.stop_order)
            )
            .scalars()
            .all()
        )
        result: dict[int, list[RouteStop]] = {}
        for row in rows:
            result.setdefault(row.route_id, []).append(row)
        return result

    @cached_property
    def _resolver(self) -> PortResolver:
        """港名 → 港（ports の名前・別名）。"""
        return PortResolver.from_session(self.session)
