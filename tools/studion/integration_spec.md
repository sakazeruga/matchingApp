# 雨雲はれる × スタディオン 連携仕様（雨雲はれる側の案）

版：2026-10-23 たたき台。スタディオン側の慣習に合わせて、名前や形は変えてかまいません。

## 0. 全体の形

- 恋愛の問題は、スタディオンの「雨雲はれる」専用の組織（ノルン）の限定ダンジョンに入れる。
- 会員が課金したら、雨雲はれるのサーバーが、組織の名簿に学習者を作る。解約で停止、退会で削除。
- 会員は、スタディオンのアプリで組織にログインし、組織への参加（同意）まで済ませる。
- 回答の記録（選んだ選択肢の番号）を、雨雲はれるが定期的に取りに行く。
- OK／惜しい／NG の判定と、8つの力のメーターは、雨雲はれるが自分の問題データと照らして計算する。
- 自由入力の問題と、はれるとの会話は、雨雲はれる側に残す。スタディオンに自由入力の本文は送らない。
- 組織の管理者IDは、雨雲はれるの運営だけが持つ。

## 1. 問題データ

### 1-1. 雨雲はれるの元データ（マスター）

雨雲はれるが持つ、問題の元の形。スタディオンに送る形より項目が多い。見本は `cases_sample.json`。

| 項目 | 内容 |
|---|---|
| caseId | 問題番号。`<力>-<2桁>`、変化形は `-v<2桁>` を付ける（例 `listen-01`、`listen-01-v03`）。一度決めたら変えない |
| power | 8つの力：listen, chat, joy-sorrow, amae, emotion, playful, lose, freedom |
| stage | 関係ステージ：meet（出会ってすぐ）, close（仲良くなってから）, dating（交際中のロールプレイ） |
| level | beginner, intermediate（選択式。advanced の自由入力は雨雲はれる側だけで扱う） |
| scene | 場面の説明（1〜2行） |
| haruruLines | はれるのセリフ（配列） |
| choices | 4つ。各 `text`、`grade`（ok／near／ng）、`reaction`（はれるの反応） |
| reflection | ふりかえり。`ok` と `ng` の2つ（`near` は任意） |
| sources | 関係する理論・研究（設計書の表1〜3の名前） |
| status | draft, reviewed, published。published だけをスタディオンに入れる |

決まり：
- 選択肢は4つ。OK を1つ、惜しいを1つ、NG を2つ（NG の2つは別の言い方にする）。
- 4つとも違う文。各120字以内。
- 「不正解」という言葉を使わない。男女を決めつけない。一人称を使わない文にそろえる。
- 出典を確かめていない数字を入れない。

### 1-2. スタディオンに入れる形（1問）

スタディオンの既存の項目に、任意項目を3つ足す。

```json
{
  "text": "（場面）お茶をしながら。\nはれる「この前ね、友だちと長崎に行ってきたの！坂道がすごくて、もう足がパンパン…」",
  "choices": ["坂、そんなにすごかったの？どこが一番大変だった？", "いいね！長崎ならちゃんぽん食べた？", "長崎いいよね。去年ヨーロッパ10か国回ったよ", "へー。ところで今度の休みは何してる？"],
  "correctIndex": 0,
  "rating": 3,
  "timeLimit": 60,
  "hint": "はれるが一番話したかったことは何かな？",
  "caseId": "listen-01",
  "choiceGrades": ["ok", "near", "ng", "ng"],
  "choiceFeedback": [
    "「それがね！グラバー園に行く道が…」と嬉しそうに続ける。\n旅行の話、最後まで聞いてくれて嬉しかった！",
    "答えてくれるけれど、話したかった坂道の話はそこで終わる。",
    "「わあ、すごいね…」と笑うけれど、少しさみしそうに黙る。",
    "「あ、うん…」と、話の続きを飲み込む。"
  ]
}
```

変換の決まり：
- `text` は、場面＋はれるのセリフ。300字以内。
- `choices` は、マスターの並び（元の並び）のまま入れる。表示時のシャッフルはスタディオンに任せる。
- `correctIndex` は、grade が ok の選択肢の番号。
- `rating`：beginner は 3、intermediate は 5（あとで調整）。
- `timeLimit`：60 固定。
- `hint`：任意。答えを言わずに、考える向きを示す一言。
- `choiceFeedback`：はれるの反応に、ok のときはふりかえりを足す。各200字以内。

### 1-3. ダンジョンへの分け方

