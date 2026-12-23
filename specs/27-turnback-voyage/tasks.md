# Tasks: 折り返し運航の告知を港の行に反映する

- [X] T001 common.py に TurnbackVoyage と TURNBACK の正規表現を足す
- [X] T002 marue_ferry/turnback.py（TurnbackMixin）：告知を読む・便ごとの状態を出す
- [X] T003 MarueFerry に TurnbackMixin を組む
- [X] T004 statuses.py：parse_departures() と _route_status() で折り返しを当てる
- [X] T005 fetch.py：_voyage_search_keys() に折り返しの便のキーを足す
- [X] T006 tests/test_amami_kaiun.py：2026-12-23 のフェリーあまみの告知で、名瀬 12/25 下り・平土野 12/25 上りが抜港、鹿児島 12/24・喜界 12/25 上りが条件付・遅延。0件の行・欠航の便・仮定の文・航路単位・検索キー
- [X] T007 make test-scraper・make lint-scraper（2026-12-23 ローカルの venv で pytest 388 件・ruff を実行。Docker では未実行）
