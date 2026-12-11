# Contract: 港のページの案内文・前後の港・パンくず（画面）

テストはこの形を確かめる（クラス名・aria-label を手がかりにする）。

## 置き場所（港のページ）

```text
<header class="site-header">…</header>
<p class="site-freshness">…</p>
<nav class="breadcrumbs" aria-label="パンくず">…</nav>      ← 新規（港の一覧・会社ページにも）
<div class="container">
  <h1>徳之島（亀徳港）発の運航状況</h1>
  <section class="port-guide">…</section>                  ← 新規（港のページだけ）
  <nav class="date-nav">…</nav>
  <nav class="port-links">…</nav>                          ← 今のまま（全港のリンク）
  <form class="port-filter">…</form>
  …便の一覧…
```

## 案内文 `section.port-guide`

```html
<section class="port-guide small mb-2" aria-label="港の案内">
  <p class="mb-1">
    徳之島（亀徳港）からは、下りは沖永良部島・与論島・沖縄、上りは奄美大島・鹿児島へフェリーが出ています（マルエーフェリー・マリックスライン）。亀徳新港とも呼ばれます。
  </p>
  <ul class="port-neighbors list-unstyled mb-0">
    <li>下り：<a href="/ports/naze">← 奄美大島（名瀬港）</a>｜<a href="/ports/wadomari">沖永良部島（和泊港） →</a></li>
    <li>上り：<a href="/ports/wadomari">← 沖永良部島（和泊港）</a>｜<a href="/ports/naze">奄美大島（名瀬港） →</a></li>
  </ul>
</section>
```

文の決まり：

| 部分 | 出すとき | 形 |
|---|---|---|
| 行き先 | 行き先がある方向だけ | 「<呼び名>からは、下りは<島…>、上りは<島…>へフェリーが出ています」。片方だけなら「<呼び名>からは<島…>へ…」。島は「・」でつなぐ |
| 会社 | いつも | 文の最後に「（<会社>・<会社>）」。1 社なら「（奄美海運）」 |
| 乗り場 | 乗り場のデータが 1 つ以上 | 「乗り場は<乗り場>（<会社…>）、<乗り場>（<会社…>）です。」。乗り場が 1 つで寄る会社すべてならば「乗り場は<乗り場>です。」 |
| 別名 | 絞ったあとの別名が 1 つ以上 | 「<別名>・<別名>とも呼ばれます。」 |
| 前後の港 | PortNeighbor が 1 つ以上 | `ul.port-neighbors` の 1 行ずつ。その港が終点の航路は行ごと出さない。始発の航路は「←」側を出さない。港のページが無い港はリンクにせず文字だけ |

- 「運行」は書かない。「運航」も案内文には入れない（タイトル・見出しにあるので重ねない）
- 375px の幅で `p` が 6 行以内（鹿児島が最長：行き先 2 方向・乗り場 2 つ）

鹿児島の例：

> 鹿児島からは喜界島・奄美大島・徳之島・沖永良部島・与論島・沖縄へフェリーが出ています（マルエーフェリー・マリックスライン・奄美海運）。乗り場は鹿児島新港（マルエーフェリー・マリックスライン）、鹿児島本港北埠頭（奄美海運）です。

（鹿児島は始発だけで上りの行き先は無い。「下りは」を付けない）

## 画面のパンくず `nav.breadcrumbs`

```html
<nav class="breadcrumbs container small text-muted mt-1" aria-label="パンくず">
  <ol class="list-unstyled d-flex flex-wrap column-gap-1 mb-0">
    <li><a href="https://ship.isl-mentor.com/">ホーム</a></li>
    <li>› <a href="https://ship.isl-mentor.com/ports">港別</a></li>
    <li aria-current="page">› 徳之島（亀徳港）</li>
  </ol>
</nav>
```

- トップには出さない
- 「港別」の URL にはクエリを付けない（FR-014）
- 方向の指定つきの港のページ（`/ports/kametoku?dir=up`）でも同じ
