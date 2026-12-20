# Tasks: 抜港の行に時刻を出さない

## Phase 1: User Story 1 - 抜港の行に時刻が出ない (P1)

- [X] T001 [US1] `app/src/Enum/OperationStatusEnum.php` に `showsTimes()`（抜港だけ false）、`app/src/View/PortBoardEntry.php` に `showsTimes()`（発表済みの抜港だけ false）を足す
- [X] T002 [US1] `app/templates/status/_port_entry.html.twig` で、出港時刻・着時刻を `entry.showsTimes` のときだけ出す
- [X] T003 [US1] `app/templates/email/irregular_statuses.txt.twig` で、出港時刻を `port.status.showsTimes` のときだけ出す
- [X] T004 [US1] テスト：`app/tests/Enum/OperationStatusEnumTest.php`・`app/tests/View/PortBoardEntryTest.php`・`app/tests/Controller/StatusControllerTest.php`（抜港の行に「05:50発」「着」が無い）・`app/tests/Service/IrregularStatusMailerTest.php`（時刻つきの抜港の港に時刻が出ない）

## Phase 2: Polish

- [X] T005 `make test-php`・`make cs-php`・`make phpstan`・`make lint-php` を通す
