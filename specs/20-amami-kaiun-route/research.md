# Research: 奄美海運（鹿児島〜喜界〜知名航路）の運航状況も出す

調べた日：2026-11-24。公式ページの保存は [samples/](samples/)（`/amami/` と船の詳細ページ2つ）。

## R1. 公式サイトの作り（鹿児島航路との違い）

**Decision**: 奄美海運も、マルエーフェリーと同じ取り方（運航状況ページの船ブロック＋便検索＋船の詳細ページ）で取る。違うのは URL・自社の便の見分け方・抜粋の便の行の書き方だけ。

**確かめたこと**:

- 運航状況ページ `https://www.aline-ferry.com/amami/` の船ブロックは、`/kagoshima/` と同じ HTML（`a > div.route-head > div.ferry-name`、`div.tag-list span`、`div.situation-excerpt`、`a[href]` が詳細ページ `…/status/route-amami/ferry-amami/29552/`）。今の `_parse_ships()` で船名・タグ・抜粋・詳細の URL がそのまま読める
- タグは「欠航」「スケジュール変更」「条件付運航」（span の class は `tag-canceled`・`tag-sche`・`tag-conditionally`）。今の `_parse_status_text()` で全部読める（スケジュール変更・条件付 → delayed）。spec FR-006 は今の実装で満たせる
- 便検索 `search/result.php` に奄美海運の便が出る（航路名「鹿児島～喜界～知名航路」、会社名「奄美海運」）。港コードは 鹿児島=50・喜界島=75・名瀬=70・古仁屋=77・平土野=79（知名=81 は「出港船なし」）
- 鹿児島→名瀬・名瀬→鹿児島の検索には、マルエー（またはマリックス）の便と奄美海運の便が一緒に出る。2026-11-26 の鹿児島→名瀬は「マリックスライン㈱」の行が先、「奄美海運」の行が後だった
- 詳細ページには定型の注意書き（「台風の影響や」）が無い。そのため `utils/port_notice.py` の `_detail_body()` は None を返し、港別情報には抜粋だけを使う（今の作りのまま。読み違えるより取りこぼす側）

## R2. スクレイパーの置き場所とクラス

**Decision**: `scraper/scraper/scrapers/amami_kaiun.py` に `AmamiKaiun(MarueFerry)` を作る。`SCRAPER_REGISTRY` に `"AmamiKaiun"` で登録し、`ferry_companies.scraper_class = 'AmamiKaiun'` の会社行を足す。MarueFerry 側は、会社ごとに違う値をクラス定数にする（R3）。

**Rationale**:

- 同じ公式サイト・同じ HTML・同じ便検索なので、取り方・便の特定・今の便／先の便・出港済みの扱い（4・9・11・12 で作り込んだもの）を全部そのまま使える。作り直すとそれを全部やり直すことになる
- 会社を分けるので（spec Clarifications）、`ferry_companies` の行・`routes`・`port_company_codes`・`raw_html_hash`・`scraper_logs` が会社ごとに分かれる。片方が失敗してももう片方は動く（FR-010。`get_all_scrapers()` が会社ごとにインスタンスを作って順に動かす）

**Constitution との関係**: ディレクトリ規約は「パッケージの中は、その会社のコードだけ。会社をまたいで使うものは `BaseScraper` か `utils/`」。`AmamiKaiun` が `MarueFerry` を継ぐのはこの規約の想定外なので、Constitution に「同じ公式サイト・同じ仕組みで運航情報を出すグループ会社は、親会社のスクレイパーを継いでクラス定数だけ変えてよい」を足す（MINOR、2.2.0。plan.md の Complexity Tracking）。

**Alternatives considered**:

- マルエーの共通部分を `BaseScraper` か `utils/` に移す：A"LINE のサイトにしか使えないコード（便検索・船ブロック・抜粋の書き方）を、全社の基底やユーティリティに置くことになる。量も大きく（約1,900行）、移すだけで差分が膨らむ
- `MarueFerry` 1つで2社分を取る（1つの scraper_class で routes を4本持つ）：`TwoWayScraper` は1社2航路の前提。会社を分けるという Clarifications の答えとも合わない
- `marue_ferry/` パッケージの中に `AmamiKaiun` を置く：パッケージの中は1社のコードだけ、という規約に正面から反する

