-- 点数向上の仕組み（育成プログラム第1弾）のための、新しい表と列
-- 設計: docs/plan/score-growth-design.md（7-1）
-- phpMyAdmin で対象DBを選択して実行してください。再実行しても壊れません（すでにある列・表は飛ばします）。
-- 既存のデータ・既存の表（assessment_scores など）は、消したり書き換えたりしません。members に列を1つ足すだけです。
-- このファイルを流す前にコードだけが先に上がっていても、スイッチ growth_enabled が off（既定）なら、既存の画面は変わりません。
-- 流したあとも、スイッチを on にするまで（管理画面「育成」）、会員には何も見えません。

-- 1. members に、新しい列を足す（無ければ）
--    growth_public : 「◯◯の力が伸びた」バッジを、ほかの会員に見せるか（本人が切り替える。既定は見せる。
--                    ただし管理画面の growth_badges_public が off の間は、誰にも見えません）
SET @s = (SELECT IF(COUNT(*) = 0, 'ALTER TABLE members ADD COLUMN growth_public TINYINT(1) NOT NULL DEFAULT 1', 'SELECT 1')
          FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'members' AND COLUMN_NAME = 'growth_public');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- 2. スナップショット（基準・再診断）。認定点は、ここだけに積む（assessment_scores には書かない）
