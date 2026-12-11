# Data Model: 港のページを地名の検索で上に出す

テーブル・列は足さない。値を 1 種類足すだけ（FR-004a）。

## データの変更

### route_stops.boarding_place（既存の列。NULL 可）

| 会社（scraper_class） | 航路 | 港 | 今 | 変更後 |
|---|---|---|---|---|
| MarueFerry | 下り | 鹿児島 | NULL | `鹿児島新港` |
| MarixLine | 下り | 鹿児島 | NULL | `鹿児島新港` |
| AmamiKaiun | 下り | 鹿児島 | `鹿児島本港北埠頭` | 変えない |

- マイグレーション `app/migrations/Version20261211000000.php`（新規）
  - up：`UPDATE route_stops rs JOIN routes r ON r.id = rs.route_id JOIN ferry_companies fc ON fc.id = r.ferry_company_id JOIN ports p ON p.id = rs.port_id SET rs.boarding_place = '鹿児島新港' WHERE fc.scraper_class IN ('MarueFerry', 'MarixLine') AND p.name = '鹿児島' AND r.direction = 'down' AND rs.boarding_place IS NULL`
  - down：同じ JOIN で `rs.boarding_place = '鹿児島新港'` の行を NULL に戻す
  - 航路が無い DB では 0 行で終わる（ID を決め打ちしない。20261001 と同じ考え方）
- `AppFixtures`：マルエー・マリックスの鹿児島（下り）の寄港地に同じ値を入れる
- 下り（鹿児島を出る側）だけに入れる。奄美海運の「鹿児島本港北埠頭」と同じ形で、上りの鹿児島は終点なので便の行が無い（analyze F2）
- スクレイパーは `boarding_place` を読み書きしないので、`scraper/scraper/db/models.py`・`make check-schema` は変わらない

## 読み取り用の形（PHP、DB には持たない）

### ActiveRoute（`RouteStopRepository::findActiveRoutes()` の 1 要素）

| 項目 | 型 | 内容 |
|---|---|---|
| routeId | int | 航路 id |
| direction | RouteDirectionEnum | 下り・上り |
| company | FerryCompany | 運航する会社 |
| ports | list<Port> | 寄港順の港（始発〜終点） |
| boardingPlaces | array<int, string> | 港 id => 乗り場（値がある寄港地だけ） |

- 対象：有効な航路・有効な会社・direction が null でない航路。並びは route.id → stop_order
- `findBoardStops()` はこれを (方向, 終点) でまとめる形に直す（戻り値は今と同じ）

### PortGuide（`App\View\PortGuide`、`PortGuideBuilder::build(Port, list<ActiveRoute>, list<Port> $departurePorts)` が作る）

| 項目 | 型 | 内容 |
|---|---|---|
| port | Port | 表示する港 |
| destinations | array<string, list<string>> | 方向の値（`down`・`up`）=> 行き先の島の名前（寄港順、重なりなし。research R3）。行き先が無い方向は入れない |
| companies | list<string> | 寄る会社の名前（会社 id の順） |
| boardingPlaces | list<array{place: string, companies: list<string>}> | 乗り場ごとの会社（乗り場の最初に出てきた順） |
| aliases | list<string> | 画面に出す別名（research R6 で絞ったもの） |
| neighbors | list<PortNeighbor> | 前後の港（research R7） |

### PortNeighbor（`App\View\PortNeighbor`）

| 項目 | 型 | 内容 |
|---|---|---|
| direction | RouteDirectionEnum | 下り・上り |
| previous | ?Port | ひとつ前の港（始発なら null） |
| next | ?Port | ひとつ先の港（終点なら null） |
| previousHasPage | bool | 前の港が出発港の一覧にある（港のページがある） |
| nextHasPage | bool | 次の港が出発港の一覧にある |

- (direction, previous の id, next の id) が同じものは 1 つにまとめる
- 前も次も無いもの（寄港地が 1 つだけの航路）は作らない

### Breadcrumb（`App\View\Breadcrumb`）

| 項目 | 型 | 内容 |
|---|---|---|
| name | string | 表示する文字（「ホーム」「港別」・港の呼び名・会社名） |
| url | string | 絶対 URL（canonical と同じ形） |
| current | bool | いま見ているページ（最後の段）。画面ではリンクにしない |

| ページ | パンくず |
|---|---|
| トップ | 出さない |
| 港の一覧 `/ports` | ホーム › 港別 |
| 港のページ `/ports/{slug}` | ホーム › 港別 › <呼び名> |
| 会社ページ `/company/{id}` | ホーム › <会社名> |
