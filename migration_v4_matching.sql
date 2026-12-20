-- マッチング（今週の紹介・気になる・72時間以内の1通・年齢確認の印・要注意の確認）のための、新しい列と表
-- phpMyAdmin で対象DBを選択して実行してください。再実行しても壊れません（すでにある列・表は飛ばします）。
-- 既存のデータは、消したり書き換えたりしません（列を足すだけ。足した列は、すべて NULL か空の状態から始まります）。
-- このファイルを流す前にコードだけが先に上がっていても、マッチングのスイッチが off（既定）なら、既存の画面は変わりません。
-- 流したあとも、スイッチを on にするまで（管理画面「マッチング」）、会員には何も見えません。

-- 1. members に、新しい列を足す（無ければ）
--    age_verified_at  : 運営が年齢確認を済ませた日時。NULL の間は、マッチングに入れない（身分証の画像などは保存しません）
--    flag_cleared_at  : 要注意フラグのある人を、運営が確認して「紹介に出してよい」とした日時
--    priorities       : 女性が選んだ「大切にしたい力」3つ（カンマ区切りのキー。例 listen,chat,lose）
SET @s = (SELECT IF(COUNT(*) = 0, 'ALTER TABLE members ADD COLUMN age_verified_at DATETIME NULL', 'SELECT 1')
          FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'members' AND COLUMN_NAME = 'age_verified_at');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = (SELECT IF(COUNT(*) = 0, 'ALTER TABLE members ADD COLUMN flag_cleared_at DATETIME NULL', 'SELECT 1')
          FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'members' AND COLUMN_NAME = 'flag_cleared_at');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = (SELECT IF(COUNT(*) = 0, 'ALTER TABLE members ADD COLUMN priorities VARCHAR(100) NULL', 'SELECT 1')
          FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'members' AND COLUMN_NAME = 'priorities');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- 2. 毎週の紹介（女性ごとに、その週に出した男性。気になる→男性の1通→失効 までの状態も、ここで持つ）
--    status: shown=表示中 / interested=気になる（expires_at までに男性が1通書ける） / written=男性が1通書いた
--            passed=見送り / later=あとで / expired=期限を過ぎて失効
--    score_parts: 並べ替えの内訳（JSON）。運営の確認用で、会員には見せない
CREATE TABLE IF NOT EXISTS introductions (
    id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
    woman_id      INT UNSIGNED NOT NULL,
    man_id        INT UNSIGNED NOT NULL,
    week_key      CHAR(8)      NOT NULL,
    rank_no       TINYINT UNSIGNED NOT NULL DEFAULT 0,
    score_parts   TEXT NULL,
    status        ENUM('shown','interested','written','passed','later','expired') NOT NULL DEFAULT 'shown',
    pass_tag      VARCHAR(10)  NULL,
    shown_at      TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    interested_at DATETIME     NULL,
    expires_at    DATETIME     NULL,
    decided_at    DATETIME     NULL,
    approach_id   INT UNSIGNED NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_intro (woman_id, man_id, week_key),
    KEY idx_intro_man (man_id, status, expires_at),
    KEY idx_intro_week (week_key, status),
    CONSTRAINT fk_intro_woman FOREIGN KEY (woman_id) REFERENCES members(applicant_id) ON DELETE CASCADE,
    CONSTRAINT fk_intro_man   FOREIGN KEY (man_id)   REFERENCES members(applicant_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 通報の区分（fear=怖い・威圧された / dv_sign=DVの兆し）は、reports.reason（VARCHAR）にそのまま入るので、列の追加は不要です。
-- マッチングのスイッチ（matching_enabled / matching_general）は、admin_settings に管理画面から保存されます。この SQL では何も入れません。
