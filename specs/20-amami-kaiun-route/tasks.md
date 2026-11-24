# Tasks: 奄美海運（鹿児島〜喜界〜知名航路）の運航状況も出す

**Input**: [plan.md](plan.md)・[spec.md](spec.md)・[research.md](research.md)・[data-model.md](data-model.md)・[contracts/scraper-records.md](contracts/scraper-records.md)・[contracts/board-display.md](contracts/board-display.md)・[quickstart.md](quickstart.md)
**Tests**: 書く（2026-11-24 の公式ページを fixtures にして、contracts の表の行になることを確かめる。マルエー・マリックスの既存テストが変わらず通ることも FR-009 の確認）

各フェーズの終わりに `git commit` する（Constitution V）。

## Phase 1: Setup

- [X] T001 .specify/memory/constitution.md が 2.2.0（Last Amended 2026-11-24）で、ディレクトリ規約に「同じ公式サイトのグループ会社は親会社のスクレイパーを継いでよい」があることを確かめる（plan の段階で改定済み。無ければ実装を止めて `/speckit.constitution` で改定する）
- [X] T002 [P] scraper/tests/fixtures/amami/：specs/20-amami-kaiun-route/samples/ の3ファイルを `amami_20261124.html`・`ship_detail_amami_20261124.html`・`ship_detail_kikai_20261124.html` の名前でコピーする。あわせて便検索の結果を実サイトから保存する：`search_down_20261126.html`（鹿児島→平土野、フェリーあまみ 2026年11月26日 17:30 → 2026年11月27日 12:20、会社名「奄美海運」）・`search_mixed_20261126.html`（鹿児島→名瀬。実際は「マリックスライン㈱」の行が先・「奄美海運」の行が後。奄美海運の行を先にした並びはテストの中で行を入れ替えて作る）
- [X] T003 コミット（setup）

## Phase 2: Foundational（全ストーリーの前提）

**Purpose**: DB に奄美海運・航路・港・寄港地を入れる。マルエーのスクレイパーをクラス定数で分ける（振る舞いは変えない）

