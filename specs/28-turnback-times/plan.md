# Implementation Plan: 折り返し運航の行に告知の出港時刻を出す

**Branch**: `fix/turnback-times` | **Spec**: [spec.md](spec.md)

- common.py: `TURNBACK_TIME` の正規表現、`TurnbackVoyage.times`（(port_id, 着, 発) の並び）
- turnback.py: `_read_turnbacks()` で船の文（抜粋・見出し・本文）から時刻を読み、船に折り返しが1つのときだけ付ける。`_turnback_times()` で条件付・遅延の行の (出港, 着) を決める
- statuses.py: `parse_departures()` の書き込む時刻を決めるところ（`_detail_times()` のあと）で `_turnback_times()` を通す
- DB・app は変えない（着が NULL の行は画面に着を出さない）
