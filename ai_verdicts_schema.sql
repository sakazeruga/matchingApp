CREATE TABLE IF NOT EXISTS ai_verdicts (
    id           INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    applicant_id INT UNSIGNED NOT NULL,
    verdict      ENUM('入会推奨','保留','非推奨') NOT NULL,
    chat_log     JSON,
    created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_applicant (applicant_id),
    CONSTRAINT fk_av_applicant FOREIGN KEY (applicant_id) REFERENCES applicants(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