- [X] T004 app/migrations/Version20261125000000.php（新規）：data-model.md のとおり。(1) `ferry_companies` に `parent_company_id INT UNSIGNED DEFAULT NULL`（FK → ferry_companies.id、ON DELETE SET NULL）、`route_stops` に `boarding_place VARCHAR(64) DEFAULT NULL`。(2) 奄美海運の会社行（`INSERT … SELECT` で `parent_company_id` に `scraper_class = 'MarueFerry'` の id。無ければ NULL。ship_names・aliases は `json_encode(…, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)`）。(3) ports に喜界・古仁屋・平土野（aliases・slug・display_name）。鹿児島の aliases に「鹿児島本港」「北埠頭」を、まだ無ければ `JSON_ARRAY_APPEND` で足す。(4) 奄美海運の routes 2本（`INSERT … SELECT … FROM ferry_companies WHERE scraper_class = 'AmamiKaiun'`、direction 付き）。(5) route_stops 10行（下りの鹿児島だけ boarding_place「鹿児島本港北埠頭」）。(6) port_company_codes 5行（鹿児島 50・喜界 75・名瀬 70・古仁屋 77・平土野 79）。ID は決め打ちせず名前で引く（Version20261001000000.php と同じ書き方。会社・航路が無い空の DB でも通る）。down は data-model.md の「down()」のとおり逆順に消す。doc コメントに目的と「スクレイパーは `boarding_place`・`parent_company_id` を読まない」を書く
- [X] T005 [P] app/src/Entity/FerryCompany.php：`#[ORM\ManyToOne(targetEntity: self::class)] #[ORM\JoinColumn(name: 'parent_company_id', nullable: true, onDelete: 'SET NULL')] private ?FerryCompany $parentCompany = null;` と getter・setter
- [X] T006 [P] app/src/Entity/RouteStop.php：`#[ORM\Column(length: 64, nullable: true)] private ?string $boardingPlace = null;` と getter・setter（空の文字列は NULL で持つ）
- [X] T007 `make migrate`・`make lint-php`（Doctrine のスキーマの検証で差分が出ない）・`make check-schema` を通す。`make migrate` のあと `SELECT … FROM ferry_companies / routes / route_stops / port_company_codes / ports` で data-model.md の表どおりか見る。`doctrine:migrations:migrate prev` で down が通り、もう一度 up できることも確かめる
- [X] T008 scraper/scraper/scrapers/marue_ferry/state.py：`MarueState` にクラス定数 `STATUS_URL = KAGOSHIMA_URL`・`OWN_COMPANY_WORD = "マルエー"`・`OPERATED_BY_SCRAPER: str | None = "MarixLine"`・`EXTRA_VOYAGES = True` を足す（research R3）。`_marix_company_id()` を `_operated_by_company_id()` に変え、`OPERATED_BY_SCRAPER` が None なら None、そうでなければその scraper_class の会社 id を返す
- [X] T009 scraper/scraper/scrapers/marue_ferry/fetch.py：`self.http.get(KAGOSHIMA_URL…)` を `self.STATUS_URL` に。`_search()` の `is_other = "マルエー" not in company_name` を `self.OWN_COMPANY_WORD not in company_name` に。`self._extra_voyages` は `EXTRA_VOYAGES` が False なら全船 None（`_parse_extra_voyages()` を呼ばない）。モジュールの doc の URL の説明に「会社ごとの STATUS_URL」を足す
- [X] T010 scraper/scraper/scrapers/marue_ferry/statuses.py：航路単位の `source_url` の `KAGOSHIMA_URL` を `self.STATUS_URL` に。`marix_id = self._marix_company_id()` を `self._operated_by_company_id()` に（他社運航の目印の付け方は US2 の T030 で直す。ここでは名前だけ）
- [X] T011 `make test-scraper`・`make lint-scraper` を通す（マルエー・マリックスの既存テストが1つも変わらず通ること＝振る舞いが変わっていない）
- [X] T012 scraper/tests/conftest.py：`PORTS` に喜界（["喜界島", "喜界港", "湾港", "喜界"], "75"）・古仁屋（["古仁屋港", "古仁屋漁港", "古仁屋"], "77")・平土野（["平土野港", "平土野"], "79"）を足し、鹿児島の aliases に「鹿児島本港」「北埠頭」を足す。`AMAMI_STOPS`（down：鹿児島0・喜界1・名瀬1・古仁屋1・平土野1、up：平土野0・古仁屋0・名瀬0・喜界0・鹿児島1）と `amami_kaiun_company` fixture（会社「奄美海運」・scraper_class「AmamiKaiun」・routes「鹿児島〜平土野（下り）」「平土野〜鹿児島（上り）」）を足す。`setup_port_master()` は scraper_class が AmamiKaiun の会社には `AMAMI_STOPS`、港コードは寄港地の港だけ入れる（マルエーは今まで通り7港）。direction は `origin_port == "鹿児島"` で down
- [X] T013 `make test-scraper` を通してコミット（foundational）

**Checkpoint**: DB とマルエーのクラス定数の準備ができた。表示・行の値はまだ何も変わっていない

## Phase 3: User Story 1 - 喜界島・古仁屋・平土野から乗る人が、今日・明日の便の状態を見られる（P1）🎯 MVP

**Goal**: 奄美海運のスクレイパーが港の行を書き（FR-001・FR-004〜FR-007・FR-010・FR-014）、港ボードが (方向, 終点) で区切られて喜界・古仁屋・平土野のページに便が出る（FR-002）
**Independent Test**: 2026-11-24 の fixtures を読ませると contracts/scraper-records.md の表どおりの行になる。`/ports/kikai`・`/ports/koniya`・`/ports/hetono` に「下り（平土野行き）」「上り（鹿児島行き）」の行が出る

### スクレイパー

