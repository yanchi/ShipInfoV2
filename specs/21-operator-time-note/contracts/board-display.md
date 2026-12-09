# Contract: 港ボードの便の1件分（`status/_port_entry.html.twig`）

## timePending が true の行

- 1段目：`○ 運航予定` のバッジと、`<span class="time-pending small text-muted">時刻は〈会社名〉の発表後（前日ごろ）</span>`
- 出港時刻（「HH:MM発」）・着時刻は出さない（値も無い）
- 2段目：今までどおり会社名（船名は無い）。確認時刻は今までのルールのまま

## timePending が false の行

- 今までと同じ。`.time-pending` は出ない

## 出る画面

- `_port_entry.html.twig` を使う全部（トップ・港のページ `/ports`・`/ports/{slug}`・会社のページ）。トップは今日の便だけなので、実際には出ない
