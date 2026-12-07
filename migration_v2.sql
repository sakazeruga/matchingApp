-- 本登録フロー・育成工程・マッチング用のテーブル追加
-- phpMyAdmin で対象DBを選択してから、上から順に実行してください（再実行しても安全なように IF NOT EXISTS を使用）

-- 1. 性別（既存の申請者は男性扱い）
ALTER TABLE applicants
    ADD COLUMN gender ENUM('male','female') NOT NULL DEFAULT 'male' AFTER email;

-- 2. 審査の進行状況（申請者ごとに1行）
CREATE TABLE IF NOT EXISTS screening (
    applicant_id INT UNSIGNED NOT NULL,
    stage        ENUM('assessment','dialog','passed','gray','out','program','registered') NOT NULL DEFAULT 'assessment',
    grade        ENUM('A','B','C') NULL,
    paid         TINYINT(1)        NOT NULL DEFAULT 0,
    round        TINYINT UNSIGNED  NOT NULL DEFAULT 1,
    updated_at   TIMESTAMP         NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (applicant_id),
    CONSTRAINT fk_screening_applicant FOREIGN KEY (applicant_id) REFERENCES applicants(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. AIの検証レポート（診断のたびに1行）
CREATE TABLE IF NOT EXISTS ai_reports (
    id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
    applicant_id INT UNSIGNED NOT NULL,
    round        TINYINT UNSIGNED NOT NULL DEFAULT 1,
    grade        ENUM('A','B','C') NOT NULL,
    report       JSON NOT NULL,
    created_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_report_applicant (applicant_id, round),
    CONSTRAINT fk_report_applicant FOREIGN KEY (applicant_id) REFERENCES applicants(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. 育成工程（コンサルプログラム）の課題
CREATE TABLE IF NOT EXISTS program_steps (
    id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
    applicant_id INT UNSIGNED NOT NULL,
    round        TINYINT UNSIGNED NOT NULL DEFAULT 1,
    step_no      TINYINT UNSIGNED NOT NULL,
    title        VARCHAR(100) NOT NULL,
    task         TEXT NOT NULL,
    answer       TEXT NULL,
    feedback     TEXT NULL,
    passed       TINYINT(1) NOT NULL DEFAULT 0,
    attempts     TINYINT UNSIGNED NOT NULL DEFAULT 0,
    updated_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_step (applicant_id, round, step_no),
    CONSTRAINT fk_step_applicant FOREIGN KEY (applicant_id) REFERENCES applicants(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. 本登録済み会員
CREATE TABLE IF NOT EXISTS members (
    applicant_id  INT UNSIGNED NOT NULL,
    password_hash VARCHAR(255) NOT NULL DEFAULT '',
    age_range     VARCHAR(20)  NOT NULL DEFAULT '',
    area          VARCHAR(50)  NOT NULL DEFAULT '',
    bio           TEXT NULL,
    seeking       TEXT NULL,
    traits        JSON NULL,
    created_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (applicant_id),
    CONSTRAINT fk_member_applicant FOREIGN KEY (applicant_id) REFERENCES applicants(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 6. いいね
CREATE TABLE IF NOT EXISTS likes (
    from_id    INT UNSIGNED NOT NULL,
    to_id      INT UNSIGNED NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (from_id, to_id),
    KEY idx_likes_to (to_id),
    CONSTRAINT fk_like_from FOREIGN KEY (from_id) REFERENCES members(applicant_id) ON DELETE CASCADE,
    CONSTRAINT fk_like_to   FOREIGN KEY (to_id)   REFERENCES members(applicant_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 7. メッセージ（マッチ成立済みの会員同士のみ）
CREATE TABLE IF NOT EXISTS messages (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    from_id    INT UNSIGNED NOT NULL,
    to_id      INT UNSIGNED NOT NULL,
    body       VARCHAR(1000) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    read_at    TIMESTAMP NULL,
    PRIMARY KEY (id),
    KEY idx_msg_pair (from_id, to_id, id),
    KEY idx_msg_to (to_id, read_at),
    CONSTRAINT fk_msg_from FOREIGN KEY (from_id) REFERENCES members(applicant_id) ON DELETE CASCADE,
    CONSTRAINT fk_msg_to   FOREIGN KEY (to_id)   REFERENCES members(applicant_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 8. AIイチオシのキャッシュ
CREATE TABLE IF NOT EXISTS ai_picks (
    member_id    INT UNSIGNED NOT NULL,
    target_id    INT UNSIGNED NOT NULL,
    score        TINYINT UNSIGNED NOT NULL DEFAULT 0,
    reason       VARCHAR(255) NOT NULL DEFAULT '',
    generated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (member_id, target_id),
    CONSTRAINT fk_pick_member FOREIGN KEY (member_id) REFERENCES members(applicant_id) ON DELETE CASCADE,
    CONSTRAINT fk_pick_target FOREIGN KEY (target_id) REFERENCES members(applicant_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 8b. パスワード再発行トークン（ハッシュのみ保存）
CREATE TABLE IF NOT EXISTS password_resets (
    id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
    applicant_id INT UNSIGNED NOT NULL,
    token_hash   CHAR(64) NOT NULL,
    expires_at   DATETIME NOT NULL,
    used_at      DATETIME NULL,
    created_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_reset_token (token_hash),
    KEY idx_reset_applicant (applicant_id, created_at),
    CONSTRAINT fk_reset_member FOREIGN KEY (applicant_id) REFERENCES members(applicant_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 8c. 管理者設定（パスワード変更で保存するハッシュ）
CREATE TABLE IF NOT EXISTS admin_settings (
    k          VARCHAR(50)  NOT NULL,
    v          VARCHAR(255) NOT NULL DEFAULT '',
    updated_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (k)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 8d. ブロック・通報・会員の停止
CREATE TABLE IF NOT EXISTS blocks (
    blocker_id INT UNSIGNED NOT NULL,
    blocked_id INT UNSIGNED NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (blocker_id, blocked_id),
    KEY idx_blocked (blocked_id),
    CONSTRAINT fk_block_blocker FOREIGN KEY (blocker_id) REFERENCES members(applicant_id) ON DELETE CASCADE,
    CONSTRAINT fk_block_blocked FOREIGN KEY (blocked_id) REFERENCES members(applicant_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS reports (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    reporter_id INT UNSIGNED NOT NULL,
    reported_id INT UNSIGNED NOT NULL,
    reason      VARCHAR(30)  NOT NULL,
    detail      VARCHAR(500) NOT NULL DEFAULT '',
    context     VARCHAR(10)  NOT NULL DEFAULT 'profile',
    status      ENUM('open','handled','dismissed') NOT NULL DEFAULT 'open',
    created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    handled_at  TIMESTAMP NULL,
    PRIMARY KEY (id),
    KEY idx_report_status (status, created_at),
    CONSTRAINT fk_report_reporter FOREIGN KEY (reporter_id) REFERENCES members(applicant_id) ON DELETE CASCADE,
    CONSTRAINT fk_report_reported FOREIGN KEY (reported_id) REFERENCES members(applicant_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE members ADD COLUMN suspended TINYINT(1) NOT NULL DEFAULT 0;

-- 9. デモ用の申請者 id 1〜3（すでにある場合は何もしない）
INSERT IGNORE INTO applicants (id, nickname, email, gender) VALUES
    (1, 'デモ（ハイスコア）', 'demo1@example.invalid', 'male'),
    (2, 'デモ（ミドルスコア）', 'demo2@example.invalid', 'male'),
    (3, 'デモ（ロースコア）', 'demo3@example.invalid', 'male');
