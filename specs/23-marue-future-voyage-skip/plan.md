# Implementation Plan: マルエーの先の便にも、便がはっきり書いてある抜港を出す

**Branch**: `feat/marue-future-voyage-skip` | **Date**: 2026-12-20 | **Spec**: [spec.md](spec.md)
**Input**: Feature specification from `/specs/23-marue-future-voyage-skip/spec.md`

## Summary

船の詳細ページから「告知の便」（h4 の便の行がちょうど1つ・本文にほかの便が無いときのその (出港日, 方向)）を読み、`_future_voyage_status` で、便の行がある先の便がその便に一致し、行の状態が欠航・運休でなければ、本文の港別情報のうち skip だけをその港に当てる（research R1〜R4）。DB・Web アプリは変えない。

## Technical Context

**Language/Version**: Python 3.12（スクレイパー）
**Primary Dependencies**: 既存のみ（BeautifulSoup・SQLAlchemy。追加なし）
**Storage**: MySQL 8.0（変更なし。マイグレーションなし）
**Testing**: pytest（`tests/test_marue_ferry.py`・`tests/test_port_notice.py`）
**Target Platform**: さくら VPS・Docker（scraper コンテナ）
**Project Type**: スクレイパー（Web アプリは変更なし）
**Performance Goals**: 変化なし（取得するページは増やさない。詳細ページは今も取っている）
**Constraints**: 誤判定より取りこぼし（port_notice の方針）。便が1つと言い切れないときは当てない
**Scale/Scope**: `utils/port_notice.py` に関数1つ、`marue_ferry/voyages.py` にメソッド1つと `_future_voyage_status` の数行

## Constitution Check

*GATE: Must pass before Phase 0 research. Re-check after Phase 1 design.*

| 原則 | 判定 | メモ |
|------|------|------|
| I. スクレイパー優先設計 | ✅ | マルエーのスクレイパーの中だけで直す。奄美海運は継承でそのまま効く（2.2.0） |
| II. Webサイト優先（MVP） | ✅ | Web は触らない（skipped は今も表示・通知できる） |
| III. データ品質保証 | ✅ | 便が特定できるときだけ当てる。当てられないときは今までどおり（安全側） |
| IV. Docker完結 | ✅ | 変化なし |
| V. フェーズごとのコミット | ✅ | specify・plan・tasks・実装の各フェーズでコミット |
| 技術スタック・規約 | ✅ | ruff・pytest |

Phase 1 のあとも違反なし。

## Project Structure

### Documentation (this feature)

```text
specs/23-marue-future-voyage-skip/
├── spec.md
├── plan.md              # このファイル
├── research.md          # R1〜R4
├── quickstart.md        # 確かめ方
├── checklists/requirements.md
└── tasks.md
```

データの形・外部とのやり取りは変わらないので data-model.md・contracts/ は作らない。

### Source Code (repository root)

```text
scraper/
├── scraper/utils/port_notice.py              # detail_heading()：詳細ページの h4 の文字列
├── scraper/scrapers/marue_ferry/voyages.py   # _announced_voyage()・_future_voyage_status() の抜港
└── tests/
    ├── fixtures/marue/ship_detail_akebono_20261220b.html  # 2026-12-20 16:41 ごろの詳細ページ（12/21 上り便）
    └── test_marue_ferry.py                   # SC-001〜SC-003
specs/11-marue-voyage-lines/spec.md           # FR-004・Edge Cases の書き換え（FR-005）
```

**Structure Decision**: 既存のスクレイパーのモジュールに足すだけ。
