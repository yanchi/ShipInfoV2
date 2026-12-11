# Tasks: 港のページを地名の検索で上に出す（港の案内文・港どうしのリンク・構造化データ）

**Input**: [plan.md](plan.md)・[spec.md](spec.md)・[research.md](research.md)・[data-model.md](data-model.md)・[contracts/port-page.md](contracts/port-page.md)・[contracts/structured-data.md](contracts/structured-data.md)・[quickstart.md](quickstart.md)
**Tests**: 書く（SC-001・SC-002・SC-006 と contracts の形をテストで確かめる。今までの機能と同じく PHPUnit）

各フェーズの終わりに `git commit` する（Constitution V）。

## Phase 1: Setup

なし（新しいライブラリ・設定は無い）

## Phase 2: Foundational（全ストーリーの前提）

**Purpose**: 航路ごとの「方向・会社・寄港順・乗り場」を読めるようにし、鹿児島の乗り場のデータを入れる（research R1・R5、FR-004a）

- [X] T001 [P] app/src/View/ActiveRoute.php（新規）：`final readonly class ActiveRoute`。`int $routeId`・`RouteDirectionEnum $direction`・`FerryCompany $company`・`list<Port> $ports`（寄港順、始発〜終点）・`array<int, string> $boardingPlaces`（港 id => 乗り場）。doc コメントに「`RouteStopRepository::findActiveRoutes()` の 1 要素。specs/22-port-search-ranking data-model.md」
- [X] T002 app/src/Repository/RouteStopRepository.php：`findActiveRoutes(): list<ActiveRoute>` を足す。今の `findBoardStops()` の先頭のクエリ（有効な航路・有効な会社・direction あり、route.id → stop_order の順）を移し、`fc` も select して会社を取る。寄港地が 2 つ未満の航路は返さない。`findBoardStops(?array $routes = null)` に変え、`$routes` が null なら中で `findActiveRoutes()` を呼び、渡されたらそれを使って今と同じ区切りを作る（戻り値の形・順は変えない。今の呼び出し元は引数なしのまま）
- [X] T003 app/tests/Repository/RouteStopRepositoryTest.php：`findActiveRoutes()` のテストを足す。(1) 寄港順どおりの港と会社・方向、(2) 乗り場のある寄港地だけ `boardingPlaces` に入る、(3) 無効な航路・無効な会社・direction null の航路・寄港地 1 つの航路は返らない。今の `testFindBoardStopsSectionsByArrival` などがそのまま通ることを確かめる
- [X] T004 [P] app/migrations/Version20261211000000.php（新規）：data-model.md の up・down の SQL（MarueFerry・MarixLine の下りの航路の鹿児島の寄港地に `boarding_place = '鹿児島新港'`。up は `boarding_place IS NULL` の行だけ、down は `'鹿児島新港'` の行だけ NULL）。ID を決め打ちしない。doc コメントに目的・「スクレイパーは boarding_place を読まない」・「港ボードの便の行にも出る（clarify）」を書く（Version20261125000000.php と同じ書き方）
- [X] T005 [P] app/src/DataFixtures/AppFixtures.php：マルエー・マリックスの航路（`STOPS`）の鹿児島の寄港地に乗り場「鹿児島新港」を入れる（下りだけ。マイグレーションと同じ）
- [X] T006 app/tests/Controller/StatusControllerTest.php：`testBoardingPlaceShownOnlyForAmami` はテスト用の会社のデータで動いていて今のままで通ることを確かめる。新しく、テスト用の会社の鹿児島の寄港地に乗り場「鹿児島新港」を付けたとき、その会社の便の行に「乗り場：鹿児島新港」、奄美海運の便の行に「乗り場：鹿児島本港北埠頭」が出るテストを足す（FR-004a）
- [X] T007 `make migrate`（up のあと `bin/console doctrine:migrations:migrate prev` で down、もう一度 up を確かめる）・`make test-php`・`make phpstan`・`make lint-php`・`make check-schema` を通してコミット

**Checkpoint**: 港ボードの見た目は鹿児島の便の行に「乗り場：鹿児島新港」が足されるだけ。ほかは今と同じ

## Phase 3: User Story 1 - 島・港の名前で検索した人が、その港のページで知りたいことがそろっている（P1）🎯 MVP

