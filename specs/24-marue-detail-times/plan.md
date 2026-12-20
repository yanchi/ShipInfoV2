# Implementation Plan: マルエーの詳細ページの変更後の時刻を出す

**Branch**: `feat/marue-detail-times` | **Date**: 2026-12-20 | **Spec**: [spec.md](spec.md)

## Summary

23 で作った「告知の便」（`_announced_voyage`）に、本文の港ごとの時刻（port_id → 入港・出港の datetime）を足す。`parse_departures` で、行の便（始発港の出港日・方向）が告知の便と同じで、状態が欠航・運休・便なし・抜港でなければ、書き込む `scheduled_departure_at`・`scheduled_arrival_at` だけを本文の時刻にする（同じ日のときだけ）。今の便の判定・照合・出港済みの判定は便検索の時刻のまま（research R1〜R3）。

## Technical Context

**Language/Version**: Python 3.12（スクレイパー）
**Primary Dependencies**: 既存のみ
**Storage**: MySQL 8.0（変更なし。マイグレーションなし）
**Testing**: pytest（`tests/test_marue_ferry.py`）
**Project Type**: スクレイパー（Web アプリは変更なし。今も scheduled_* を出している）
**Constraints**: 便は着日時で見分けているので、日付をまたぐ時刻は書かない
**Scale/Scope**: `marue_ferry/common.py` に正規表現1つ・`voyages.py` に読み取り・`statuses.py` に上書き

## Constitution Check

| 原則 | 判定 | メモ |
|------|------|------|
| I. スクレイパー優先設計 | ✅ | マルエーのスクレイパーの中だけ（奄美海運は継承で同じ） |
| II. Webサイト優先（MVP） | ✅ | Web は触らない |
| III. データ品質保証 | ✅ | 告知の便が決まるとき・同じ日のときだけ。ほかは便検索の時刻（安全側） |
| IV. Docker完結 | ✅ | 変化なし |
| V. フェーズごとのコミット | ✅ | 各フェーズでコミット |

Phase 1 のあとも違反なし。

## Project Structure

```text
specs/24-marue-detail-times/{spec,plan,research,quickstart,tasks}.md
scraper/scraper/scrapers/marue_ferry/common.py     # DETAIL_STOP
scraper/scraper/scrapers/marue_ferry/voyages.py    # _announced_voyage に時刻を足す・_detail_times()
scraper/scraper/scrapers/marue_ferry/statuses.py   # 書き込む時刻の上書き
scraper/tests/test_marue_ferry.py
```