- [X] T014 [US1] scraper/scraper/scrapers/marue_ferry/common.py：`VoyageStatus` に `conditional_ports: frozenset[int] = frozenset()`、`ShipInfo` に `line_ports: frozenset[int] = frozenset()` を足す（data-model.md。コメントに「奄美海運の書き方でだけ入る」「空でなければその港だけ delayed・ほかは operating（FR-014）」）
- [X] T015 [US1] scraper/scraper/scrapers/marue_ferry/voyages.py：`_match_voyage()` で行に合ったとき、`len(ship.voyages) < 2` でも `voyage.conditional_ports` があれば行を使う（タグを使わない）。行を使うときは `line_ports=voyage.conditional_ports` も入れる。`_current_voyage_status()` は `_for_current_voyage()` のあと、`ship.line_ports` があり `ship.status` が delayed なら、その港なら `(delayed, 抜粋)`、ほかの港なら `(operating, None)` を返す（港別情報・use_recorded より後、assumed_operating より後に判定する。欠航・運休は今まで通り全港）
- [X] T016 [US1] scraper/scraper/scrapers/marue_ferry/voyages.py・statuses.py：`_future_voyage_status()` に `port_id` を渡す（statuses.py の呼び出しも直す）。合った行に `conditional_ports` があり状態が delayed なら、T015 と同じく港ごとに分ける。`len(ship.voyages) >= 2` でないときにタグを使う条件にも「`conditional_ports` が無ければ」を足す
- [X] T017 [US1] scraper/scraper/scrapers/amami_kaiun.py（新規）：`class AmamiKaiun(MarueFerry)`。`ROUTE_ORIGINS = ("鹿児島", "平土野")`・`STATUS_URL = "https://www.aline-ferry.com/amami/"`・`OWN_COMPANY_WORD = "奄美海運"`・`OPERATED_BY_SCRAPER = None`・`EXTRA_VOYAGES = False`。モジュールの doc に「同じ A"LINE のサイトなので MarueFerry を継ぐ（Constitution 2.2.0・specs/20-amami-kaiun-route research R2）」と、奄美海運の抜粋の書き方の例2つを書く
- [X] T018 [US1] scraper/scraper/scrapers/amami_kaiun.py：`_parse_voyages(excerpt)` を上書きする（research R5）。まず `super()._parse_voyages(excerpt)` を呼び、1つでも読めたらそれを返す。読めなければ、便の参照 `(?P<month>\d{1,2})/(?P<day>\d{1,2})\s*[(（][^)）]*[)）](?P<place>[^/／\s]*?発)[\s/／]*(?P<direction>上り|下り)便` を順に拾い、参照と参照のあいだ（最後は末尾まで）の文字を strip して空でなければ「状態の文」として、それまでに拾った参照全部に当てる。状態の文は全角・半角の括弧書きを取り除いてから `re.split(r"[・、\s]+", …)` して `self._classify()`。読めなければ `unknown_voyage_status` の警告で捨てる。条件付なら `self._resolver.find_all(状態の文)` の港 id を `conditional_ports` に。出港日は `nearest_date()`、`from_midway` は `self._is_from_midway(place, direction)`。状態の文が無いまま終わった参照は警告（`voyage_status_missing`）を出して捨てる
- [X] T019 [US1] scraper/scraper/scrapers/__init__.py：`from scraper.scrapers.amami_kaiun import AmamiKaiun`、`SCRAPER_REGISTRY` に `"AmamiKaiun": AmamiKaiun`
- [X] T020 [P] [US1] scraper/tests/test_amami_kaiun.py（新規）：`_parse_voyages()` の単体テスト。(1) 「11/23(月)鹿児島発　下り便　　11/24(火)平土野発　上り便　　　欠航」→ 2行（2026-11-23 下り・2026-11-24 上り、cancelled、conditional_ports 空）、(2) 「11/24(火)鹿児島発/下り便　11/25(水)平土野発/上り便　平土野港(徳之島)条件付き運航」→ 2行（delayed・conditional・conditional_ports＝{平土野}）、(3) 「11/24(火)鹿児島発/下り便 欠航　11/25(水)平土野発/上り便 条件付運航」→ 1行目 cancelled・2行目 delayed（便ごとに状態が違う）、(4) マルエーの書き方「■11月23日(月)鹿児島新港18：00発/下り便…条件付き運航」は super の読み取りになる、(5) 状態の文の無い「11/24(火)鹿児島発/下り便」は0行で警告。今日は 2026-11-24 に固定する（`_valid_date` を入れる）
- [X] T021 [US1] scraper/tests/test_amami_kaiun.py：fixtures を読ませた `parse_departures()` のテスト（test_marue_ferry.py の `_voyage_searches` と同じ要領で `_search` を差し替え、今を 2026-11-24 12:00 に固定）。contracts/scraper-records.md の表どおりか：フェリーきかいの 11/24 下り便は全港 operating・詳細 NULL、11/25 上り便は平土野だけ delayed（詳細＝抜粋）・古仁屋・名瀬・喜界 operating。フェリーあまみの 11/24 上り便は全港 cancelled。抜粋の行が1つ（1便だけ）で港の名前つきの条件付のときも、タグ「スケジュール変更」で全港 delayed にならないこと
- [X] T022 [US1] scraper/tests/test_amami_kaiun.py：(1) 便検索に奄美海運の行が無く「マリックスライン㈱」「マルエーフェリー」の行だけの日は ship_name 空の no_service で `operated_by_company_id` が NULL、(2) `parse()`（航路単位）の source_url が `/amami/`、(3) 臨時便の行を作らない（`EXTRA_VOYAGES = False`）、(4) `SCRAPER_REGISTRY["AmamiKaiun"]` が `AmamiKaiun`、(5) マルエーのスクレイパーに同じ fixtures の鹿児島→名瀬の検索を読ませても、フェリーあまみ・フェリーきかいの行を作らない、(6) `/amami/` の取得が例外になっても、同じ回のマルエーの run は行を書く（会社ごとに切り離されている。FR-010。scraper/scraper/main.py の会社ごとのループで確かめる）、(7) 便検索にある船が船ブロックに無ければ unknown で `ship_not_found` の警告
- [X] T023 [US1] `make test-scraper`・`make lint-scraper` を通してコミット（US1 スクレイパー）

