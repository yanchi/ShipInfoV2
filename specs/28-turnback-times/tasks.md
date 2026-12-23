# Tasks: 折り返し運航の行に告知の出港時刻を出す

- [X] T001 common.py に TURNBACK_TIME と TurnbackVoyage.times を足す
- [X] T002 turnback.py：時刻を読む・行の (出港, 着) を決める
- [X] T003 statuses.py：parse_departures() で書き込む時刻に当てる
- [X] T004 tests/test_amami_kaiun.py：喜界 12/25 上りが 3:30 発・着なし、鹿児島 12/24 下りが 16:00 発・着なし、日付が違う時刻は使わない、時刻の読み方
- [X] T005 pytest・ruff（2026-12-23 ローカルの venv。Docker では未実行）