**Goal**: 港のページの見出しの下に、データから作った案内文（行き先の島・寄る会社・乗り場・別名）を出し、説明文に行き先を入れる（FR-001〜FR-007）
**Independent Test**: `/ports/kagoshima`・`/ports/naze`・`/ports/kametoku`・`/ports/hetono` の `section.port-guide p` が contracts/port-page.md の文の決まりどおり

- [X] T008 [P] [US1] app/src/View/PortGuide.php（新規）：`final readonly class PortGuide`。`Port $port`・`array<string, list<string>> $destinations`（`down`・`up` => 島の名前）・`list<string> $companies`・`list<array{place: string, companies: list<string>}> $boardingPlaces`・`list<string> $aliases`・`list<PortNeighbor> $neighbors`（US2 までは空の配列で作る）。`hasDestinations(string $direction): bool` のような Twig で使う小さい getter を足してよい
- [X] T009 [US1] app/src/Service/PortGuideBuilder.php（新規）：`build(Port $port, list<ActiveRoute> $routes, list<Port> $departurePorts): PortGuide`。
  - 行き先（research R3）：方向ごとに、`$port` を含む航路の「`$port` よりあとの港」を集めて `RouteStopRepository::mergeSequences()` でつなぎ、各港を島の名前（`displayName` の「（」より前。無ければ `name`）にして、同じ島は最初の 1 回だけ残す。`$port` 自身の島と同じ名前は除く（名瀬の下りの古仁屋＝奄美大島など）
  - 会社（research R4）：`$port` を含む航路の会社を会社 id の順で重なりなく
  - 乗り場（research R5）：`$port` の乗り場を「乗り場 → 会社名の並び」に。乗り場の最初に出てきた順
  - 別名（research R6）：`$port->getAliases()` のうち、`name`・`displayName`・乗り場のどれかに含まれる（`str_contains`）ものを除いた残り
- [X] T010 [US1] app/tests/Service/PortGuideBuilderTest.php（新規）：エンティティを new して（DB を使わず）確かめる。(1) 鹿児島：下りの行き先が「喜界島・奄美大島・徳之島・沖永良部島・与論島・沖縄」の形で上りは無し、会社 3 社が id 順、乗り場 2 つ（鹿児島新港 → 2 社、鹿児島本港北埠頭 → 1 社）、別名は空、(2) 名瀬：下りに古仁屋の「奄美大島」が入らない、上りが「喜界島・鹿児島」、別名に「名瀬港」が入らない、(3) 亀徳：別名が「亀徳新港」だけ、(4) 平土野：会社が 1 社、(5) どの航路にも無い港：行き先・会社が空
- [X] T011 [P] [US1] app/templates/status/_port_guide.html.twig（新規）：`<section class="port-guide small mb-2" aria-label="港の案内">` の中の `<p class="mb-1">` を contracts/port-page.md の文の決まりで組む（行き先 2 方向・片方だけ、会社 1 社・複数、乗り場の有無と「寄る会社すべてが同じ乗り場」なら会社名を省く、別名の有無）。「運航」「運行」は書かない。空の括弧や「とも呼ばれます」だけが残らない
- [X] T012 [US1] app/src/Controller/StatusController.php：`port()` で `PortGuideBuilder` を受け取る。最初に `$routes = $routeStopRepository->findActiveRoutes()` を 1 回だけ呼び、`$boardStops = $routeStopRepository->findBoardStops($routes)` と `$portGuideBuilder->build($port, $routes, $portFilterResolver->departurePorts($boardStops))` の両方に使う。PortGuide は `renderPorts()` に `portGuide` として渡す（`ports()` は null）
- [X] T013 [US1] app/templates/status/ports.html.twig：h1 のすぐ下（日付ボタンの前）で `portGuide` があれば `_port_guide.html.twig` を include。港のページの description を「<呼び名>を出るフェリーの今日・明日の運航（運行）状況と出港時刻。<行き先の島…>へのマルエーフェリー・…の欠航・遅延を4日分、毎時更新でお知らせします。」のように、呼び名と主な行き先（島の名前、下り・上りを合わせて重なりなく）・寄る会社を入れる形にする（FR-006。「運航（運行）」は 1 回のまま。会社名は今の決め打ちをやめ PortGuide の会社にする）
- [X] T014 [US1] app/tests/Controller/StatusControllerTest.php：テスト用の会社・航路（`createPortBoardData`・`createAmamiData`）で、(1) 港のページに `section.port-guide` が 1 つあり、h1 のあと・`nav.date-nav` より前にある、(2) 文に呼び名・行き先の島・会社名が入る、(3) `/ports`（全港）には `section.port-guide` が無い、(4) 4 日分に便が無い港でも案内文が出る、(5) description に呼び名と行き先が入り「運航（運行）状況」が 1 回、(6) `testUnkoSpellingOnlyInDescription` が港のページでも通る、(7) `/ports/kametoku?dir=up` でも `section.port-guide` の中身が方向の指定なしと同じ、を確かめる
- [X] T015 [US1] `make test-php`・`make phpstan`・`make cs-php`・`make lint-php` を通してコミット

