# Tasks: 他社運航の「運航予定」に時刻が無い理由を出す

**Input**: Design documents from `/specs/21-operator-time-note/`
**Prerequisites**: plan.md, spec.md, research.md, data-model.md, contracts/board-display.md, quickstart.md

**Tests**: このプロジェクトは表示の変更にもテストを付けているので、テストのタスクを入れる（先に書いて落ちることを確かめる）。

## Format: `[ID] [P?] [Story] Description`

## Phase 1: Setup

なし（依存・設定・マイグレーションの追加はない）。

## Phase 2: Foundational

- [X] T001 `PortBoardEntry` に `public bool $timePending = false` を最後の引数として足し、クラスの doc コメントに意味を書く（他社運航の目印だけから作った明日以降の運航予定で、時刻がまだ発表されていない。21-operator-time-note）in app/src/View/PortBoardEntry.php

## Phase 3: User Story 1 - 時刻がまだ出ていない理由が分かる (Priority: P1) 🎯 MVP

**Goal**: 他社運航の目印だけがある明日以降の「運航予定」の行に「時刻は〈会社名〉の発表後（前日ごろ）」を出す

**Independent Test**: マルエーの「便なし＋マリックス運航の目印」の行だけがある明日以降の日について、港のページの該当の行に一言が出て、今日の行・時刻のある行には出ないこと

### Tests for User Story 1

- [X] T002 [P] [US1] `testOperatedByOtherCompanyFutureIsScheduled` に `assertTrue($entries[0]->timePending)` を足し、`testOperatedByOtherCompanyTodayIsNoInfo`・`testOperatedByIsIgnoredWhenOperatorRowExists` ・`testInactiveOperatorIsTreatedAsNoService`（便なし）と便がある行（ルール2）のテストに `assertFalse(...->timePending)` を足す in app/tests/Service/PortBoardBuilderTest.php
- [X] T003 [P] [US1] 港のページのテストを足す：(a) 明日以降の日に他社運航の目印だけがある行に `.time-pending` が1つあり、文言が「時刻は〈運航会社名〉の発表後（前日ごろ）」で、「発」の時刻が無い (b) 今日の同じ形の行と、時刻のある運航予定の行には `.time-pending` が無い (c) 運航会社の会社ページにも (a) の行が `.time-pending` つきで出る（会社ページは全港のボードを `forCompany()` で絞るので、ルール3の行は運航会社のページに出る）。データは既存の `createPortBoardData()` などに合わせ、他社運航の目印（`operatedByCompany` を付けた no_service の行）を作れなければ、それを作るヘルパーを足す in app/tests/Controller/StatusControllerTest.php

### Implementation for User Story 1

- [X] T004 [US1] ルール3で、`$date > $today`（運航予定）のときだけ `timePending: true` を渡す。合成ルールの doc コメントにも一行足す in app/src/Service/PortBoardBuilder.php
- [X] T005 [US1] 1段目の出港時刻の `if` に `elseif entry.timePending` を足し、`<span class="time-pending small text-muted">時刻は{{ entry.companyName }}の発表後（前日ごろ）</span>` を出す。ファイル頭のコメントにも足す in app/templates/status/_port_entry.html.twig
- [X] T006 [US1] `make test-php` で T002・T003 が通ることを確かめる

**Checkpoint**: US1 だけで本機能は完成

## Phase 4: Polish & Cross-Cutting Concerns

- [X] T007 [P] 4-departure-port-status の合成ルール3の説明に、明日以降の行には「時刻は〈会社名〉の発表後（前日ごろ）」を出すことを追記する（specs/21-operator-time-note を参照）in specs/4-departure-port-status/data-model.md
- [X] T008 [P] 20 の T047 の「375px 幅はブラウザで未確認」を、2026-12-09 に本番をスマホで確認済みに直す in specs/20-amami-kaiun-route/tasks.md
- [X] T009 `make cs-php`・`make phpstan`・`make lint-php`・`make test-php` をすべて通す
- [X] T010 quickstart.md の「画面で確かめる（ローカル）」を実行し、375px で一言が折り返してはみ出さないことを見る（2026-12-09 実施。ローカルの名瀬の 12/11 下り（那覇行き）に一言が出ることを確認。375px はヘッドレス Chrome が最小幅より狭く描けず未確認。本番に出したあとスマホで見る）

## Dependencies & Execution Order

- T001 → T002・T003（テストは T001 のフィールドを使う）→ T004・T005 → T006
- T007・T008 はいつでもよい。T009・T010 は最後

### Parallel Opportunities

- T002 と T003（別ファイル）
- T007 と T008（別ファイル・コードに依存しない）

## Implementation Strategy

US1 が1つだけなので、T001〜T006 で MVP。Polish の T007〜T010 を済ませて PR にする。