### Web

- [X] T024 [US1] app/src/Repository/RouteStopRepository.php：`findBoardStops()` を research R7 のとおりにする。有効な航路を (direction, 終点の港 id) でまとめ、区切りごとに `['direction' => …, 'arrivalPort' => Port, 'departurePorts' => list<Port>, 'routeIds' => list<int>]` を返す。出発港は、区切りの中の航路の「終点を除く寄港順」をトポロジカル順でつなぐ（各航路で前の港 → 後の港の辺を張り、入次数0の港のうち「route.id が小さい航路で先に出てくる港」から取る。閉路があれば（航路どうしで港の前後が逆）、閉路に入った港は route.id の小さい航路での順に並べて続ける。閉路のケースのテストも T029 に1つ入れる）。区切りの順は 下り → 上り、同じ方向の中は区切りに入る一番小さい route.id の順。doc コメントの「2社で寄港順が同じ前提」を消し、戻り値の型を全部の `@param` で直す（PortFilterResolver・StatusController・PortBoardBuilder など `array{direction…}` を書いているところ全部。`grep -rn "departurePorts: list<Port>" app/src`）
- [X] T025 [US1] app/src/View/PortBoardDirection.php：コンストラクタに `string $sectionKey`（`{down|up}-{終点の港 id}`）を足し、`label(): string`（`{direction の label}（{arrivalPortName}行き）`）を足す。app/src/Enum/RouteDirectionEnum.php の `label()` は「下り」「上り」だけを返す。`new PortBoardDirection(` を呼んでいるところ（PortBoardBuilder・PortBoard::forCompany・テスト）を全部直す
- [X] T026 [US1] app/src/Service/PortBoardBuilder.php：行のまとめのキーを (日付, 方向, 港名) から (日付, sectionKey, 港 id) にする。`$statuses` の行の route id から区切りを引く表を `routeIds` で作る（区切りに入っていない航路の行は捨てる）。doc コメントの「2社分」を「全社分」に
- [X] T027 [US1] app/templates/status/ports.html.twig・index.html.twig・company.html.twig：見出しを `direction.direction.label` から `direction.label` に。ports.html.twig の行の id を `r-{{ day.date|date('Y-m-d') }}-{{ direction.sectionKey }}-{{ row.port.id }}` に（ほかに `r-…` を組み立てている所 — PortAlert::anchor() など — も同じキーにそろえる。`grep -rn "'r-'\|\"r-\|r-{{" app/src app/templates`）
- [X] T028 [US1] app/src/Service/PortFilterResolver.php：`departurePorts()`・`findDeparturePort()` など区切りをまたいで港を集めるところは、港 id で重複を除き、最初に出てきた順にする（鹿児島・名瀬が2つの区切りに出るため）。`PortAlert`・`PortAlertSummaryBuilder` の方向の見出しも `PortBoardDirection::label()` を使う
- [X] T029 [P] [US1] app/tests/Repository/RouteStopRepositoryTest.php（新規）・app/tests/Service/PortBoardBuilderTest.php・app/tests/Service/PortFilterResolverTest.php・app/tests/View/PortBoardTest.php：(1) マルエー・マリックス・奄美海運の航路で `findBoardStops()` が contracts/board-display.md の3区切り（出発港の並びも表どおり）を返す、(2) マルエー・マリックスだけなら今まで通りの2区切り（見出し「下り（那覇行き）」「上り（鹿児島行き）」・出発港も同じ）、(3) 名瀬の下りの行がマルエー（那覇行き）と奄美海運（平土野行き）で別の区切りに入る、(4) 上りの名瀬の行にマルエーと奄美海運の便が時刻順に並ぶ、(5) `departurePorts()` に鹿児島・名瀬が1回ずつ、(6) `forCompany()` が sectionKey を保つ。既存テストの `new PortBoardDirection(…)`・期待する見出しも直す
- [X] T030 [US1] app/src/DataFixtures/AppFixtures.php：奄美海運（parent＝マルエー）・3港（slug・display_name）・航路2本・寄港地（下りの鹿児島に boarding_place）と、今日の便の行（喜界発の上り・通常運航、平土野発の上り・条件付、鹿児島発の下り・通常運航）を足す（開発用。`make fixtures` で入れて画面を見られるように）
- [X] T031 [US1] app/tests/Controller/StatusControllerTest.php：`/ports/kikai`・`/ports/koniya`・`/ports/hetono` が 200 で、h1 が display_name 入り、「下り（平土野行き）」「上り（鹿児島行き）」の行が出る。`/ports/naze` に3つの区切りが出て行の id が重ならない（id の一覧に重複が無い）。`/ports?dir=down` は下りの2区切りだけ
- [X] T032 [US1] `make test-php`・`make phpstan`・`make cs-php`・`make lint-php` を通してコミット（US1 Web）

