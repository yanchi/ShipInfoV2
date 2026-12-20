# Quickstart: 先の便の抜港を確かめる

1. `make test-scraper`（`tests/test_marue_ferry.py` の 23-marue-future-voyage-skip のテストが通る）
2. 本番のときと同じ状況（詳細ページの h4 が 1 便だけで「…港には寄港いたしません」がある先の便）では、
   `departure_statuses` のその港の行が `skipped`、`status_detail` に抜港の文が入る
3. デプロイ後は、港のページ（例：`/ports/kametoku`）でその便が「抜港」と出ることを見る
