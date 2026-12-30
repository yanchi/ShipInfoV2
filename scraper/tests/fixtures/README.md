# 公式運航告知の回帰テスト台帳

実際の公式告知を保存し、現在時刻を固定し、便検索は保存済みの公式HTMLの時刻・船・会社の行を差し替えて再生する。
新しい書式や障害を見つけたら、修正の前に該当の一覧・詳細ページの必要なHTMLと取得日・URLを保存する。
入力を加工した派生ケースは実例と区別する。期待値は公式告知と時刻表から独立して指定し、スクレイパーの出力を写さない。

| 船社・実際の告知 | 期待値・回帰テスト |
| --- | --- |
| マルエー 2026-12-24：あけぼの通常下り・翌日上り欠航・当夜直行臨時便、波之上下り欠航 | `test_20261224_slash_announcements_and_named_extra`：同じ船の別方向を欠航にしない、臨時便の5港不寄港は定期便に伝播しない、翌日港にも欠航。 |
| マルエー 2026-12-20・21：条件付と確定抜港が混在 | `kagoshima_20261220.html` と `ship_detail_akebono_20261220*.html`。翌日便は同じ船・方向・始発日と本文を照合する。 |
| 奄美海運 2026-11-24：複数便で共通の欠航・港名つき条件付 | `test_departures_match_contract`：別便・別港を誤って欠航にせず、翌日寄港・便なしを区別。 |
| 奄美海運 2026-12-24：きかい12/25下り・12/26上り共に欠航、あまみ喜界折り返し | `test_20261224_mixed_turnback_and_cancelled_voyages`：両方向の全出港港、翌日寄港、既存行訂正、他船の折り返し・抜港を同時検証。 |
| 奄美海運 2026-12-30：見出し【欠航】のあまみ12/31下り・1/1上り、きかい1/1下り・1/2上り、あまみ1/2喜界折り返し臨時便 | `test_20261230_new_year_cancellations_and_turnaround_extra`：欠航の便の全港、告知に無い今日のきかいを欠航にしない、臨時便の往路・復路の2行。 |
| マリックス 2026-12-24：下り経路変更・条件付・3港抜港、同日上り通常 | `test_20261224_actual_route_change_and_normal_upstream`：出港港別・翌日日付・終点到着時刻・別方向。 |
| マリックス 2026-09-06/07：臨時便、定期便欠航 | `test_run_writes_route_level_and_extra_rows_for_0907` と `test_extra_voyage_does_not_change_regular_voyage_rows`：定期便と臨時便を区別する。 |

## 2026-12-24 追加取得

- 奄美海運 https://www.aline-ferry.com/amami/ （船ブロック抜粋）、https://www.aline-ferry.com/status/route-amami/ferry-kikai/29550/ 、https://www.aline-ferry.com/status/route-amami/ferry-amami/29837/ （運航告知部分のみ）。
- マリックス https://marixline.com/service/ 、https://marixline.com/service/downstream20261224/ 、https://marixline.com/service/upstream20261224/ （一覧ブロック・見出し・寄港地部分のみ）。

## 新規・変更時の確認表

- 通常・条件付・欠航・抜港・臨時便・便なし・不明を混同しない。
- 複数便に共通する状態と個々の状態、区切り・全角半角・改行の差、条件や可能性と確定の区別を検証する。
- 船・会社・方向・始発日・寄港日を固定し、翌日/年越しを含め、対象便の全港と対象外の便を確認する。
- 実際に保存済みの古い行があれば再実行して上書きを確認。抜港は時刻なしの出力契約、臨時便の非寄港は不要な行を生成しない契約を維持する。
- CI の全社テストを必須とし、デプロイ後は実際の最新の公式ページと港別表示を照合する。未知の将来の告知書式まで網羅済みとはみなさない。

## 2026-12-25 追加取得

- マルエー https://www.aline-ferry.com/kagoshima/ と https://www.aline-ferry.com/status/route-kagoshima/ferry-naminoue/29900/ ：方向なしの始発港・時刻つき欠航参照、表形式の名瀬折り返し臨時便。25日下り・27日上りの欠航と27日往復の臨時便、他船・非寄港港・既存の誤った行の訂正を検証。

## 2026-12-30 追加取得

- 奄美海運 https://www.aline-ferry.com/amami/ 、https://www.aline-ferry.com/status/route-amami/ferry-amami/29552/ 、https://www.aline-ferry.com/status/route-amami/ferry-kikai/29550/ （12/30 12:20 ごろ）。
  この環境から公式の HTML を直接取れなかったため、ブラウザで読んだ文面と段落の区切りを、12/24 に保存した同じ作りの HTML に当てはめて作った（文面は公式のまま、タグ・空白は再構成）。