**Checkpoint**: US1 だけで公開できる（案内文と説明文で港のページの中身が港ごとに変わる）

## Phase 4: User Story 2 - 港のページから、同じ航路の前後の港へたどれる（P1）

**Goal**: 航路ごとのひとつ前・ひとつ先の港へのリンクを案内文の下に出す（FR-008〜FR-012）
**Independent Test**: `/ports/kametoku` に下り・上りの前後の港のリンクがあり、`/ports/naze` の下りは 2 行、`/ports/kagoshima` は「→」側だけ

- [X] T016 [P] [US2] app/src/View/PortNeighbor.php（新規）：`final readonly class PortNeighbor`。`RouteDirectionEnum $direction`・`?Port $previous`・`?Port $next`・`bool $previousHasPage`・`bool $nextHasPage`
- [X] T017 [US2] app/src/Service/PortGuideBuilder.php：`neighbors` を作る（research R7）。`$port` を含む航路ごとに (方向, 前, 次) を作り、(方向, 前の id, 次の id) が同じものは 1 つに。並びは 下り → 上り、同じ方向の中は route id の順。前も次も無いものは作らない。`*HasPage` は `$departurePorts` に含まれるか
- [X] T018 [US2] app/tests/Service/PortGuideBuilderTest.php：(1) 亀徳：下り「前：名瀬 次：和泊」・上り「前：和泊 次：名瀬」、(2) 名瀬：下りが 2 つ（鹿児島〜那覇の「鹿児島／亀徳」と鹿児島〜平土野の「喜界／古仁屋」）、(3) 2 社が同じ寄港順（マルエーとマリックス）でも 1 つにまとまる、(4) 鹿児島：下りは前が null、上りは次が null、(5) 出発港の一覧に無い港は `HasPage` が false、(6) 前と次が同じ港になるデータでも、その港は 1 回だけ（次の側を出さない）
- [X] T019 [US2] app/templates/status/_port_guide.html.twig：`p` の下に `<ul class="port-neighbors list-unstyled mb-0">` を contracts/port-page.md の形で足す。`li` は「下り：」「上り：」で始め、前は `← <呼び名>`、次は `<呼び名> →`、間は「｜」。片方が無ければその側と「｜」を出さない。`HasPage` が false ならリンクにせず文字だけ。neighbors が空なら `ul` を出さない
- [X] T020 [US2] app/tests/Controller/StatusControllerTest.php：(1) 港のページの `ul.port-neighbors a` の href が正しい港のページで、文字が呼び名、(2) 始発の港で「←」側が無い、(3) 全港のリンク（`nav.port-links`）が今のまま残る、を確かめる
- [X] T021 [US2] `make test-php`・`make phpstan`・`make cs-php` を通してコミット

**Checkpoint**: 港のページどうしが航路の前後でつながる

## Phase 5: User Story 3 - 検索エンジンがパンくずとサイト名を機械で読める（P2）

**Goal**: 港の一覧・港のページ・会社ページに画面のパンくずと BreadcrumbList、トップに WebSite の JSON-LD（FR-013〜FR-020）
**Independent Test**: contracts/structured-data.md の表のとおりに `application/ld+json` が出て、画面のパンくずと一致し、404 には無い

