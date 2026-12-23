# Implementation Plan: 折り返し運航の告知を港の行に反映する

**Branch**: `fix/turnback-voyage` | **Spec**: [spec.md](spec.md)

## Technical Context

- 対象: `scraper/scraper/scrapers/marue_ferry/`（マルエーと、それを継ぐ奄美海運の共通の mixin）
- 新しい mixin `turnback.py`（TurnbackMixin）を作り、MarueFerry に組む
- DB・app（PHP）は変えない（skipped・delayed と status_detail は今の列のまま。抜港の行の時刻は 25-skipped-no-times で画面に出ない）

## 設計

1. `TurnbackVoyage(ship_name, route_id, departure_date, turn_port_id, sentence)`（common.py）
2. `TurnbackMixin._turnbacks()`：船ごとに抜粋・詳細ページの見出し・本文を行に分け、`TURNBACK` の正規表現で読む（1回の実行で1度）
   - 始発港の文字列の最後の港が、どちらかの航路の始発港 → その航路。違えば読まない
   - 折り返し港の文字列の最後の港が、その航路の途中の港（始発・終点を除く）でなければ読まない
   - 仮定の語（port_notice の `_HYPOTHETICAL`）がある行は読まない
   - 同じ便（船・航路・出港日）に違う折り返し港 → その便は読まない（`turnback_conflict`）
3. `_turnback_status(ship_name, route_id, port_id, d)` → (skipped|delayed, 文) か None
   - 便は (航路, 港の day_offset) から始発港の出港日を出して合わせる（同じ航路を1日に2回走らない。SAME_VOYAGE と同じ前提）
   - 反対方向の便は、その航路の始発港が折り返す便の終点のときだけ
4. `parse_departures()`：船名つきの行は、状態を出したあと欠航・運休・便なしでなければ上書き。0件・日時なしの行は、抜港なら時刻なしの抜港の行
5. `_route_status()`：今日の始発港の折り返しがあれば delayed（欠航・運休は除く）
6. `_voyage_search_keys()`：折り返す便・反対方向の便の 2日先以降のキーを足す

## Constitution Check

- 誤判定より取りこぼし（読めない書き方は今まで通り）
- 会社ごとの上書きは要らない（同じ A"LINE のサイトの共通の書き方として MarueFerry に入れる。2.2.0）