**Checkpoint**: 喜界・古仁屋・平土野の港のページに奄美海運の便が状態つきで出る（MVP）

## Phase 4: User Story 2 - 名瀬・鹿児島の利用者が、鹿児島航路の便と並べて奄美海運の便も見られる（P2）

**Goal**: 会社の便が混ざらない（FR-008）。鹿児島の奄美海運の便に乗り場が出る（FR-003）
**Independent Test**: 鹿児島→名瀬の検索で奄美海運の行が先に来ても、マルエーの no_service の行の目印はマリックス。`/ports/kagoshima` の奄美海運の便にだけ「乗り場：鹿児島本港北埠頭」

- [X] T033 [US2] scraper/scraper/scrapers/marue_ferry/statuses.py：no_service の行の他社運航の目印を、`next((r for r in rows if r.is_other_company), None)` ＋「マリックス」の判定から、他社の行のうち `OPERATED_BY_SCRAPER` の会社の行を探す形にする。会社名の語は `OPERATED_BY_SCRAPER` から引く小さな表（`{"MarixLine": "マリックス"}`）を state.py に置く。`OPERATED_BY_SCRAPER` が None なら常に None（research R4）
- [X] T034 [US2] scraper/tests/test_marue_ferry.py：`search_mixed_20261126.html`（奄美海運の行が先・マリックスの行が後）を読ませると、マルエーの no_service の行の `operated_by_company_id` がマリックス。奄美海運の行だけ（マリックスの行が無い）なら NULL
- [X] T035 [US2] `make test-scraper` を通してコミット（US2 スクレイパー）
- [X] T036 [US2] app/src/View/PortBoardEntry.php：`?string $boardingPlace = null` を足す。app/src/Service/PortBoardBuilder.php は、区切りの航路の寄港地（route id × 港 id → boarding_place）の表を作って、便のエントリに入れる（`findBoardStops()` は寄港地を全部読んでいるので、そこで区切りごとに `boardingPlaces: array<int, array<int, string>>`（route id → 港 id → 乗り場。値がある寄港地だけ）を足して返す。クエリは増やさない。T024 の `@param` の型にも足す）
- [X] T037 [US2] app/templates/status/_port_entry.html.twig：2段目（船名／会社名・着時刻）の船名の後ろに、`entry.boardingPlace` があれば `<span>乗り場：{{ entry.boardingPlace }}</span>` を出す（contracts/board-display.md）
- [X] T038 [US2] app/tests/Service/PortBoardBuilderTest.php・app/tests/Controller/StatusControllerTest.php：奄美海運の鹿児島発の便に `boardingPlace`「鹿児島本港北埠頭」、マルエーの鹿児島発の便は NULL。`/ports/kagoshima` に「乗り場：鹿児島本港北埠頭」が1回だけ（奄美海運の便の数だけ）出て、マルエーの便のブロックには出ない
- [X] T039 [US2] `make test-php`・`make phpstan`・`make cs-php` を通してコミット（US2 Web）

