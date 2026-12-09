# Implementation Plan: 奄美海運（鹿児島〜喜界〜知名航路）の運航状況も出す

**Branch**: `20-amami-kaiun-route` | **Date**: 2026-11-24 | **Spec**: [spec.md](spec.md)
**Input**: Feature specification from `/specs/20-amami-kaiun-route/spec.md`

## Summary

奄美海運を別の会社として足し、鹿児島〜平土野の下り・上りの2航路と、喜界・古仁屋・平土野の3港を持たせる。
公式サイトはマルエーと同じ A"LINE のサイトで、HTML・便検索も同じなので、スクレイパーは `MarueFerry` を継いだ `AmamiKaiun` にする。会社ごとに違う5つの値（状況ページの URL・自社の便の見分け方・他社運航の目印・臨時便の有無・始発港）をクラス定数にする（research R2・R3）。
奄美海運の抜粋の書き方（1行に2便・状態は最後に1つ・港の名前つきの条件付）を読み、港の名前つきの条件付はその港の行だけ delayed にする（R5・R6）。
Web は、港ボードの区切りを「方向」から「方向＋終点の港」に変える（下り（那覇行き）・下り（平土野行き）・上り（鹿児島行き））。乗り場（鹿児島本港北埠頭）とグループ会社（マルエーフェリー）を出す（R7〜R9）。

## Technical Context

**Language/Version**: Python 3.12（スクレイパー）・PHP 8.3 + Symfony 7.4 LTS + Twig（Web）
**Primary Dependencies**: BeautifulSoup4・SQLAlchemy・requests（既存）／Doctrine ORM・Migrations（既存）。新しい依存は無し
**Storage**: MySQL 8.0。`ferry_companies.parent_company_id`・`route_stops.boarding_place` を足し、会社1・航路2・港3・寄港地10・港コード5の行を入れる（data-model.md）
**Testing**: pytest（`make test-scraper`。2026-11-24 の公式ページを fixtures にして読む）・PHPUnit（`make test-php`。区切り・乗り場・会社ページ・通知の文言）
**Target Platform**: さくら VPS（`compose.prod.yml`）
**Project Type**: スクレイパー＋Web（Controller + Twig）
**Performance Goals**: 30分おきの実行で、便検索が1回あたり最大 十数回〜数十回増える（R11）。Web は区切りのまとめ方が変わるだけで、クエリの数は同じ
**Constraints**: マルエー・マリックスの行の値と表示を変えない（FR-009。例外は他社運航の目印の付け方の修正と、通知・見出しの組み立て方。文字は同じ）。公式サイトへの負荷の設定はマルエーと共通。途中の港の着時刻は出さない（範囲外。行の着時刻は終点だけ）
**Scale/Scope**: スクレイパー：新しいファイル1（`amami_kaiun.py`）＋ marue_ferry の6ファイルを少しずつ＋テスト1。Web：マイグレーション1・Entity 2・Repository 1・Service 2・View 3・テンプレート5前後・テスト数ファイル

## Constitution Check

| 原則 | 判定 | 理由 |
|---|---|---|
| I. スクレイパー優先設計 | ✅（2.2.0） | 会社ごとにクラスを分け（`AmamiKaiun`）、`SCRAPER_REGISTRY` に登録する。`BaseScraper` を直接でなく `MarueFerry` を継ぐのは、Constitution 2.2.0（2026-11-24 改定）のディレクトリ規約「同じ公式サイトのグループ会社は親会社のスクレイパーを継いでよい」に当たる。疎結合は保つ：奄美海運が失敗してもマルエーは動き、逆も同じ |
| II. Webサイト優先（MVP） | ✅ | Controller + Twig のまま。API は作らない |
| III. データ品質保証 | ✅ | raw_html_hash は会社ごと（`/amami/` の HTML＋始発港の検索結果）。キーごとに1行の upsert は今のまま。履歴は持たない |
| IV. Docker完結 | ✅ | `make migrate`・`make scraper-run` で入る |
| V. フェーズごとのコミット | ✅ | tasks.md でユーザーストーリーごとに区切り、区切りごとにコミットする |
| 技術スタック・コーディング規約 | ✅ | ruff（`make lint-scraper`）・PSR-12（`make cs-php`）・PHPStan level 7 |

Phase 1 の設計のあとも違反は無い（Constitution は plan の段階で 2.2.0 に改定済み）。

## Project Structure

### Documentation (this feature)

```text
specs/20-amami-kaiun-route/
├── plan.md
├── research.md
├── data-model.md
├── quickstart.md
├── contracts/
│   ├── scraper-records.md
│   └── board-display.md
├── samples/                 # 2026-11-24 の公式ページ（/amami/・船の詳細2つ）
└── tasks.md                 # /speckit.tasks で作る
```

### Source Code (repository root)

