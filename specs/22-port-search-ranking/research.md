# Research: 港のページを地名の検索で上に出す

## R1. 案内文・前後の港の元になるデータの読み方

- **Decision**: `RouteStopRepository` に `findActiveRoutes()` を足す。有効な航路・有効な会社の、direction のある航路ごとに「方向・会社・寄港順の港・乗り場」を返す。今の `findBoardStops()` も中でこれを使う形に直し、クエリは 1 本にまとめる
- **Rationale**: `findBoardStops()` は (方向, 終点) でまとめたあとの形で、航路ごとの寄港順（前後の港）と会社が消えている。同じ条件（有効な航路・有効な会社・direction あり）のクエリを 2 本持つと、片方だけ直す負債になる
- **Alternatives considered**:
  - `findBoardStops()` の戻り値に会社・寄港順を足す → 港ボードの呼び出し元（トップ・港の一覧・会社ページ・通知）すべての型が変わる。影響が大きい
  - 港のページ用に別のクエリを書く → 条件の二重管理になる

## R2. 案内文の組み立て場所

- **Decision**: `App\Service\PortGuideBuilder` を足す。`findActiveRoutes()` の結果と表示する港から `App\View\PortGuide`（読み取り専用）を作る。文の組み立て（「〜からは〜へフェリーが出ています」）は Twig の `status/_port_guide.html.twig` で行い、PortGuide は材料（行き先・会社・乗り場・別名・前後の港）だけを持つ
- **Rationale**: 今の港ボード（`PortBoardBuilder` → `PortBoard`）・異常の要約（`PortAlertSummaryBuilder`）と同じ形。材料と文を分けると、材料は単体テスト、文は WebTestCase で確かめられる
- **Alternatives considered**: Twig の中で航路を回して組み立てる → 重なりの取り除き（FR-011）・別名の絞り込み（FR-003）が Twig では読みにくく、テストもしにくい

## R3. 「その港から行ける港」

- **Decision**: 方向ごとに、その港を含む航路それぞれで、その港より寄港順があとの港（終点を含む）を取り、`RouteStopRepository::mergeSequences()` で寄港順を崩さずに 1 本につなぐ。上り・下りで分けて出す
- **Rationale**: 港ボードの区切りと同じつなぎ方を使えば、名瀬の下り（鹿児島〜那覇と鹿児島〜平土野）も「亀徳・和泊・与論・本部・那覇・古仁屋・平土野」のように順序が崩れない
- **案内文での見せ方**: 行き先が多い港（鹿児島の下りは 9 港）でも 6 行以内（FR-007）に収めるため、行き先は港の名前ではなく**港の呼び名から島の名前だけを取った短い名前**にまとめる（例：「奄美大島・徳之島・沖永良部島・与論島・沖縄・喜界島」）。同じ島の港（名瀬と古仁屋、亀徳と平土野、本部と那覇）は 1 回にする。島の名前は `displayName` の「（」より前（無ければ `name`）
  - 鹿児島の下り → 喜界島・奄美大島・徳之島・沖永良部島・与論島・沖縄
  - 名瀬の上り → 喜界島・鹿児島
- **Alternatives considered**: 港の名前を全部並べる → 鹿児島で 9 港になり長い。検索で使われるのも島の名前のほう

## R4. 寄る会社

- **Decision**: その港を寄港地に持つ航路の会社を、会社 id の順（`FerryCompanyRepository::findActive()` と同じ順＝ヘッダーの「各社」と同じ）で重なりなく並べる
- **Rationale**: spec の Assumptions（今の会社ページ・港ボードと同じ順）

## R5. 乗り場

- **Decision**: 港の乗り場を「乗り場 → 会社の並び」にまとめる。乗り場のデータが無い会社は乗り場の部分に入れない。乗り場が 1 つも無い港は乗り場の文を出さない
  - 鹿児島 → 「鹿児島新港（マルエーフェリー・マリックスライン）」「鹿児島本港北埠頭（奄美海運）」
- **データ**: マイグレーションで、MarueFerry・MarixLine の航路の鹿児島の寄港地に `boarding_place = '鹿児島新港'` を入れる（FR-004a）。`UPDATE route_stops rs JOIN routes r … JOIN ferry_companies fc … JOIN ports p … WHERE fc.scraper_class IN ('MarueFerry','MarixLine') AND p.name = '鹿児島' AND rs.boarding_place IS NULL`。航路が無い DB（テスト）では何も起きない。down は同じ条件で `'鹿児島新港'` の行だけ NULL に戻す
- **Rationale**: 航路・寄港地は `docker/mysql/init/02_seed.sql` と 20261001 のマイグレーションで入っていて、本番にも同じ行がある。スクレイパーは `boarding_place` を読まない（20 の research）ので、スクレイパーのモデルは変えない
- **副作用**: 港ボードの便の行（`_port_entry.html.twig`）にも「乗り場：鹿児島新港」が出る（clarify で了承済み）。`AppFixtures` のマルエー・マリックスの鹿児島にも同じ値を入れ、テストの期待値を直す

## R6. 別名の絞り込み

- **Decision**: 港の別名（`ports.aliases`）のうち、次のどれかの中に文字列として含まれるものは出さない：港の名前・呼び名・その港の乗り場。残ったものを、`aliases` の並び順で出す
  - 鹿児島：鹿児島新港・鹿児島本港・北埠頭は乗り場に含まれ、鹿児島は名前 → 別名の文は出ない（乗り場の文で出る）
  - 名瀬：名瀬港は呼び名「奄美大島（名瀬港）」に含まれる → 出ない（呼び名で出ている）
  - 亀徳：亀徳新港が残る → 「亀徳新港とも呼ばれます」
  - 喜界：喜界港が残る（喜界島・湾港・喜界は呼び名に含まれる）
