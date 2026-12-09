# Research: 他社運航の「運航予定」に時刻が無い理由を出す

## R1. 一言を出す行をどう見分けるか

- **Decision**: `PortBoardEntry` に `bool $timePending`（既定 false）を足し、`PortBoardBuilder` のルール3で、状態が「運航予定」（明日以降）のときだけ true にする。テンプレートはこのフラグだけを見る
- **Rationale**: 「他社運航の目印から作った行」はビルダーしか知らない。テンプレートで「運航予定かつ時刻なし」から推し量ると、将来、自社の便で時刻が取れない行ができたときに間違った会社名で一言を出してしまう
- **Alternatives considered**:
  - テンプレートで `state == scheduled and departureAt is null` を見る → 上の理由で却下
  - スクレイパーで推測の時刻を書く（案C） → spec で却下（ダイヤ変更の日に間違う）

## R2. 今日の行（情報なし）は

- **Decision**: 出さない（`timePending` は false のまま）
- **Rationale**: spec の Edge Cases。今日はもう「前日ごろ」を過ぎていて、時刻が後から出るとは言えない

## R3. 一言を出す場所と見た目

- **Decision**: 1段目（出港時刻・状態のバッジの並び）の、出港時刻の代わりの位置に `small text-muted` で出す。1段目は `d-flex flex-wrap` なので、375px でははみ出さずに次の行に折り返す
- **Rationale**: ほかの行は1段目の先頭に「05:50発」があり、利用者はそこを見る。同じ位置に理由があれば、空欄が不具合でないとすぐ分かる（FR-004）
- **Alternatives considered**: 2段目（船名／会社名の段）に足す → 時刻の欄から離れていて、空欄の理由として読まれにくい

## R4. 文言

- **Decision**: 「時刻は{{ entry.companyName }}の発表後（前日ごろ）」。会社名はその行の会社名（今はマリックスライン）
- **Rationale**: spec の Assumptions。本番では、マリックスの行は出発の前日（14時台など）に作られている
