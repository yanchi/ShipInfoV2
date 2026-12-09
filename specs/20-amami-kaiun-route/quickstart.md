# Quickstart: 奄美海運の運航状況の確かめ方

```bash
make up
make migrate
make check-schema
make scraper-run
```

## スクレイパー

```bash
make shell-scraper
python -m scraper.main --once   # 全社（make scraper-run と同じ）。ログに company=奄美海運 の parsed / parsed_departures が出る
```

DB で確かめる（`make up-tools` の phpMyAdmin か mysql）：

```sql
SELECT fc.name, r.name, p.name, d.departure_date, d.ship_name, d.status, d.status_detail
FROM departure_statuses d
JOIN routes r ON r.id = d.route_id
JOIN ferry_companies fc ON fc.id = r.ferry_company_id
JOIN ports p ON p.id = d.port_id
WHERE fc.scraper_class = 'AmamiKaiun'
ORDER BY d.departure_date, r.id, p.id;
```

1. 喜界・古仁屋・平土野・名瀬・鹿児島の行があり、便が無い日は ship_name が空の no_service
2. 公式 `/amami/` で欠航・条件付の船の便が、同じ状態になっている（港の名前つきの条件付は、その港の行だけ delayed）
3. マルエーの行（`scraper_class = 'MarueFerry'`）に、フェリーあまみ・フェリーきかいの船名が無い
4. マルエーの no_service の行で、マリックスが運航する日は `operated_by_company_id` がマリックスのまま

保存したページでのテスト（ネットにつながない）は `make test-scraper`。`tests/test_amami_kaiun.py` が `tests/fixtures/` に置いた2026-11-24 のページ（[samples/](samples/) と同じもの）を読む。

## Web

1. http://localhost:8080/ports/kikai → h1「喜界島（湾港）発の運航状況」。「下り（平土野行き）」「上り（鹿児島行き）」の喜界の行が出る
2. http://localhost:8080/ports/naze → 「下り（那覇行き）」「下り（平土野行き）」「上り（鹿児島行き）」の3つ。上りの名瀬の行にマルエー（またはマリックス）と奄美海運の便が時刻順に並ぶ
3. http://localhost:8080/ports/kagoshima → 「下り（那覇行き）」「下り（平土野行き）」。奄美海運の便に「乗り場：鹿児島本港北埠頭」が出て、マルエーの便には出ない
4. http://localhost:8080/ports?dir=down → 下りの2つの区切りだけ
5. トップに奄美海運のカード。奄美海運の会社ページに船の名前と「マルエーフェリーのグループ会社」（リンク）
6. マルエーフェリーの会社ページに奄美海運の便が無い
7. http://localhost:8080/sitemap.xml に `/ports/kikai`・`/ports/koniya`・`/ports/hetono` と奄美海運の会社ページ
8. ブラウザの開発者ツールで、`/ports/naze` の行の id が重なっていない

## 通知メール

```bash
make notify-dry-run
```

奄美海運の便に変更があれば、会社名「奄美海運」・方向「下り（平土野行き）」などで出る。マルエーの方向は「下り（那覇行き）」のまま。

## 知名に寄るようになったら

寄港地は手で足す（新しいマイグレーション）：

1. `ports` に知名（slug `china`・display_name「沖永良部島（知名港）」）
2. 奄美海運の `route_stops` に知名（寄港順・day_offset は公式の時刻表）。知名折り返しで上りの寄港地が変わるなら航路の形も見直す
3. `port_company_codes` に知名（81）
