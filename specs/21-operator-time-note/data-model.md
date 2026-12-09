# Data Model: 他社運航の「運航予定」に時刻が無い理由を出す

DB の変更はない（マイグレーションなし）。表示用の値オブジェクトだけを変える。

## PortBoardEntry（`app/src/View/PortBoardEntry.php`）

| フィールド | 型 | 既定 | 意味 |
|------------|----|------|------|
| `timePending`（追加） | bool | false | 他社運航の目印だけから作った明日以降の「運航予定」の行で、出港時刻がまだ発表されていない |

### 値を決めるルール（`PortBoardBuilder::entries()`）

| 合成ルール | state | timePending |
|------------|-------|-------------|
| 2（便がある行） | Status / Scheduled | false |
| 3（他社運航の目印）・今日以前 | NoInfo | false |
| 3（他社運航の目印）・明日以降 | Scheduled | **true** |
| 4（便なし） | NoService | false |
| 5（行なし） | NoInfo | false |
