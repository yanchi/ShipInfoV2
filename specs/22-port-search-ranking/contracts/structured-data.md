# Contract: 構造化データ（JSON-LD）

`<head>` の中、`<link rel="canonical">` のあとに `<script type="application/ld+json">` で出す。JSON は `json_encode`（`JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP`）で作る。

## ページごと

| ページ | BreadcrumbList | WebSite |
|---|---|---|
| トップ `/` | なし | あり |
| 港の一覧 `/ports` | ホーム › 港別 | なし |
| 港のページ `/ports/{slug}` | ホーム › 港別 › <呼び名> | なし |
| 会社ページ `/company/{id}` | ホーム › <会社名> | なし |
| 404・エラー | なし | なし |
| robots.txt・sitemap.xml | 関係なし | 関係なし |

## BreadcrumbList（港のページの例）

```json
{
  "@context": "https://schema.org",
  "@type": "BreadcrumbList",
  "itemListElement": [
    {"@type": "ListItem", "position": 1, "name": "ホーム", "item": "https://ship.isl-mentor.com/"},
    {"@type": "ListItem", "position": 2, "name": "港別", "item": "https://ship.isl-mentor.com/ports"},
    {"@type": "ListItem", "position": 3, "name": "徳之島（亀徳港）", "item": "https://ship.isl-mentor.com/ports/kametoku"}
  ]
}
```

- `name`・`item` は画面のパンくず（`nav.breadcrumbs`）と同じ並び・同じ文字・同じ URL
- 最後の `item` は canonical と同じ URL（クエリ無し）

## WebSite（トップ）

```json
{
  "@context": "https://schema.org",
  "@type": "WebSite",
  "name": "鹿児島〜沖縄・奄美大島 フェリー運航情報",
  "alternateName": "鹿児島〜沖縄フェリー運航情報サービス",
  "url": "https://ship.isl-mentor.com/"
}
```

- `name` は twig.yaml の `site_name`（ヘッダー）、`alternateName` は `og_site_name`（og:site_name）
- `potentialAction`（サイト内検索）は入れない。Organization も入れない（FR-017）

## 確かめ方

- 自動：WebTestCase で `<script type="application/ld+json">` を取り出して `json_decode` し、上の形と画面のパンくずに一致することを確かめる
- 手動（公開後）：Google のリッチリザルト テストと Search Console の「パンくずリスト」レポートでエラー 0 件（quickstart.md）
