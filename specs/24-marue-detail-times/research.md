# Research: マルエーの詳細ページの変更後の時刻を出す

## R1. どの便に当てるか

- **Decision**: 23 の告知の便（h4 の便が1つ・本文にほかの便が無い）と、行の便（`_departure_date(route_id, row.arrival_at)`・航路の方向）が同じときだけ。今の便・先の便とも
- **Rationale**: 本文の時刻の行には便が書いていない（「12月21日(月)本部港 …」）。告知が1便だけのときしか、どの便の時刻か言い切れない
- **Alternatives considered**: 本文の時刻の行の日付から便を推定する → 隣の便と日付が重なる（下りの着日と上りの出港日が同じ）

## R2. 書き込む時刻だけを変える

- **Decision**: レコードの `scheduled_departure_at`・`scheduled_arrival_at` だけを差し替える。今の便の決定（`_current_voyage`）・行の照合・`_voyage_departed` は便検索の行（SearchRow）のまま
- **Rationale**: 便は着日時で見分けている（`_recorded_voyages`・`_recorded_voyage` は ±24 時間、`_departure_date`・`_has_regular_voyage` は着の日付）。書き込みの出港時刻は base の凍結（出港済みの判定）にも使われ、遅延で後ろにずれた便はまだ更新される（base ルール4の想定どおり）
- **Alternatives considered**: 新しい列（変更後の時刻）を足す → マイグレーションと Web の変更が要る。同じ日の変更なら既存の列で足りる

## R3. 日付をまたぐ時刻

- **Decision**: 本文の時刻の日付が、便検索のその時刻の日付と違えば使わない（`detail_time_date_mismatch` の警告）
- **Rationale**: 着の日付が変わると、DB の着日時から求める始発港の出港日が1日ずれ、便の行と合わなくなる。出港の日付が変わると、行のキー（departure_date）と時刻の日付が食い違う

## R4. 本文の時刻の行の読み方

- **Decision**: 本文を行ごとに見て `^M月D日(曜) 港名 [/]HH:MM(入港|出港)[/HH:MM(出港)]` を読む。港名は PortResolver で引き、航路の寄港地でない港・2回出てくる港は捨てる
- **Rationale**: 2026-10-05・12-19・12-21 の告知で同じ形。始発港は「/18:00(出港)」と頭に「/」が付く