- **Rationale**: `aliases` はスクレイパーが公式サイトの港名を読み分けるための語でもあり、そのまま並べると重なりが多い。「すでに画面に出ている語は重ねない」という 1 つの決まりにすると、港が増えてもそのまま使える
- **spec との関係**: FR-003 の例の「名瀬港」は呼び名で必ず出るので、別名としては重ねない（FR-003 の「呼び名と同じもの、その一部にすぎないものは入れない」に当たる）

## R7. 前後の港

- **Decision**: その港を含む航路ごとに (方向, 前の港, 次の港) を作り、同じ組は 1 回にする（FR-011）。始発なら前は無し。その港が終点の航路は出さない（鹿児島の上り、那覇・平土野の下り。その方向には出ないので、着く側の前の港だけを出すと紛らわしい。公開後の確認で直した）。前後の港が港のページを持たない（出発港の一覧に無い）ときはリンクにせず呼び名だけ出す（FR-009）。出す順は 下り → 上り、同じ方向の中は航路 id の順。前と次が同じ港になるデータでは次の側を出さない（spec の Edge Cases）
  - 名瀬の下り：鹿児島〜那覇は「前：鹿児島 次：亀徳」、鹿児島〜平土野は「前：喜界 次：古仁屋」→ 2 行
- **見せ方**: 案内文のすぐ下に小さい行で「下り：← 喜界島（湾港）｜徳之島（亀徳港） →」の形
- **Rationale**: 寄港順は航路ごとに違うので、まとめた並び（R3）の隣ではなく航路ごとの隣を使う

## R8. 画面のパンくず

- **Decision**: Controller で `list<App\View\Breadcrumb>`（name・url。最後は url null）を作り、`breadcrumbs` として Twig に渡す。`base.html.twig` が、ヘッダーと最終確認時刻の下・本文の前に `_breadcrumbs.html.twig`（`<nav aria-label="パンくず"><ol>`）を出し、同じ配列から `<head>` の JSON-LD も出す
- **Rationale**: 画面と構造化データを同じ配列から出すので、食い違いようがない（FR-015・FR-018）。URL は `UrlGeneratorInterface::ABSOLUTE_URL` の絶対 URL。canonical（`schemeAndHttpHost ~ pathInfo`）と同じホスト・パスになる
- **見た目**: `small text-muted`、区切りは「›」。375px で 1 行に収まる（最長は「ホーム › 港別 › 沖永良部島（和泊港）」）
- **Alternatives considered**: 子テンプレートで Twig の配列を組む → 子テンプレートの `set` は親テンプレートの `<head>` から確実には見えない。ブロックで JSON を書く → 画面とずれやすい

## R9. JSON-LD の書き方

- **Decision**: `<script type="application/ld+json">` に Twig の `json_encode` で出す。フラグは `JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP`（`</script>` や `&` が入っても壊れない）。手で JSON 文字列を書かない
- パンくず：`{"@context":"https://schema.org","@type":"BreadcrumbList","itemListElement":[{"@type":"ListItem","position":1,"name":"ホーム","item":"https://…/"}, …]}`。最後の要素にも `item` を入れる（canonical と同じ URL。Google は最後の要素の item を省略してよいが、入れてもよい）
- サイト：トップだけ `{"@context":"https://schema.org","@type":"WebSite","name":"<site_name>","alternateName":"<og_site_name>","url":"https://…/"}`
- **サイト名**: 画面のヘッダー（`site_name`「鹿児島〜沖縄・奄美大島 フェリー運航情報」）と og:site_name（`og_site_name`「鹿児島〜沖縄フェリー運航情報サービス」）は今の時点で違う文字になっている（V1 から引き継いだもの）。`name` はヘッダーの `site_name`、`alternateName` に `og_site_name` を入れる。どちらも画面・`<head>` に出ている文字なので FR-018 に反しない。spec の FR-016 をこの形に直す
- **Alternatives considered**: og:site_name を `site_name` に揃える → 7-v1-branding の決まり（V1 の文言を引き継ぐ）を変えることになり、この機能の範囲を超える

## R10. 構造化データを出さないページ

- **Decision**: エラーページ（404 など）は `breadcrumbs` を渡さないので出ない。`base.html.twig` は `breadcrumbs` が定義されていて空でないときだけ出す。WebSite はトップのテンプレートだけが出す（ブロック `structured_data`）
- **Rationale**: FR-020

## R11. テスト

- `RouteStopRepositoryTest`：`findActiveRoutes()`（無効な航路・無効な会社・direction null を除く、寄港順、乗り場）と、`findBoardStops()` が変わらないこと（今のテストがそのまま通る）
- `PortGuideBuilderTest`（新規）：行き先（方向ごと・島の名前でまとめる）、会社の順、乗り場のまとめ、別名の絞り込み、前後の港（重なり・始発・終点・ページの無い港）、1 社だけの港
- `StatusControllerTest`：港のページの案内文・前後の港のリンク・パンくず（画面と JSON-LD が同じ）、港の一覧・会社ページのパンくず、トップの WebSite、404 に JSON-LD が無いこと、乗り場「鹿児島新港」が便の行に出ること、「運行」が増えていないこと
- 構造化データのテスト（Google のリッチリザルト テスト）は自動にできないので、quickstart の手順で公開後に確かめる
