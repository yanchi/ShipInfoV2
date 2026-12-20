# Tasks: 通知メールの「状況」を、航路単位の行が無い日は港の状態から作る

- [ ] T001 [US1] `app/src/View/IrregularService.php` に `statusTextFromPorts()`・`coversAllDeparturePorts()` を足し、行なし・便なしの分岐で使う
- [ ] T002 [US1] `app/tests/Service/IrregularServiceCollectorTest.php` を直し、FR-001・FR-002 のテストを足す
- [ ] T003 `specs/8-schedule-change-mail/contracts/notification-mail.md` の状況の文言の表を書き換える（FR-004）
- [ ] T004 `make test-php`・`make cs-php`・`make phpstan`・`make lint-php` を通す
