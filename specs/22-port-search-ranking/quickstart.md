# Quickstart: 港のページを地名の検索で上に出す

## ローカルで確かめる

```bash
make up
make migrate
make test-php
```

1. `http://localhost:8080/ports/kagoshima` を開く
   - 見出しの下に案内文があり、行き先（喜界島〜沖縄）・3 社・乗り場 2 つ（鹿児島新港／鹿児島本港北埠頭）が出ている
   - 便の行に「乗り場：鹿児島新港」（マルエー・マリックス）・「乗り場：鹿児島本港北埠頭」（奄美海運）が出ている
   - 上り側の前後の港は無く、下りの「次」だけが出ている
2. `/ports/naze` を開く：下りの前後の港が 2 行（鹿児島〜那覇・鹿児島〜平土野）出ている。「名瀬港とも呼ばれます」は出ない（呼び名に入っている）
3. `/ports/kametoku` を開く：「亀徳新港とも呼ばれます」が出る
4. `/ports/hetono` を開く：会社が奄美海運だけで「（奄美海運）」になっている
5. 開発者ツールで 375×667 にし、`/ports/kagoshima` と `/ports/naze` の両方で、案内文が 6 行以内で、日付ボタンが最初の画面に見えている
6. 各ページのソースで `application/ld+json` を確かめる（contracts/structured-data.md の表）
7. `/ports/xxx` が 404 で、`application/ld+json` が無い

## 公開後に確かめる

1. [リッチリザルト テスト](https://search.google.com/test/rich-results) に、トップ・`/ports`・`/ports/kagoshima`・`/company/1` の URL を入れ、エラー 0 件・パンくずが読み取れていること
2. Search Console の URL 検査で `/ports/naze`・`/ports/kagoshima` の「インデックス登録をリクエスト」を押す（名瀬・鹿児島を優先。spec の SC-004）
3. 数日後、Search Console の「拡張 → パンくずリスト」に有効なアイテムが出ていること

## 効果の比べ方（公開から 6 週間後）

Search Console（`https://ship.isl-mentor.com/` の URL プレフィックスのプロパティ）→ 検索パフォーマンス → 日付「比較」で「公開 6 週間後からの 28 日間」と「公開前の 28 日間」を並べる。平均 CTR・平均掲載順位もオンにする。

| 見るもの | 目安 |
|---|---|
| spec の概要の表の地名クエリ 9 件の平均掲載順位 | 5 件以上で上がる（SC-003。公開前の 3 か月の値と比べる） |
| ページのタブ：`/ports/naze`・`/ports/kagoshima` の平均掲載順位 | 9.8 位・8.5 位 → 6 位以内（SC-004） |
| ページのフィルタ「URL に `/ports/` を含む」のクリック数 | 公開前の 28 日間より 30% 以上増（SC-005） |

年末年始・荒天で表示回数が大きく動くので、表示回数より順位とクリック率を主に見る。
