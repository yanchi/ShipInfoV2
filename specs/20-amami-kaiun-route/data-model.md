# Data Model: 奄美海運（鹿児島〜喜界〜知名航路）の運航状況も出す

マイグレーションは1本（`app/migrations/Version20261125000000.php`）。ID は決め打ちせず、名前で引く（テスト用の空の DB でも通るように。今までのマイグレーションと同じ）。

## スキーマの変更

### ferry_companies

| 列 | 型 | 変更 | 説明 |
|---|---|---|---|
| parent_company_id | INT UNSIGNED NULL | 追加 | 親会社（`ferry_companies.id` への FK、ON DELETE SET NULL）。グループ会社の表示に使う（research R9） |

### route_stops

| 列 | 型 | 変更 | 説明 |
|---|---|---|---|
| boarding_place | VARCHAR(64) NULL | 追加 | 港の中の乗り場（「鹿児島本港北埠頭」）。NULL なら出さない（research R8） |

スクレイパーの SQLAlchemy モデル（`FerryCompany`・`RouteStop`）には足さない（読まない列。`make check-schema` は「モデルの列が DB にあるか」なので通る）。

## データの追加

### ferry_companies

| name | website_url | scraper_class | ship_names | aliases | parent_company_id |
|---|---|---|---|---|---|
| 奄美海運 | https://www.aline-ferry.com/amami/ | AmamiKaiun | ["フェリーあまみ", "フェリーきかい"] | ["Aライン（エーライン）"] | マルエーフェリーの id（scraper_class = 'MarueFerry' の行）。マルエーフェリーの無い DB（テスト用の空の DB）には会社・航路・寄港地・港コードを入れない（港だけ入る） |

### ports（research R10）

| name | aliases | slug | display_name |
|---|---|---|---|
| 喜界 | ["喜界島", "喜界港", "湾港", "喜界"] | kikai | 喜界島（湾港） |
| 古仁屋 | ["古仁屋港", "古仁屋漁港", "古仁屋"] | koniya | 奄美大島（古仁屋港） |
| 平土野 | ["平土野港", "平土野"] | hetono | 徳之島（平土野港） |

鹿児島の aliases に「鹿児島本港」「北埠頭」を足す（JSON_ARRAY_APPEND。もうあれば足さない）。

### routes（奄美海運の会社行があるときだけ。INSERT … SELECT）

| name | origin_port | destination_port | direction |
|---|---|---|---|
| 鹿児島〜平土野（下り） | 鹿児島 | 平土野 | down |
| 平土野〜鹿児島（上り） | 平土野 | 鹿児島 | up |

`origin_port` は `AmamiKaiun.ROUTE_ORIGINS`（"鹿児島", "平土野"）と同じ文字にする（`TwoWayScraper._routes` が比べる）。

### route_stops

下り（鹿児島 17:30 発 → 翌日 各港）

| stop_order | 港 | day_offset | boarding_place |
|---|---|---|---|
| 1 | 鹿児島 | 0 | 鹿児島本港北埠頭 |
| 2 | 喜界 | 1 | |
| 3 | 名瀬 | 1 | |
| 4 | 古仁屋 | 1 | |
| 5 | 平土野 | 1 | |

上り（平土野 12:50 発 → 当日 各港 → 翌朝 鹿児島）

| stop_order | 港 | day_offset | boarding_place |
|---|---|---|---|
| 1 | 平土野 | 0 | |
| 2 | 古仁屋 | 0 | |
| 3 | 名瀬 | 0 | |
| 4 | 喜界 | 0 | |
| 5 | 鹿児島 | 1 | （終点なので出さない） |

### port_company_codes（奄美海運）

| 港 | external_code |
|---|---|
| 鹿児島 | 50 |
| 喜界 | 75 |
| 名瀬 | 70 |
| 古仁屋 | 77 |
| 平土野 | 79 |

### down()

足した行を消し（port_company_codes → route_stops → routes → 奄美海運の ferry_companies → 3港）、鹿児島の別名を戻し、2列を落とす。奄美海運の departure_statuses・operation_statuses・scraper_logs がある DB では先にそれを消す（FK のため）。

## スクレイパーの中の型（Python）

### VoyageStatus（`marue_ferry/common.py`）

| フィールド | 変更 | 説明 |
|---|---|---|
| conditional_ports | 追加 `frozenset[int] = frozenset()` | 行の状態が条件付で、状態の文に港の名前があるときのその港（research R6）。奄美海運の書き方でだけ入る |

### ShipInfo（`marue_ferry/common.py`）

| フィールド | 変更 | 説明 |
|---|---|---|
| line_ports | 追加 `frozenset[int] = frozenset()` | `_match_voyage()` が合わせた行の `conditional_ports`。空でなければ、その港だけ delayed・ほかは operating |

### MarueFerry のクラス定数（research R3）

`STATUS_URL`・`OWN_COMPANY_WORD`・`OPERATED_BY_SCRAPER`・`EXTRA_VOYAGES`。`AmamiKaiun` で上書きする。

## 状態の決め方（奄美海運の港の行）

マルエーと同じ（4-departure-port-status・9-marue-port-skip・11-marue-voyage-lines）。違うのは次だけ。

| 条件 | その便の港の行 |
|---|---|
| 抜粋の行に合い、行が欠航・運休 | 全港その状態（詳細は抜粋） |
| 抜粋の行に合い、行が条件付で `conditional_ports` あり | その港だけ delayed（詳細は抜粋）、ほかの港は operating（詳細なし）。行が1つだけでも同じ（タグを使わない） |
| 抜粋の行に合い、行が条件付で港の名前なし | 今の便：港別情報＋行の状態（マルエーと同じ）。先の便：全港 delayed |
| 臨時便 | 詳細ページの《臨時便運航》の時刻の行から作る（2026-12-30 から。`EXTRA_VOYAGES = True`）。始発港に戻る3港（鹿児島→喜界→鹿児島）は、マルエーの表形式の折り返し臨時便と同じく往路（下り）と復路（上り）の2便。抜粋の【臨時便】の区切りは定期便の行にしない |
| 抜粋の見出し【欠航】など | 見出しが状態の語なら、後ろに状態の無い便の参照はその状態（2026-12-30） |
| その日に奄美海運の便が無い | no_service。`operated_by_company_id` は付けない |

## Web の表示の型（PHP）

### findBoardStops() の戻り値（research R7）

```php
list<array{
    direction: RouteDirectionEnum,
    arrivalPort: Port,
    departurePorts: list<Port>,   // 同じ区切りの航路の出発港を寄港順でつないだもの
    routeIds: list<int>,          // この区切りの航路
}>
```

区切り＝(direction, 終点の港)。順は 下り → 上り、同じ方向の中は route.id の小さい航路の区切りが先。

### PortBoardDirection

`sectionKey`（`{direction}-{終点の港 id}`）を足す。行の id・グループ化に使う。見出しは `{direction.label}（{arrivalPortName}行き）`。

### PortBoardEntry

`boardingPlace: ?string` を足す（その行の航路 × 港の `route_stops.boarding_place`）。

### FerryCompany（Entity）

`parentCompany: ?FerryCompany`（ManyToOne、`parent_company_id`）。

### RouteStop（Entity）

`boardingPlace: ?string`。