**Checkpoint**: 名瀬・鹿児島で3社の便を比べられ、鹿児島の乗り場の違いが分かる

## Phase 5: User Story 3 - トップ・会社ページ・通知でも奄美海運の航路が分かる（P3）

**Goal**: 奄美海運のカード・会社ページ（船の名前・グループ会社）・通知（FR-011〜FR-013）
**Independent Test**: トップに奄美海運のカード。奄美海運の会社ページに「運航船：フェリーあまみ・フェリーきかい」と「マルエーフェリーのグループ会社」（リンク）。マルエーの会社ページに奄美海運の便が無い。通知の方向が「上り（鹿児島行き）」

- [X] T040 [US3] app/templates/status/company.html.twig：`company.parentCompany` があれば、船の名前・別名の1行（`.company-aliases`）に ` ／ ` でつないで `<a href="{{ path('app_status_company', {id: company.parentCompany.id}) }}">{{ company.parentCompany.name }}</a>のグループ会社` を足す（親が無効な会社ならリンクにせず名前だけ）。1行を出す条件にも parentCompany を入れる
- [X] T041 [P] [US3] app/src/View/IrregularService.php：`directionLabel()` を `{direction の label}（{route.destinationPort}行き）` にする（destinationPort が空なら方向だけ。direction が無ければ今まで通り航路名）
- [X] T042 [US3] app/src/Controller/StatusController.php：トップの会社カード・`routeBadges()`・`routesWithExtra()`・`splitIdleCompanies()` が方向（`RouteDirectionEnum`）で航路を探しているところを見て、同じ方向の区切りが2つあっても奄美海運の航路が自分の区切りを見るようにする。CompanyDaysBuilder・`PortBoardDay::hasDeparturesOf()`・`hasRegularDeparturesOf()`・`midwayDeparturesOf()` も同じ。完了の条件は T043 の (7) のテストが通ること（通れば直さなくてよい）
- [X] T043 [US3] app/tests/Controller/StatusControllerTest.php・app/tests/Service/IrregularServiceCollectorTest.php・app/tests/Command/NotifyIrregularStatusesCommandTest.php・app/tests/Controller/SeoControllerTest.php：(1) トップに奄美海運のカード、(2) 奄美海運の会社ページに船の名前とグループ会社のリンク（`/company/{マルエーの id}`）、マルエーの会社ページには出ない、(3) マルエーの会社ページに「フェリーあまみ」「フェリーきかい」が出ない、(4) 奄美海運の会社ページのボードは「下り（平土野行き）」「上り（鹿児島行き）」だけ、(5) 通知メールに「会社名: 奄美海運」「方向　: 上り（鹿児島行き）」、マルエーは「方向　: 下り（那覇行き）」のまま、(6) sitemap.xml に `/ports/kikai`・`/ports/koniya`・`/ports/hetono` と奄美海運の会社ページ、(7) 同じ日に「下り（那覇行き）」「下り（平土野行き）」の両方に便があるとき、トップのマルエー・奄美海運それぞれのカードの航路の要約と、それぞれの会社ページの日ごとの状態（便あり・便なし・情報なし）と要約行が、自分の航路の便だけで決まる（ほかの会社の区切りの便で「便あり」にならない）
- [X] T044 [US3] `make test-php`・`make phpstan`・`make cs-php`・`make lint-php` を通してコミット（US3）