- 1ダンジョン最大50問、1組織200ダンジョンまで。
- 関係ステージ × 力 で分ける（例：「出会ってすぐ・傾聴 1」）。50問を超えたら連番を振る。
- `title`（40字）：「傾聴 1｜出会ってすぐ」など。`section`（16字）：関係ステージ名。`subject`：`trivia`（スタディオンの既存の教科。新しい教科を足すと、アプリの教科の一覧・レーティング・集計の変更が要るため）。

## 2. 名簿を外から操作するAPI（雨雲はれる → スタディオン）

パスと名前は案です。

```
POST /partner/org/accounts
```

リクエスト（1回で最大500件。うち create と reset_password は合計100件まで）：

```json
{ "accounts": [
  { "action": "create", "loginId": "hr7k2m9q4x", "password": "（12文字以上のランダム）" }
] }
```

displayName は送らない（スタディオンは個人の名前を持たない）。

| action | 意味 |
|---|---|
| create | 学習者を作る。password 必須 |
| disable | 停止（解約）。ログイン、ダンジョンの取得、回答の取り込みを止める |
| enable | 再開（再契約） |
| delete | 削除（退会）。アカウントと、その学習者の回答の記録を消す |
| reset_password | パスワードの差し替え。password 必須 |

レスポンス（200）：`{ "results": [ { "loginId": "hr7k2m9q4x", "status": "active" } ] }`。status は active／disabled／deleted。1件ごとの失敗は `{ "loginId": "…", "error": "<コード>" }`：`bad_request`、`already_exists`（create で既にあるID。上書きしない）、`not_found`、`forbidden`（組織の管理者・出題者のIDは外から操作できない）。

エラー（全体）：`{ "error": "<英字のコード>" }`。400 `bad_request`／`too_many`、401 `bad_signature`／`stale_timestamp`、409 `duplicate_request`、413 `too_large`、429 `rate_limited`、500 `internal_error`。
- 組織が無い・鍵が許可されていない・署名が違う、は、すべて 401 `bad_signature`（組織の有無を教えない）。`stale_timestamp` は署名が正しいときだけ。
- 署名の失敗が接続元ごとに15分で30回続くと、正しい署名でも 429。

再送：同じ X-Request-Id・同じ本文の再送は、前と同じ結果を返す（二重に実行しない。IDは15分で忘れる）。雨雲はれるは、通信の失敗と 500 番台のとき、同じIDで2回まで送り直す。同じIDで違う本文、または前の処理が途中の間の再送は 409。

停止・削除の効果：disable はログイン・ダンジョンの取得・回答の取り込みを止める（名簿と記録は残る）。delete はアカウントと回答をすべて消し、端末の「組織への参加」も外す。reset_password はロックも解く。

- `loginId` は雨雲はれるが作る。会員番号やメールアドレスは含めない（`hr` ＋ ランダム8文字。空白なし、40字以内）。
- パスワードは雨雲はれるが作って渡す（12〜64字）。スタディオンは PBKDF2 のハッシュだけを持ち、平文を返さない。
- 会員への伝え方：雨雲はれるの「設定 → スタディオンで練習」で発行する。パスワードは雨雲はれるにも保存せず、発行した直後に1回だけ表示する。忘れたら再発行（reset_password）。
- 同じ requestId の2回目は、1回目と同じ結果を返す（重複して実行しない）。

## 3. 回答の記録を取り出すAPI（雨雲はれる → スタディオン）

```
POST /partner/org/records
{ "sinceRecordId": 10400, "limit": 500 }
```

レスポンス：

```json
{
  "records": [
    { "recordId": 10421, "loginId": "hr7k2m9q4x", "caseId": "listen-01", "choiceIndex": 0, "ts": 1792735200000 },
    { "recordId": 10422, "loginId": "hr7k2m9q4x", "caseId": "listen-02", "timeout": true, "ts": 1792735260000 }
  ],
  "nextSinceRecordId": 10422,
  "hasMore": false
}
```

- `recordId`：単調に増える番号（SQLite の rowid）。欠番があってもよい。
- `choiceIndex`：**元の並び**の番号（シャッフル前）。時間切れのときは、このキーを持たず `timeout: true` を付ける。雨雲はれる側は、時間切れを数えない（メーターに入れない）。
- `ts`：エポックからのミリ秒。
- `limit`：1〜1000（省略は500）。`sinceRecordId` は「この記録IDより後」（0 は最初から）。
- 返さない記録：caseId のない回答、停止中・削除済みの学習者、選んだ番号も時間切れも分からない回答。停止の前に取り損ねた記録は、停止中は渡されない（再開すれば渡される）。
- 取りこぼしたときは、新しいリクエストIDで、同じ sinceRecordId から取り直せる。
- `caseId` を持たない記録（ほかのダンジョン）は返さない。
- 停止中・削除済みの学習者の記録は返さない。

