# Implementation Plan: 他社運航の「運航予定」に時刻が無い理由を出す

**Branch**: `21-operator-time-note` | **Date**: 2026-12-09 | **Spec**: [spec.md](spec.md)
**Input**: Feature specification from `/specs/21-operator-time-note/spec.md`

## Summary

港ボードの合成ルール3（他社運航の目印から作る行。`PortBoardBuilder::entries()`）で、明日以降の「運航予定」の行に「時刻がまだ発表前」の目印を付け、便の1件分の部品（`status/_port_entry.html.twig`）で「時刻は〈会社名〉の発表後（前日ごろ）」を出す。スクレイパー・DB は変えない（research R1〜R4）。

## Technical Context

**Language/Version**: PHP 8.3（Symfony 7.4 LTS + Twig）
**Primary Dependencies**: 既存のみ（追加なし）
**Storage**: MySQL 8.0（変更なし。マイグレーションなし）
**Testing**: PHPUnit（`PortBoardBuilderTest`・`StatusControllerTest`）
**Target Platform**: Web（さくら VPS・Docker）
**Project Type**: Web アプリ（スクレイパー側は変更なし）
**Performance Goals**: 変化なし（クエリは増やさない）
**Constraints**: スマホ幅 375px で横にはみ出さない（FR-004）
**Scale/Scope**: View 1 クラス・Service 1 メソッド・テンプレート 1 つ

## Constitution Check

*GATE: Must pass before Phase 0 research. Re-check after Phase 1 design.*

| 原則 | 判定 | メモ |
|------|------|------|
| I. スクレイパー優先設計 | ✅ | スクレイパーは触らない |
| II. Webサイト優先（MVP） | ✅ | Controller + Twig のまま。API なし |
| III. データ品質保証 | ✅ | DB・取り込みは変えない |
| IV. Docker完結 | ✅ | 変化なし |
| V. フェーズごとのコミット | ✅ | specify・plan・tasks・実装の各フェーズでコミット |
| 技術スタック・規約 | ✅ | PHP-CS-Fixer・PHPStan level 7・PHPUnit |

Phase 1 のあとも違反なし。

## Project Structure

### Documentation (this feature)

```text
specs/21-operator-time-note/
├── spec.md
├── plan.md              # このファイル
├── research.md          # R1〜R4
├── data-model.md        # PortBoardEntry の追加フィールド
├── quickstart.md        # 確かめ方
├── contracts/
│   └── board-display.md # 行の出し方の約束
├── checklists/requirements.md
└── tasks.md             # /speckit.tasks で作る
```

### Source Code (repository root)

```text
app/
├── src/
│   ├── Service/PortBoardBuilder.php        # ルール3で timePending を立てる
│   └── View/PortBoardEntry.php             # timePending を足す
├── templates/
│   ├── status/_port_entry.html.twig        # 一言を出す
│   └── _site_styles.html.twig              # 必要なら一言の見た目
└── tests/
    ├── Service/PortBoardBuilderTest.php    # ルール3の目印
    └── Controller/StatusControllerTest.php # 港のページに一言が出る・出ない
```

**Structure Decision**: 既存の Web アプリ（`app/`）だけを変える。

## Complexity Tracking

違反なし。