## R3. MarueFerry をクラス定数で分ける点

**Decision**: 次の値をクラス定数にし、`AmamiKaiun` で上書きする。

| 定数 | MarueFerry | AmamiKaiun | 今の書き方 |
|---|---|---|---|
| `ROUTE_ORIGINS` | `("鹿児島", "那覇")` | `("鹿児島", "平土野")` | 既にある |
| `STATUS_URL` | `…/kagoshima/` | `…/amami/` | `KAGOSHIMA_URL` を直接使っている（fetch・航路単位の source_url） |
| `OWN_COMPANY_WORD` | `"マルエー"` | `"奄美海運"` | `_search()` の `"マルエー" not in company_name` |
| `OPERATED_BY_SCRAPER` | `"MarixLine"` | `None` | `_marix_company_id()`・`"マリックス" in other.company_name` |
| `EXTRA_VOYAGES` | `True` | `False` | 臨時便（12-marue-extra-voyages）。False なら `_parse_extra_voyages()` を呼ばず None（行を作らず消しもしない） |

`KAGOSHIMA_URL` の名前は `marue_ferry/__init__.py` から外に出しているので残し、`MarueFerry.STATUS_URL = KAGOSHIMA_URL` にする（テストの import を変えない）。

**Rationale**: 会社ごとに違うのはこの5つだけ。メソッドを上書きするより、値を変えるほうが読みやすく、マルエー側の振る舞いが変わらないことも確かめやすい（FR-009）。

## R4. 便検索の結果を会社で分ける（FR-008）

**Decision**:

- `SearchRow.is_other_company` は `OWN_COMPANY_WORD not in company_name` で決める（マルエーから見た奄美海運も、奄美海運から見たマルエー・マリックスも「他社」）
- 「他社運航」の目印（`operated_by_company_id`）は、他社の行のうち `OPERATED_BY_SCRAPER` の会社名（マリックス）を含む行を探して付ける。今は「他社の行の1つ目」を見ていて、奄美海運の行が先に来ると目印が付かない（今の本番でも起こりうる。R1 の通り並び順は保証されない）。これを直す
- 奄美海運は目印を付けない（その日に奄美海運の便が無いとき、検索に出るマルエーの便は別の航路の便なので）

**Rationale**: 2026-11-24 の時点で、鹿児島→名瀬の検索に奄美海運の便がもう出ている。マルエーの判定は今も「他社の便」として外しているので表示は崩れていないが、目印の付け方だけ並び順に依存している。

## R5. 抜粋の便の行（奄美海運の書き方）

**Decision**: `AmamiKaiun._parse_voyages()` で、今のマルエーの書き方（`VOYAGE_LINE`）に加えて、奄美海運の書き方を読む。マルエーの書き方で1つでも読めたらそれを使い、読めなければ奄美海運の書き方を試す。

奄美海運の書き方：

```
11/23(月)鹿児島発　下り便　　11/24(火)平土野発　上り便　　　欠航
11/24(火)鹿児島発/下り便　11/25(水)平土野発/上り便　平土野港(徳之島)条件付き運航
```

