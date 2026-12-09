# Contract: AmamiKaiun が書く行

`AmamiKaiun`（`scraper/scraper/scrapers/amami_kaiun.py`）が `operation_statuses`・`departure_statuses` に書く行。形はマルエーと同じ（`BaseScraper` の upsert）。

## 入力

| 取るもの | URL | 使い方 |
|---|---|---|
| 運航状況ページ | `https://www.aline-ferry.com/amami/` | 船ブロック（船名・タグ・抜粋・詳細の URL）。raw_html_hash の元 |
| 便検索 | `POST https://www.aline-ferry.com/search/result.php` | `startPort`＝港コード（data-model）、`endPort`＝終点（下り 79・上り 50）、`startDate`＝`YYYY年MM月DD日` |
| 船の詳細ページ | 船ブロックの `a[href]` | 港別情報（抜粋とつなぐ。定型の注意書きが無ければ本文は使わない） |

便検索の行のうち、会社名に「奄美海運」を含む行だけが自社の便。ほかは他社（マルエー・マリックス）。

## operation_statuses（航路 × 今日）

| route | status | status_detail | source_url |
|---|---|---|---|
| 鹿児島〜平土野（下り） | 今日の鹿児島発の便の状態。便が無ければ no_service | 抜粋（operating なら NULL） | `/amami/`（no_service は search/result.php） |
| 平土野〜鹿児島（上り） | 今日の平土野発の便の状態 | 同上 | 同上 |

## departure_statuses（航路 × 港 × 出港日 × 船）

キー・`freeze_after_departure`・`replace_scope` はマルエーと同じ。

### 例：2026-11-24 の公式ページ（samples/amami-2026-11-24.html）

フェリーあまみ（抜粋「11/23(月)鹿児島発　下り便　　11/24(火)平土野発　上り便　　　欠航」）

| route | port | departure_date | status | status_detail |
|---|---|---|---|---|
| 平土野〜鹿児島（上り） | 平土野・古仁屋・名瀬・喜界 | 2026-11-24 | cancelled | 抜粋 |

（11/23 鹿児島発下り便は出港済みで確定している行。前回までに付けた状態のまま）

フェリーきかい（タグ「スケジュール変更」「条件付運航」、抜粋「11/24(火)鹿児島発/下り便　11/25(水)平土野発/上り便　平土野港(徳之島)条件付き運航」）

| route | port | departure_date | status | status_detail |
|---|---|---|---|---|
| 鹿児島〜平土野（下り） | 鹿児島 | 2026-11-24 | operating | NULL |
| 鹿児島〜平土野（下り） | 喜界・名瀬・古仁屋 | 2026-11-25 | operating | NULL |
| 平土野〜鹿児島（上り） | 平土野 | 2026-11-25 | delayed | 抜粋 |
| 平土野〜鹿児島（上り） | 古仁屋・名瀬・喜界 | 2026-11-25 | operating | NULL |

### その日に奄美海運の便が無い港・日

| ship_name | status | operated_by_company_id |
|---|---|---|
| "" | no_service | NULL（マルエーの便が検索に出ても付けない） |

## 警告（scraper_logs・構造化ログ）

マルエーと同じ名前を使う。奄美海運で特に出うるもの：

| イベント | いつ |
|---|---|
| `unknown_voyage_status` | 抜粋の状態の文が読めない |
| `voyage_not_in_excerpt` | 抜粋に便の行があるのに今の便に合わない |
| `port_code_missing` | 寄港地に港コードが無い（知名を足して港コードを入れ忘れたときなど） |
| `ship_not_found` | 便検索の船が船ブロックに無い |

## マルエー側の変更（FR-008・FR-009）

- `operated_by_company_id` は、他社の行のうち「マリックス」を含む行があるときだけ付ける（今は他社の行の1つ目を見ている。奄美海運の行が先に来ると付かない）
- それ以外の行の値は変えない（既存の `tests/test_marue_ferry.py` がそのまま通る）
