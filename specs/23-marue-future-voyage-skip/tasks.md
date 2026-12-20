# Tasks: マルエーの先の便にも、便がはっきり書いてある抜港を出す

**Input**: [spec.md](spec.md)・[plan.md](plan.md)・[research.md](research.md)

## Phase 1: Setup

- [X] T001 2026-12-20 16:41 ごろのあけぼの詳細ページ（h4「■12月21日（月）上り便…運航遅延と条件付き運航」・本文に「亀徳港には寄港いたしません」）を `scraper/tests/fixtures/marue/ship_detail_akebono_20261220b.html` に保存する。問い合わせ先の電話番号の段落はそのまま（公開されている代理店の番号）

## Phase 2: Foundational

- [X] T002 `scraper/scraper/utils/port_notice.py` に `detail_heading(detail_html) -> str | None`（`div.status-archive` の h4 の文字列。改行は `<br>` ごとに改行）を足し、本文の取り出しを `detail_body(detail_html)` として公開する（中身は今の `_detail_body`）

## Phase 3: User Story 1 - 翌日の便の抜港が港のページに出る (P1)

**Goal**: 告知の便が1つだけの詳細ページの抜港を、その先の便の港の行に出す（FR-001〜FR-004）
**Independent Test**: T001 の詳細ページで 12/21 那覇発上り（先の便）の亀徳だけ `skipped`、ほかの港は `delayed`

- [X] T003 [US1] `scraper/tests/test_marue_ferry.py` にテストを足す：(a) SC-001：あけぼのの今の便を 12/19 鹿児島発下り、12/21 那覇発上りを先の便にして、亀徳だけ `skipped`（詳細に「亀徳港には寄港いたしません」）・那覇・本部・与論・和泊・名瀬は `delayed`、(b) h4 に便が2つ以上 → 当てない（既存の `test_future_voyage_line_status_ignores_port_notices` が引き続き通ることで確かめる）、(c) 本文に別の日付・方向の便が出てくる → 当てない、(d) h4 の日付が先の便の出港日と違う → 当てない、(e) 便の行が欠航 → 全港 `cancelled`、(f) 抜粋に行が無い → 運航予定のまま
- [X] T004 [US1] `scraper/scraper/scrapers/marue_ferry/voyages.py` に `_announced_voyage(ship) -> tuple[date, str] | None`（h4 の `VOYAGE_LINE` がちょうど1つ・本文に別の (日付, 方向) が無ければその (出港日, 方向)。船ごとに1回だけ計算）と `_announced_skips(ship) -> dict[int, str]`（本文だけの `extract_port_notices` の skip。port_id → 文）を足す
- [X] T005 [US1] `scraper/scraper/scrapers/marue_ferry/voyages.py` の `_future_voyage_status` で、行があり状態が欠航・運休・便なしでなく、告知の便が (始発港の出港日, 航路の方向) と同じなら、その港の skip を `skipped`・文で返す（`_line_port_status` より先）。docstring とモジュールの説明を更新する

## Phase 4: Polish

- [X] T006 [P] `specs/11-marue-voyage-lines/spec.md` の FR-004 と Edge Cases の「先の便の行が条件付」を、23-marue-future-voyage-skip に合わせて書き換える（FR-005）
- [X] T007 `make test-scraper`・`make lint-scraper` を通す

## Dependencies

T001・T002 → T003 → T004 → T005 → T007。T006 はいつでも
