# Implementation Plan: 港のページを地名の検索で上に出す（港の案内文・港どうしのリンク・構造化データ）

**Branch**: `22-port-search-ranking` | **Date**: 2026-12-11 | **Spec**: [spec.md](spec.md)
**Input**: Feature specification from `/specs/22-port-search-ranking/spec.md`

## Summary

港のページ（`/ports/{slug}`）の見出しの下に、航路・寄港地・港のデータから作る案内文（行き先の島・寄る会社・乗り場・別名）と、同じ航路の前後の港へのリンクを出す。
港の一覧・港のページ・会社ページに画面のパンくずを出し、同じ配列から BreadcrumbList の JSON-LD を、トップには WebSite の JSON-LD を出す。
マルエーフェリー・マリックスラインの鹿児島の寄港地に乗り場「鹿児島新港」をマイグレーションで入れる（便の行にも出る）。

## Technical Context

**Language/Version**: PHP 8.3（Symfony 7.4 LTS + Twig）。スクレイパー（Python）は変えない
**Primary Dependencies**: Doctrine ORM・Doctrine Migrations（既存）。新しい依存は無し
**Storage**: MySQL 8.0。テーブル・列は足さない。`route_stops.boarding_place` に値を入れるだけ（data-model.md）
**Testing**: PHPUnit（`make test-php`）。Repository・Service の単体テストと WebTestCase
**Target Platform**: さくら VPS（`compose.prod.yml`）
**Project Type**: Web（Controller + Twig）
**Performance Goals**: 港のページは今と同じクエリ数（航路・寄港地のクエリは `findBoardStops()` と共有して 1 本。research R1）
**Constraints**: 案内文は手で書かずデータから作る（FR-005）。375px で 6 行以内（FR-007）。構造化データは画面と同じ配列から出す（FR-015・FR-018）。「運行」を増やさない
**Scale/Scope**: 港 10・会社 3・航路 6。Service 1・View 4・テンプレート 3 新規、マイグレーション 1。変更するファイルは 15 前後

## Constitution Check

| 原則 | 判定 | 理由 |
|---|---|---|
| I. スクレイパー優先設計 | ✅ | スクレイパーは変えない。`boarding_place` はスクレイパーが読み書きしない列（20 の research） |
| II. Webサイト優先（MVP） | ✅ | Controller + Twig のまま。JSON-LD は HTML の中に出すだけで API ではない |
| III. データ品質保証 | ✅ | 運航状況のテーブルには触らない |
| IV. Docker完結 | ✅ | マイグレーションは `make migrate` で入る |
| V. フェーズごとのコミット | ✅ | tasks.md でユーザーストーリーごとに区切り、区切りごとにコミットする |
| 技術スタック・コーディング規約 | ✅ | PSR-12（`make cs-php`）・PHPStan level 7 |

Phase 1 の設計のあとも違反は無い。

## Project Structure

### Documentation (this feature)

```text
specs/22-port-search-ranking/
├── plan.md
├── research.md
├── data-model.md
├── quickstart.md
├── contracts/
│   ├── port-page.md          # 案内文・前後の港・画面のパンくず
│   └── structured-data.md    # JSON-LD
└── tasks.md                  # /speckit.tasks で作る
```

### Source Code (repository root)

```text
app/
├── migrations/
│   └── Version20261211000000.php          # マルエー・マリックスの鹿児島に乗り場「鹿児島新港」（新規）
├── src/
│   ├── Controller/StatusController.php    # 港のページに portGuide、港の一覧・港のページ・会社ページに breadcrumbs
│   ├── DataFixtures/AppFixtures.php       # マルエー・マリックスの鹿児島に乗り場
│   ├── Repository/RouteStopRepository.php # findActiveRoutes()（新規）、findBoardStops() はそれを使う
│   ├── Service/PortGuideBuilder.php       # 新規
│   └── View/
│       ├── ActiveRoute.php                # 新規
│       ├── PortGuide.php                  # 新規
│       ├── PortNeighbor.php               # 新規
│       └── Breadcrumb.php                 # 新規
├── templates/
│   ├── base.html.twig                     # パンくず（画面）と BreadcrumbList、ブロック structured_data
│   ├── _breadcrumbs.html.twig             # 新規
│   └── status/
│       ├── _port_guide.html.twig          # 新規（案内文・前後の港）
│       ├── ports.html.twig                # 港のページで _port_guide を出す
│       └── index.html.twig                # WebSite の JSON-LD
└── tests/
    ├── Repository/RouteStopRepositoryTest.php
    ├── Service/PortGuideBuilderTest.php   # 新規
    └── Controller/StatusControllerTest.php

specs/22-port-search-ranking/spec.md       # FR-016 をサイト名 2 つの形に直す（research R9）
CLAUDE.md                                  # 重要な設計決定に、港の案内文と構造化データの 1 行
```

**Structure Decision**: 今の `app/` の構成のまま。港ボード（`PortBoardBuilder` → `PortBoard`）と同じく、Service が View を作り Twig が文にする。

## 進め方（tasks.md の区切りの目安）

1. **基盤**: `findActiveRoutes()` と `ActiveRoute`、`findBoardStops()` の置き換え（今のテストが通ること）、乗り場のマイグレーションと AppFixtures（便の行の「乗り場：鹿児島新港」のテスト）
2. **US1（案内文）**: `PortGuideBuilder`・`PortGuide` の行き先・会社・乗り場・別名、`_port_guide.html.twig` の `p`、港のページの説明文（FR-006）
3. **US2（前後の港）**: `PortNeighbor` と `_port_guide.html.twig` の `ul.port-neighbors`
4. **US3（パンくずと構造化データ）**: `Breadcrumb`・`_breadcrumbs.html.twig`・base の JSON-LD、トップの WebSite、404 に出ないこと
5. **仕上げ**: spec の FR-016・CLAUDE.md、quickstart の手順（375px を含む）、`make test-php phpstan cs-php lint-php verify-prod`

US1 と US3 は基盤のあとなら別々に進められる。US2 は US1 のテンプレートに足す。

## Complexity Tracking

違反は無いので書かない。