- 便の参照 `M/D(曜)<港>発[／/ 　]*(上り|下り)便` を順に拾う
- 便の参照のあとから次の便の参照（または終わり）までの文字が空白でなければ、それが状態の文。状態の文が来るまでに拾った便の参照に、全部同じ状態を当てる（1行に2便・状態は最後に1つ）
- 状態の文は括弧書きを除いて分類する（`_classify()`。マルエーの `VOYAGE_STATUS_END` は「(」で切るので、「平土野港(徳之島)条件付き運航」が「平土野港」だけになって読めない）
- 状態の文が条件付で、港の名前があれば（`PortResolver.find_all()`）、その港を `VoyageStatus.conditional_ports` に入れる（R6）
- 出港日の年は `nearest_date()`、途中の港から書いた行かは `_is_from_midway()`（今のまま）

**Rationale**: 2026-11-24 の2隻とも、この書き方で全部読める。「状態は最後に1つ」の書き方は、便ごとに状態が違うとき（「…下り便 欠航 …上り便 条件付運航」）にも、空白でない文字の区切りで正しく分かれる。

**Alternatives considered**: `VOYAGE_LINE` を広げて両方を1つの正規表現で読む：マルエーの読み取り（11・13 で調整した）に影響が出る。FR-009 を守るため分ける。

## R6. 港の名前つきの条件付（FR-014）

**Decision**:

- `VoyageStatus` に `conditional_ports: frozenset[int] = frozenset()` を足す。R5 の奄美海運の書き方でだけ入れる（マルエーの行は空のまま。マルエーの振る舞いは変えない）
- `ShipInfo` に `line_ports: frozenset[int] = frozenset()` を足し、`_match_voyage()` が行に合ったとき行の `conditional_ports` を入れる
- `_match_voyage()`・`_future_voyage_status()` の「行が1つだけならタグ」は、行に `conditional_ports` があるときは使わない（タグの「スケジュール変更」で全港 delayed にしない。spec FR-014 の後半）
- 状態の決め方（今の便・先の便とも）：行が条件付で `conditional_ports` があれば、その港の行は delayed（詳細は抜粋）、ほかの港の行は operating（詳細なし）。港の名前が無いときは今まで通り（今の便は港別情報＋タグ、先の便は全港 delayed）
- 欠航・運休は `conditional_ports` を見ない（全港）

**Rationale**: 2026-11-24 の `extract_port_notices()` は、抜粋「…平土野港(徳之島)条件付き運航」から平土野の conditional を拾えた。ただし港別情報は「船の抜粋全体」から作るので、どの便の話か分からない。行ごとに持てば、先の便（11/25 平土野発上り）にも当てられる。

**確かめた結果（2026-11-24、フェリーきかい）**: 下り便（11/24 鹿児島発）は平土野が終点で行が無いので全港 operating、上り便（11/25 平土野発）は平土野だけ delayed・古仁屋・名瀬・喜界は operating（spec US1 シナリオ3）。

## R7. 港ボードの区切り（Web）

**Decision**: 港ボード（トップ・港別・港のページ・会社ページ・通知の範囲）の区切りを「方向」から「方向＋終点の港」にする。

- `RouteStopRepository::findBoardStops()` は、有効な航路を (方向, 終点の港) でまとめ、区切りごとに出発港（終点を除く）を返す。同じ区切りの航路が2本以上あれば、出発港を寄港順を崩さないようにつなぐ（トポロジカル順。同じ順位なら route.id の小さい航路の港を先）。区切りの順は 下り → 上り、同じ方向の中は route.id の小さい航路の区切りが先
- 返す配列に `routeIds`（その区切りの航路 ID）を足す。`PortBoardBuilder` は行を (日付, 区切り, 出発港) でまとめる（今は (日付, 方向, 出発港)）
- 見出しは「下り（那覇行き）」「下り（平土野行き）」「上り（鹿児島行き）」。`RouteDirectionEnum::label()` は方向だけ（「下り」「上り」）を返すようにし、終点は区切りから付ける（通知メールの「方向」も同じ）
- 港の絞り込み（`dir=down|up`）は今のまま。同じ方向の区切りは全部出る

2026-11-24 のデータでの区切り：

| 区切り | 出発港 | 航路 |
|---|---|---|
| 下り（那覇行き） | 鹿児島・名瀬・亀徳・和泊・与論・本部 | マルエー・マリックスの下り |
| 下り（平土野行き） | 鹿児島・喜界・名瀬・古仁屋 | 奄美海運の下り |
| 上り（鹿児島行き） | 那覇・本部・与論・和泊・亀徳・平土野・古仁屋・名瀬・喜界 | マルエー・マリックス・奄美海運の上り |

**Rationale**:

- 今の作りは「2社で寄港順が同じ」前提（`findBoardStops()` のコメント）。奄美海運の下りは終点が違い、見出し「下り（那覇行き）」も間違いになる
- 上りは3社とも鹿児島行きなので1つにまとめると、名瀬の利用者は「名瀬発 → 鹿児島」の1行で3社の便を時刻順に比べられる（spec US2）
- 区切りを航路ごと（同じ寄港順ごと）にすると、名瀬のページに「上り（鹿児島行き）」が2つ並び、見分けが付かない

**Alternatives considered**:

- 方向だけで区切り、出発港をつなぐ：下りの見出しの終点が1つに決まらない。奄美海運の便が「那覇行き」の中に出る
- 会社ごとに区切る：名瀬・鹿児島で比べにくくなる（US2 の価値が減る）

**気をつけること**: `ports.html.twig` の行の id（`r-{日付}-{方向}-{港 id}`）は、鹿児島・名瀬が下りの2つの区切りに出るので重なる。区切りのキー（方向＋終点の港 id）を入れる。

## R8. 鹿児島の乗り場（FR-003）

**Decision**: `route_stops` に `boarding_place`（VARCHAR(64)、NULL 可）を足し、奄美海運の鹿児島（下りの始発）だけ「鹿児島本港北埠頭」を入れる。港の便の1件（`_port_entry.html.twig`）で、値があれば「乗り場：鹿児島本港北埠頭」を2段目に出す。

**Rationale**: 乗り場は「航路 × 港」で決まる（同じ鹿児島でもマルエー・マリックスは鹿児島新港）。港のページを分けると、「鹿児島発の便」を探す人が2ページを見ることになる。

**Alternatives considered**:

- マルエー・マリックスの鹿児島にも「鹿児島新港」を入れる：今の表示が変わる（FR-009）。必要になったら値を入れるだけで出せる
- 港を「鹿児島（北埠頭）」として別に作る：港のページ・サイトマップが割れ、spec の Assumptions（港のページは分けない）とも合わない

スクレイパーの `RouteStop` モデルには足さない（読まないため。`make check-schema` はモデルの列が DB にあるかを見るので、DB にだけある列は問題ない）。

## R9. 会社の行・グループ会社の表示（FR-012・FR-013）

**Decision**:

- `ferry_companies` に奄美海運を足す：name「奄美海運」、website_url `https://www.aline-ferry.com/amami/`、scraper_class `AmamiKaiun`、ship_names `["フェリーあまみ","フェリーきかい"]`、aliases `["A\"LINE（エーライン）"]`
- `ferry_companies` に `parent_company_id`（自分への FK、NULL 可）を足し、奄美海運にマルエーフェリーの id を入れる。会社ページ・会社カードでは「マルエーフェリーのグループ会社」と出し、マルエーフェリーの会社ページへリンクする
- マルエーの会社ページには奄美海運の便を入れない（`PortBoard::forCompany()` は会社 ID で絞っているので、今のまま）

**Rationale**: 「グループ会社」という関係はデータで持つほうが、文言を変えるときに困らない。親会社の名前・リンクは親の行から出せる。

**Alternatives considered**: 文字の列（`note`）にする：親会社の名前を2か所に持つことになる。

## R10. 港の行・別名・ページ

**Decision**: `ports` に3港を足す（slug は一度決めたら変えない）。

| name | aliases | slug | display_name |
|---|---|---|---|
| 喜界 | 喜界島, 喜界港, 湾港, 喜界 | kikai | 喜界島（湾港） |
| 古仁屋 | 古仁屋港, 古仁屋漁港, 古仁屋 | koniya | 奄美大島（古仁屋港） |
| 平土野 | 平土野港, 平土野 | hetono | 徳之島（平土野港） |

鹿児島の別名に「鹿児島本港」「北埠頭」を足す（詳細ページの「北埠頭(鹿児島本港)」を鹿児島として読むため）。

**気をつけること**: 「徳之島」は亀徳・平土野の両方にあるので、どちらの別名にも入れない（今も入っていない）。港別情報は「平土野港(徳之島)」の括弧を島名として捨てる（R1 で確かめた）。

## R11. 便検索の回数

**Decision**: 設定（`MARUE_SEARCH_DAYS_AHEAD`・`MARUE_FAR_SEARCH_INTERVAL_HOURS`・`MARUE_SEARCH_DELAY_SECONDS`）は奄美海運にもそのまま使う。

**見積もり**: 奄美海運は方向ごとに終点以外の4港。今日・明日は毎回 4港 × 2方向 × 2日 ＝ 16 回、2日先以降は6時間おき（抜粋に便の行がある日は毎回）。マルエーの今の回数（6港 × 2方向 × 2日 ＝ 24 回＋α）の3分の2くらいが増える。30分おきの実行の中で、待ち時間（既定値 0.5 秒）を足しても十数秒〜数十秒の増え方。

**Alternatives considered**: 奄美海運だけ別の設定を作る：同じサイトへの負荷の設定が2つに分かれ、合計が見えにくくなる。
