-- スタディオン連携（tools/studion/integration_spec.md）

-- 会員と、スタディオンの組織の学習者ID
CREATE TABLE IF NOT EXISTS studion_accounts (
    applicant_id INT UNSIGNED NOT NULL,
    login_id     VARCHAR(40)  NOT NULL,
    status       ENUM('active','disabled') NOT NULL DEFAULT 'active',
    created_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (applicant_id),
    UNIQUE KEY uq_studion_login (login_id),
    CONSTRAINT fk_studion_member FOREIGN KEY (applicant_id) REFERENCES members(applicant_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- スタディオンから取り込んだ回答（判定は雨雲はれるの問題データで決める）
CREATE TABLE IF NOT EXISTS case_results (
    record_id    BIGINT UNSIGNED NOT NULL,
    applicant_id INT UNSIGNED NOT NULL,
    case_id      VARCHAR(64) NOT NULL,
    power        VARCHAR(20) NOT NULL,
    choice_index TINYINT UNSIGNED NOT NULL,
    grade        ENUM('ok','near','ng') NOT NULL,
    answered_ms  BIGINT UNSIGNED NOT NULL,
    created_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (record_id),
    KEY idx_case_member (applicant_id, case_id, record_id),
    CONSTRAINT fk_case_member FOREIGN KEY (applicant_id) REFERENCES members(applicant_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