--    kind  : baseline=最初の場面チェックで作る基準 / retest=伸びを確かめる再診断
--    basis : 基準の取り方。full=入会時の診断を複写 / short25=女性の簡易25問（基準は場面点） / sjt=診断が無い（基準は場面点）
--    completed_at が NULL の間は、途中（再診断は始めてから7日で無効）
--    self_json : 再診断で出した自己申告の設問と答え（参考。運営の確認画面にだけ出す。認定点には入れない）
--    warn_json : 再診断の自己申告で出た警告（has_warning=1 のとき）
CREATE TABLE IF NOT EXISTS growth_snapshots (
    id                INT UNSIGNED NOT NULL AUTO_INCREMENT,
    member_id         INT UNSIGNED NOT NULL,
    kind              ENUM('baseline','retest') NOT NULL,
    basis             ENUM('full','short25','sjt') NOT NULL DEFAULT 'sjt',
    source_session_id INT UNSIGNED NULL,
    taken_at          DATETIME NOT NULL,
    completed_at      DATETIME NULL,
    total_baseline    DECIMAL(5,2) NULL,
    total_accepted    DECIMAL(5,2) NULL,
    has_warning       TINYINT(1) NOT NULL DEFAULT 0,
    warn_json         TEXT NULL,
    self_json         TEXT NULL,
    voided_at         DATETIME NULL,
    content_version   VARCHAR(10) NOT NULL DEFAULT '',
    PRIMARY KEY (id),
    KEY idx_gs_member (member_id, kind, completed_at),
    CONSTRAINT fk_gs_member FOREIGN KEY (member_id) REFERENCES members(applicant_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. スナップショットのカテゴリ別の点
--    accepted_score : 認定点 A（baseline では入会時の基準点 B そのもの）
--    sjt_score      : 場面点 T（K・N は NULL）
--    self_score     : 自己申告の点（参考。認定点には入れない）
--    gain           : 入会時からの伸び（A - B）
--    passed_tasks   : その時点で合格していた課題の数
CREATE TABLE IF NOT EXISTS growth_snapshot_cats (
    snapshot_id    INT UNSIGNED NOT NULL,
    category_code  VARCHAR(4)   NOT NULL,
    self_score     DECIMAL(5,2) NULL,
    sjt_score      DECIMAL(5,2) NULL,
    accepted_score DECIMAL(5,2) NOT NULL,
    gain           DECIMAL(5,2) NOT NULL DEFAULT 0,
    passed_tasks   TINYINT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (snapshot_id, category_code),
    CONSTRAINT fk_gsc_snap FOREIGN KEY (snapshot_id) REFERENCES growth_snapshots(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. 場面問題の出題と回答。出題したときに行を作る（順序を保存して、再読込でも変わらない）。
--    choice / item_score / answered_at は、答えるまで NULL。出題した問題は、答えなくても「見た」と数える（使い回さない）
CREATE TABLE IF NOT EXISTS growth_sjt_answers (
    id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
    member_id     INT UNSIGNED NOT NULL,
    snapshot_id   INT UNSIGNED NOT NULL,
    item_id       VARCHAR(12)  NOT NULL,
    category_code VARCHAR(4)   NOT NULL,
    option_order  VARCHAR(40)  NOT NULL,
    choice        TINYINT NULL,
    item_score    TINYINT NULL,
    is_repeat     TINYINT(1) NOT NULL DEFAULT 0,
    answered_at   DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_gsa (member_id, snapshot_id, item_id),
    KEY idx_gsa_snap (snapshot_id),
    CONSTRAINT fk_gsa_member FOREIGN KEY (member_id) REFERENCES members(applicant_id) ON DELETE CASCADE,
    CONSTRAINT fk_gsa_snap   FOREIGN KEY (snapshot_id) REFERENCES growth_snapshots(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. 単元の進み具合（今週の一歩）
--    status: assigned=今週の一歩に決まった / read=読んだ / passed=課題に合格 / skipped=「別の力にする」で見送った
CREATE TABLE IF NOT EXISTS growth_unit_progress (
    member_id     INT UNSIGNED NOT NULL,
    unit_id       VARCHAR(8)   NOT NULL,
    category_code VARCHAR(4)   NOT NULL,
    week_key      CHAR(8)      NULL,
    status        ENUM('assigned','read','passed','skipped') NOT NULL DEFAULT 'assigned',
    read_at       DATETIME NULL,
    passed_at     DATETIME NULL,
    action_plan   VARCHAR(200) NULL,
    action_done   TINYINT NULL,
    replaced      TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (member_id, unit_id),
    KEY idx_gup_week (member_id, week_key),
    CONSTRAINT fk_gup_member FOREIGN KEY (member_id) REFERENCES members(applicant_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 6. 課題の提出と、AIの採点
--    answer_hash : 空白・句読点を除いた文章の SHA-1（同じ文章の再提出を止める・同じ文章が複数人にあるのを運営が見つける）
--    counted_week: 伸びの許容に数えた週（1週に最大2つ。数えなかったものは NULL）
--    safety_flag : 暴力・支配・つきまとい・自傷などの兆し（運営の確認リストに出る）
CREATE TABLE IF NOT EXISTS growth_task_attempts (
    id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
    member_id    INT UNSIGNED NOT NULL,
    unit_id      VARCHAR(8)   NOT NULL,
    answer       TEXT NOT NULL,
    answer_hash  CHAR(40)     NOT NULL,
    rubric_json  VARCHAR(100) NULL,
    rubric_score TINYINT NOT NULL DEFAULT 0,
    passed       TINYINT(1) NOT NULL DEFAULT 0,
    feedback     VARCHAR(400) NOT NULL DEFAULT '',
    safety_flag  TINYINT(1) NOT NULL DEFAULT 0,
    counted_week CHAR(8) NULL,
    created_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    voided_at    DATETIME NULL,
    PRIMARY KEY (id),
    KEY idx_gta_member (member_id, unit_id),
    KEY idx_gta_hash (answer_hash),
    CONSTRAINT fk_gta_member FOREIGN KEY (member_id) REFERENCES members(applicant_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 7. AI採点の日別の使用量（全体の1日の上限と、管理画面の表示に使う）
CREATE TABLE IF NOT EXISTS growth_ai_usage (
    day        DATE NOT NULL,
    calls      INT NOT NULL DEFAULT 0,
    failures   INT NOT NULL DEFAULT 0,
    tokens_in  INT NULL,
    tokens_out INT NULL,
    PRIMARY KEY (day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- スイッチと数値（growth_enabled / growth_badges_public / growth_retest_days / growth_task_points /
-- growth_ai_daily_cap / growth_ai_member_cap）は、admin_settings に管理画面から保存されます。この SQL では何も入れません。
-- assessment_scores と、既存の列（flag_cleared_at など）は変更しません。