**Checkpoint**: トップ・会社ページ・通知に奄美海運が出る

## Phase 6: Polish & Cross-Cutting

- [X] T045 [P] CLAUDE.md・README.md（どちらもスクレイパー追加手順がある）：「スクレイパー追加手順」に「同じ公式サイトのグループ会社は、親会社のスクレイパーを継いでクラス定数（`STATUS_URL`・`OWN_COMPANY_WORD`・`OPERATED_BY_SCRAPER`・`EXTRA_VOYAGES`・`ROUTE_ORIGINS`）を上書きする（例：`amami_kaiun.py`）」を、「重要な設計決定」に「港ボードは (方向, 終点の港) で区切る。乗り場は `route_stops.boarding_place`、グループ会社は `ferry_companies.parent_company_id`」を足す。AGENTS.md を CLAUDE.md から作っているなら作り直す（メモリ「Codex 用 AGENTS.md」）
- [X] T046 [P] specs/4-departure-port-status/spec.md など、「2社で寄港順が同じ」「下り（那覇行き）」を前提に書いている spec・data-model に、20-amami-kaiun-route で区切りを (方向, 終点) に変えたことを1行ずつ追記する（`grep -rln "寄港順が同じ\|那覇行き" specs/`）
- [X] T047 quickstart.md の手順をすべて実行する（`make scraper-run` で奄美海運の行が入る、Web の 1〜8、`make notify-dry-run`）。375px 幅で港のページ・会社ページに横スクロールが出ないことも見る（2026-11-24 実施。375px 幅はブラウザで未確認：乗り場の span は既存の flex-wrap の行に入るだけなので崩れにくいが、公開前に目で見る）
- [X] T048 `make test-scraper`・`make lint-scraper`・`make check-schema`・`make test-php`・`make phpstan`・`make cs-php`・`make lint-php`・`make audit`・`make verify-prod` を通してコミット

## Dependencies & Execution Order

- Phase 1 → Phase 2 → US1 → US2 → US3 → Polish
- Phase 2 の中：T004 → T005・T006（並行）→ T007。T008 → T009・T010 → T011。T012 は T004 と並行できる（スクレイパーのテストの DB は SQLite で、マイグレーションを使わない）
- US1 の中：スクレイパー（T014〜T023）と Web（T024〜T032）は別々に進められる。スクレイパーは T014 → T015 → T016 → T017 → T018 → T019 → T020〜T022。Web は T024 → T025 → T026 → T027・T028 → T029〜T031
- US2：T033 は T010 のあと。T036 は T024・T026 のあと
- US3：T040 は T005 のあと。T041 は T025 のあと（label() の変更）
- T045・T046 は並行できる

## Parallel Example: User Story 1

```text
スクレイパー担当: T014 → T015 → T016 → T017 → T018 → T019 → T020・T021・T022
Web 担当:         T024 → T025 → T026 → T027・T028 → T029・T030 → T031
```

## Implementation Strategy

- **MVP**：Phase 1・2 と US1。喜界・古仁屋・平土野の利用者に状態を出せる。ここで本番に出してもよい（名瀬・鹿児島にも奄美海運の便は出る。乗り場の表示と目印の修正が無いだけ）
- **次**：US2（会社の便が混ざらないことの念押しと乗り場）→ US3（カード・会社ページ・通知）
- 各フェーズの終わりにテストを通してコミットする。マルエー・マリックスの既存テストが通らなくなったら、そのフェーズの中で直す（FR-009）
