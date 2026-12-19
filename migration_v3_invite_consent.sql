-- 招待制・本登録の承認・同意の記録・関係者フラグ
-- phpMyAdmin で対象DBを選択し、上から順に「1回だけ」実行してください。
-- （ALTER TABLE の ADD COLUMN は、再実行すると「列が重複」のエラーになります。エラーが出た文は、すでに実行済みです）
-- コードを置き換える（デプロイする）前に、必ずこのファイルを実行してください。

-- 1. 招待コード（合言葉）
CREATE TABLE IF NOT EXISTS invite_codes (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    code       VARCHAR(64)  NOT NULL,
    note       VARCHAR(255) NOT NULL DEFAULT '',
    active     TINYINT(1)   NOT NULL DEFAULT 1,
    used_count INT UNSIGNED NOT NULL DEFAULT 0,
    created_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_invite_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. 同意の記録（版ごとに1行。同じ版に何度同意しても1行）
--    申請を削除しても、記録（版・日時・どの項目か）だけは残す（applicant_id は NULL になる）
CREATE TABLE IF NOT EXISTS consents (
    id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
    applicant_id INT UNSIGNED NULL,
    version      VARCHAR(20)  NOT NULL,
    age_ok       TINYINT(1)   NOT NULL DEFAULT 0,
    terms_ok     TINYINT(1)   NOT NULL DEFAULT 0,
    sensitive_ok TINYINT(1)   NOT NULL DEFAULT 0,
    overseas_ok  TINYINT(1)   NOT NULL DEFAULT 0,
    consented_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_consent (applicant_id, version),
    CONSTRAINT fk_consent_applicant FOREIGN KEY (applicant_id) REFERENCES applicants(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2b. 合言葉の失敗の記録（総当たりの防止。IP は、ハッシュにして保存）
CREATE TABLE IF NOT EXISTS invite_attempts (
    id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
    ip_hash      CHAR(64)     NOT NULL,
    attempted_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_attempt_ip (ip_hash, attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. applicants に、使った招待コード・本登録の承認・関係者フラグを追加
ALTER TABLE applicants
    ADD COLUMN invite_code_id      INT UNSIGNED NULL,
    ADD COLUMN member_approved     TINYINT(1)   NOT NULL DEFAULT 0,
    ADD COLUMN member_approved_at  DATETIME     NULL,
    ADD COLUMN is_related          TINYINT(1)   NOT NULL DEFAULT 0;

-- 4. すでに会員になっている人は、承認済みにする（承認の仕組みを入れる前に登録した人）
UPDATE applicants SET member_approved = 1, member_approved_at = NOW()
WHERE id IN (SELECT applicant_id FROM members);

-- 5. 招待コードを最初の1つ入れる（例。実際の合言葉は、管理画面の「招待コード」から追加してください。
--    ここに本番の合言葉を書かないでください）
-- INSERT INTO invite_codes (code, note) VALUES ('変更してください', '例');