雨雲はれる側の取り方：
- 15分ごと（さくらのcron）に、前回の `nextSinceRecordId` から取る。`hasMore` が true の間は続けて取る。
- 取りこぼし（端末の未送信、組織への未参加）と、端末の自己申告であることを前提に、メーターは本人にだけ見せる目安として使う。

## 4. 署名（2と3の共通）

サーバーどうしの通信だけ。組織ごとに秘密鍵を1つ発行し、両方のサーバーの秘密の設定に置く。

ヘッダー：

| ヘッダー | 内容 |
|---|---|
| X-Partner-Org | 組織名（ノルン）。日本語を含みうるので、URLエンコード（RFC 3986）して送る |
| X-Timestamp | エポックからのミリ秒。スタディオンは、前後5分を超えたら拒否 |
| X-Request-Id | UUID。組織ごとに5分より長く保持し、重複は拒否（create などは同じ結果を返す） |
| X-Signature | 下の文字列の HMAC-SHA256（16進） |

署名する文字列（改行区切り）：

```
<X-Timestamp>
<X-Request-Id>
<HTTPメソッド>
<パス＋クエリ>
<本文の SHA-256（16進。GET は空文字の SHA-256）>
```

- 署名の比較は定数時間で行う。
- 鍵は、許可した組織にしか効かない（運営用の MASTER_KEY は使わない）。
- 鍵を差し替えるときに備えて、2つの鍵を同時に有効にできると助かる。

## 5. 雨雲はれる側の作り

テーブル：

| テーブル | 中身 |
|---|---|
| cases | 問題のマスター（1-1）。判定とメーターの計算に使う |
| studion_accounts | applicant_id、login_id、status（active／disabled）、作成日時 |
| case_results | record_id（スタディオンの記録ID、主キー）、applicant_id、case_id、choice_index、grade、answered_at |
| admin_settings | 取り出しの位置（studion_since）を、既存の表に入れる |

処理：
- 課金の開始・解約・退会のときに、2のAPIを呼ぶ。失敗したら再試行の印を残す。
- 15分ごとに3のAPIを呼び、`cases` と照らして grade を決めて `case_results` に入れる。同じ record_id は無視。
- メーター：力ごとに、OK +3、惜しい +1、NG 0。同じ問題は、最新の1回だけを数えるか、全回を数えるかは、あとで決める。
- 退会：`case_results` と `studion_accounts` を消し、2のAPIで delete を送る。

## 6. 取り込みのスクリプト（雨雲はれる → スタディオン）

- `tools/studion/push_cases.py`。本番のサーバーには上げない。スタディオンの既存ツール `tool/publish_rich_dungeon.mjs` と同じ型。
- 認証：組織の管理者（norn／id／pass）と、端末トークン（studion-social の `/register` で1つ作り、`~/.studion/hareru_import_device.json` に保存して使い回す）。管理者の資格情報は、ファイルに書かず環境変数 `STUDION_ORG_ID`／`STUDION_ORG_PASS` から読む。
- 保存先：studion-analytics の `/org/dungeons/save`（`Authorization: Bearer <端末トークン>`）。
- `--status`：入れる問題の状態（既定は published だけ。draft はテスト用）。
- 手順：マスターから published を読む → 1-2の形に変換 → 1-3のとおりダンジョンに分ける → `/org/dungeons/save` に `{ norn, id, pass, dungeon, dungeonId? }` で送る。
- `--check`：送らずに、サーバーの検証で落ちる項目を表示する。
- 保存のレスポンスは `{ ok, id, count, dropped }`。`dropped` が 0 で、`count` が送った問題数と一致することを確かめる（形の悪い問題は dropped に数えられる）。
- 送る前に検査する：選択肢4つ、4つとも違う文、各120字、問題文300字、choiceGrades に ok がちょうど1つ、correctIndex が ok の番号と一致、choiceFeedback が各200字以内、caseId の重複なし（英数字と `_` `-`、64字以内）。
- 再実行は更新になるようにする：ダンジョンの区分（関係ステージ × 力 × 連番）ごとに、スタディオンが返した dungeonId を `tools/studion/dungeon_ids.json` に保存し、次回はそれを付けて送る。
- 問題を直したときは、同じ caseId のまま上書きする（caseId で問題を指すので、文を直しても記録はつながる）。

## 7. 未決

- メーターで、同じ問題を何回まで数えるか。
- 自由入力（応用）を、雨雲はれるの画面でいつ出すか（スタディオンでステージを終えたあと、など）。
