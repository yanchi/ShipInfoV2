# Tasks: マルエーの詳細ページの変更後の時刻を出す

## Phase 1: Foundational

- [X] T001 `scraper/scraper/scrapers/marue_ferry/common.py` に `DETAIL_STOP`（本文の時刻の行）を足す
- [X] T002 `scraper/scraper/scrapers/marue_ferry/voyages.py` の `_read_announced_voyage` で、本文の時刻を port_id → (入港, 出港) にして告知の便と一緒に返す（2回出てくる港・航路に無い港は捨てる）。`state.py` の型を直す

## Phase 2: User Story 1 - 変更後の出港時刻・着時刻が分かる (P1)

- [X] T003 [US1] `scraper/tests/test_marue_ferry.py` にテスト：(a) SC-001 12/21 上りの5港の出港・着、亀徳は抜港のまま、(b) 12/19 下りの今の便（now 12/20 05:00）で名瀬の着が 12/20 15:00、(c) 日付をまたぐ時刻は使わず警告、(d) 告知の便が決まらない → 便検索の時刻（23 のテストの h4 に便2つのケース）
- [X] T004 [US1] `scraper/scraper/scrapers/marue_ferry/voyages.py` に `_detail_times(ship_name, route_id, port_id, row) -> (departure_at, arrival_at)` を足し、`scraper/scraper/scrapers/marue_ferry/statuses.py` の `parse_departures` で、状態が欠航・運休・便なし・抜港でない行の書き込む時刻に使う

## Phase 3: Polish

- [X] T005 モジュールの説明（`voyages.py`）を更新し、`make test-scraper`・`make lint-scraper` を通す

## Dependencies

T001 → T002 → T003 → T004 → T005