```text
.specify/memory/constitution.md              # 2.2.0 に改定済み（plan の段階。ディレクトリ規約に「同じ公式サイトのグループ会社は親会社のスクレイパーを継いでよい」）

scraper/
├── scraper/scrapers/
│   ├── __init__.py                          # SCRAPER_REGISTRY に AmamiKaiun
│   ├── amami_kaiun.py                       # AmamiKaiun(MarueFerry)：定数の上書き・_parse_voyages（新規）
│   └── marue_ferry/
│       ├── common.py                        # VoyageStatus.conditional_ports・ShipInfo.line_ports
│       ├── state.py                         # STATUS_URL・OWN_COMPANY_WORD・OPERATED_BY_SCRAPER・EXTRA_VOYAGES、_operated_by_company_id()
│       ├── fetch.py                         # STATUS_URL、_search() の自社判定、EXTRA_VOYAGES
│       ├── statuses.py                      # source_url、他社運航の目印（マリックスの行を探す）、先の便に port_id を渡す
│       └── voyages.py                       # line_ports（_match_voyage・_current_voyage_status・_future_voyage_status）
└── tests/
    ├── fixtures/amami/                      # samples と同じ 3 ファイル
    ├── test_amami_kaiun.py                  # 抜粋の読み取り・港の行・no_service・自社判定（新規）
    └── test_marue_ferry.py                  # 他社運航の目印（奄美海運の行が先でもマリックスに付く）

app/
├── migrations/Version20261125000000.php     # 列2つ・奄美海運・航路・港・寄港地・港コード（新規）
├── src/
│   ├── Entity/FerryCompany.php              # parentCompany
│   ├── Entity/RouteStop.php                 # boardingPlace
│   ├── Enum/RouteDirectionEnum.php          # label() は「下り」「上り」だけ
│   ├── Repository/RouteStopRepository.php   # findBoardStops()：(方向, 終点) の区切り・出発港のトポロジカル順・routeIds
│   ├── Service/PortBoardBuilder.php         # (日付, 区切り, 港) でまとめる・boardingPlace
│   ├── Service/PortFilterResolver.php       # 出発港の一覧（区切りをまたいで重ならない・並び）
│   ├── View/PortBoardDirection.php          # sectionKey・label()
│   ├── View/PortBoardEntry.php              # boardingPlace
│   ├── View/PortAlert.php・IrregularService.php  # 方向の見出し（終点つき）
│   └── DataFixtures/AppFixtures.php         # 奄美海運・3港・航路（開発用）
├── templates/
│   ├── status/_port_entry.html.twig         # 乗り場
│   ├── status/ports.html.twig・index.html.twig・company.html.twig  # 見出し・行の id
│   └── status/company.html.twig             # グループ会社の1行
└── tests/                                    # findBoardStops・PortBoardBuilder・会社ページ・通知の文言

CLAUDE.md                                     # スクレイパー追加手順に「同じサイトのグループ会社」の書き方
```

**Structure Decision**: 今の `scraper/`・`app/` の構成のまま。奄美海運は `scrapers/amami_kaiun.py` の1ファイル（中身は定数と抜粋の読み取りだけで小さい）。

## 進め方（tasks.md の区切りの目安）

1. **基盤**：マイグレーション（Constitution は 2.2.0 に改定済み）（列・会社・航路・港・寄港地・港コード）・Entity。マルエーのクラス定数化（振る舞いは変えない。既存テストが通ることを確かめる）
2. **US1（喜界・古仁屋・平土野の便）**：`AmamiKaiun`（定数・自社判定・抜粋の読み取り・港の名前つきの条件付）とテスト。Web の区切り（findBoardStops・PortBoardBuilder・見出し・行の id）
3. **US2（名瀬・鹿児島で並べる）**：他社運航の目印の修正（マルエー）・乗り場の表示・テスト
4. **US3（トップ・会社ページ・通知）**：グループ会社の1行・通知の方向の見出し・sitemap の確認・テスト
5. **仕上げ**：CLAUDE.md・quickstart の手順で確かめる・`make test-scraper lint-scraper check-schema test-php phpstan cs-php lint-php verify-prod`

US1 のスクレイパーと Web は別々に進められる（Web は fixtures の行で確かめられる）。US2・US3 は US1 のあと。

## Complexity Tracking

| Violation | Why Needed | Simpler Alternative Rejected Because |
|-----------|------------|-------------------------------------|
| `AmamiKaiun` が別の会社のスクレイパー `MarueFerry` を継ぐ（ディレクトリ規約「会社をまたいで使うものは BaseScraper か utils」の想定外） | 同じ A"LINE のサイト・同じ HTML・同じ便検索。マルエーで作り込んだ便の特定・今の便／先の便・出港済みの扱いを全部そのまま使える | 共通部分を BaseScraper・utils に移す：A"LINE のサイトにしか使えない約1,900行を全社向けの場所に置くことになる。差分も大きい。`marue_ferry/` の中に置く：パッケージの中は1社だけ、に反する。→ Constitution を改定（MINOR 2.2.0、2026-11-24。plan の段階で済ませた）し、「同じ公式サイト・同じ仕組みで運航情報を出すグループ会社は、親会社のスクレイパーを継いでクラス定数・その会社だけの読み取りを上書きしてよい」と明文化した。今は違反ではなく、改定の理由の記録として残す |