- [X] T022 [P] [US3] app/src/View/Breadcrumb.php（新規）：`final readonly class Breadcrumb`。`string $name`・`string $url`・`bool $current`
- [X] T023 [US3] app/src/Controller/StatusController.php：パンくずを作る private メソッド（`breadcrumbs(array $items): list<Breadcrumb>` など。URL は `generateUrl(..., UrlGeneratorInterface::ABSOLUTE_URL)`）を足し、`/ports` は「ホーム › 港別」、港のページは「ホーム › 港別 › <displayName>」（最後の URL は港のページ。`dir` などのクエリは付けない）、会社ページは「ホーム › <会社名>」を `breadcrumbs` として渡す。トップと 404 には渡さない
- [X] T024 [P] [US3] app/templates/_breadcrumbs.html.twig（新規）：contracts/port-page.md の `nav.breadcrumbs`。`current` の段はリンクにせず `aria-current="page"`。2 段目以降の前に「› 」
- [X] T025 [US3] app/templates/base.html.twig：(1) `<link rel="canonical">` のあとに、`breadcrumbs` が定義されていて空でなければ BreadcrumbList の `<script type="application/ld+json">` を出す（`json_encode` のフラグは contracts/structured-data.md。`position` は 1 から）、(2) その下に `{% block structured_data %}{% endblock %}`、(3) `site_freshness` ブロックのあと・`body` ブロックの前で `breadcrumbs` があれば `_breadcrumbs.html.twig` を include
- [X] T026 [US3] app/templates/status/index.html.twig：`structured_data` ブロックで WebSite の JSON-LD（`name` は `site_name`、`alternateName` は `og_site_name`、`url` は `url('app_status_index')`）を `json_encode` で出す
- [X] T027 [US3] app/tests/Controller/StatusControllerTest.php：`<script type="application/ld+json">` を全部取り出して `json_decode` するヘルパーを足し、(1) `/ports`・港のページ（`?dir=up` つきも）・会社ページの BreadcrumbList の `name`・`item` が画面の `nav.breadcrumbs` の文字・リンクと一致し、最後の `item` が canonical と同じ、(2) トップは WebSite だけで BreadcrumbList と `nav.breadcrumbs` が無い、(3) `/ports/xxx` の 404 に `application/ld+json` が無い、(4) 会社名に `</script>&` を入れても JSON が壊れず（`json_decode` できる）、`</script>` がそのまま出ない、を確かめる
- [X] T028 [US3] `make test-php`・`make phpstan`・`make cs-php`・`make lint-php` を通してコミット

**Checkpoint**: すべてのページの構造化データがそろう

## Phase 6: Polish

- [ ] T029 [P] CLAUDE.md：「重要な設計決定」に 1 行足す：港のページの案内文・前後の港は航路・寄港地・港のデータから作る（`PortGuideBuilder`。手で書いた文は持たない）、パンくずは Controller の `breadcrumbs` から画面と JSON-LD の両方を出す（specs/22-port-search-ranking）
- [ ] T030 quickstart.md の「ローカルで確かめる」を実行する。開発者ツールで 375×667（iPhone SE）にして、`/ports/kagoshima`（案内文がいちばん長い）と `/ports/naze`（前後の港が 4 行でいちばん多い）の両方で、案内文の `p` が 6 行以内で、`nav.date-nav` がスクロールしないで見えること（SC-007）。見えないなら、前後の港の `ul` を 1 方向 1 行に詰めるか、行き先・乗り場の文を短くする
- [ ] T031 `grep -rn "運行" app/templates` で、増えたのが説明文の「運航（運行）」だけであることを確かめる（SC-006）
- [ ] T032 `make test-php`・`make phpstan`・`make cs-php`・`make lint-php`・`make verify-prod` を通してコミット

公開後の確認（リッチリザルト テスト・URL 検査・6 週間後の比較）は quickstart.md の「公開後に確かめる」「効果の比べ方」で行う（このタスクの外）。

## Dependencies & Execution Order

- Foundational（Phase 2）が全ストーリーの前提。T001 → T002 → T003、T004・T005 は T002 と並べてよい、T006 は T004・T005 のあと
- US1（Phase 3）は Phase 2 のあと。T008・T011 は並べてよい。T009 → T010、T012 は T009 のあと、T013 は T011・T012 のあと
- US2（Phase 4）は US1 のあと（`PortGuideBuilder` と `_port_guide.html.twig` に足すため）
- US3（Phase 5）は Phase 2 のあとなら US1・US2 と別に進められる（触るのは base・index・Controller の別の場所）。Controller（T012 と T023）は同じファイルなので、同時に進めるときは片方ずつ
- Polish は全ストーリーのあと

## Parallel Example

```text
Phase 2: T001（ActiveRoute）・T004（マイグレーション）・T005（AppFixtures）
US1:     T008（PortGuide）・T011（_port_guide.html.twig）
US3:     T022（Breadcrumb）・T024（_breadcrumbs.html.twig）
```

## Implementation Strategy

1. Phase 2 → US1 で MVP（港の案内文と説明文）。ここで止めても公開できる
2. US2 で港どうしをつなぐ
3. US3 で構造化データ
4. Polish で 375px・「運行」・全チェック
