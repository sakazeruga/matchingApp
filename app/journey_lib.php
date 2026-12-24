<?php
declare(strict_types=1);
// マッチングまでと、マッチ後のジャーニー（メッセージから始まる出会い・はれる同席・デート・交際）の共通処理
// lib.php から読み込む。PDO は EMULATE_PREPARES=false のため、同じ名前のプレースホルダは1つのSQLで2回使えない。
require_once dirname(__DIR__) . '/studion.php';   // 8つの力のメーター（評価に使う）

// 最初のメッセージを送れる性別（'male' または 'both'）。女性からも送れるようにするなら 'both'
if (!defined('APPROACH_SENDER'))     define('APPROACH_SENDER', 'male');
if (!defined('APPROACH_DAILY_MAX'))  define('APPROACH_DAILY_MAX', 5);    // 1日に送れる最初のメッセージの数
if (!defined('APPROACH_MIN_CHARS'))  define('APPROACH_MIN_CHARS', 30);   // 最初のメッセージの最低文字数（定型文の一斉送信を防ぐ）
if (!defined('APPROACH_MAX_CHARS'))  define('APPROACH_MAX_CHARS', 400);
if (!defined('HARERU_ROOM_GAP_SEC')) define('HARERU_ROOM_GAP_SEC', 120);  // はれるを呼べる間隔（ふたりで共通）
if (!defined('HARERU_ROOM_DAILY'))   define('HARERU_ROOM_DAILY', 20);     // 1日に呼べる回数（ふたりで共通）

/** ふたりの組を、小さいID・大きいIDの順にする */
function pair_ids(int $x, int $y): array
{
    return $x < $y ? [$x, $y] : [$y, $x];
}

/**
 * ジャーニー用のテーブルを作る（無ければ）。admin_settings に版を記録し、セッションごとに1回だけ確かめる
 */
function journey_ensure_schema(PDO $pdo): void
{
    $ver = '1';
    if (($_SESSION['schema_journey'] ?? '') === $ver) return;
    try {
        $st = $pdo->prepare("SELECT v FROM admin_settings WHERE k = 'schema_journey'");
        $st->execute();
        if ($st->fetchColumn() === $ver) { $_SESSION['schema_journey'] = $ver; return; }
    } catch (PDOException $e) {
        // admin_settings が無い環境でも、下の CREATE は試す
    }
    $opt = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    $sqls = [
        // 最初のメッセージ（マッチ前）。受け取った側が返信するとマッチになる
        "CREATE TABLE IF NOT EXISTS approaches (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            from_id INT UNSIGNED NOT NULL,
            to_id INT UNSIGNED NOT NULL,
            body VARCHAR(1000) NOT NULL,
            status ENUM('pending','accepted','declined') NOT NULL DEFAULT 'pending',
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            decided_at DATETIME NULL,
            PRIMARY KEY (id),
            UNIQUE KEY uq_approach (from_id, to_id),
            KEY idx_approach_to (to_id, status),
            CONSTRAINT fk_appr_from FOREIGN KEY (from_id) REFERENCES members(applicant_id) ON DELETE CASCADE,
            CONSTRAINT fk_appr_to FOREIGN KEY (to_id) REFERENCES members(applicant_id) ON DELETE CASCADE
        ) {$opt}",
        // ふたりごとの状態：はれるの同席の同意、交際・成婚、週のミッション
        "CREATE TABLE IF NOT EXISTS pairs (
            a_id INT UNSIGNED NOT NULL,
            b_id INT UNSIGNED NOT NULL,
            hareru_a TINYINT(1) NOT NULL DEFAULT 0,
            hareru_b TINYINT(1) NOT NULL DEFAULT 0,
            status ENUM('none','dating','married') NOT NULL DEFAULT 'none',
            pending_status ENUM('dating','married') NULL,
            pending_by INT UNSIGNED NULL,
            status_at DATETIME NULL,
            mission_week CHAR(8) NULL,
            mission TEXT NULL,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (a_id, b_id),
            KEY idx_pairs_b (b_id),
            CONSTRAINT fk_pair_a FOREIGN KEY (a_id) REFERENCES members(applicant_id) ON DELETE CASCADE,
            CONSTRAINT fk_pair_b FOREIGN KEY (b_id) REFERENCES members(applicant_id) ON DELETE CASCADE
        ) {$opt}",
        // ふたりのトークに、はれるが入って書いたメッセージ
        "CREATE TABLE IF NOT EXISTS hareru_posts (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            a_id INT UNSIGNED NOT NULL,
            b_id INT UNSIGNED NOT NULL,
            requested_by INT UNSIGNED NOT NULL,
            body TEXT NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_hp_pair (a_id, b_id, id),
            CONSTRAINT fk_hp_a FOREIGN KEY (a_id) REFERENCES members(applicant_id) ON DELETE CASCADE,
            CONSTRAINT fk_hp_b FOREIGN KEY (b_id) REFERENCES members(applicant_id) ON DELETE CASCADE
        ) {$opt}",
        // デートの約束
        "CREATE TABLE IF NOT EXISTS dates (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            a_id INT UNSIGNED NOT NULL,
            b_id INT UNSIGNED NOT NULL,
            proposed_by INT UNSIGNED NOT NULL,
            starts_at DATETIME NOT NULL,
            place VARCHAR(120) NOT NULL,
            note VARCHAR(300) NOT NULL DEFAULT '',
            status ENUM('proposed','agreed','declined','cancelled') NOT NULL DEFAULT 'proposed',
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_dates_pair (a_id, b_id, starts_at),
            CONSTRAINT fk_date_a FOREIGN KEY (a_id) REFERENCES members(applicant_id) ON DELETE CASCADE,
            CONSTRAINT fk_date_b FOREIGN KEY (b_id) REFERENCES members(applicant_id) ON DELETE CASCADE
        ) {$opt}",
        // 当日の安全確認（会えた・帰宅した）
        "CREATE TABLE IF NOT EXISTS date_checkins (
            date_id INT UNSIGNED NOT NULL,
            member_id INT UNSIGNED NOT NULL,
            kind ENUM('met','home') NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (date_id, member_id, kind),
            CONSTRAINT fk_dc_date FOREIGN KEY (date_id) REFERENCES dates(id) ON DELETE CASCADE,
            CONSTRAINT fk_dc_member FOREIGN KEY (member_id) REFERENCES members(applicant_id) ON DELETE CASCADE
        ) {$opt}",
        // デート後のふりかえり（本人だけが見る。また会いたいは、おたがいが「はい」のときだけ相手に伝える）
        "CREATE TABLE IF NOT EXISTS date_reflections (
            date_id INT UNSIGNED NOT NULL,
            member_id INT UNSIGNED NOT NULL,
            feeling TINYINT UNSIGNED NOT NULL,
            again ENUM('yes','maybe','no') NOT NULL,
            note TEXT NULL,
            advice TEXT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (date_id, member_id),
            CONSTRAINT fk_dr_date FOREIGN KEY (date_id) REFERENCES dates(id) ON DELETE CASCADE,
            CONSTRAINT fk_dr_member FOREIGN KEY (member_id) REFERENCES members(applicant_id) ON DELETE CASCADE
        ) {$opt}",
        // 外見・習慣のチェック（週ごと）
        "CREATE TABLE IF NOT EXISTS habit_checks (
            member_id INT UNSIGNED NOT NULL,
            week CHAR(8) NOT NULL,
            item VARCHAR(20) NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (member_id, week, item),
            CONSTRAINT fk_hc_member FOREIGN KEY (member_id) REFERENCES members(applicant_id) ON DELETE CASCADE
        ) {$opt}",
    ];
    foreach ($sqls as $sql) {
        $pdo->exec($sql);
    }
    try {
        $pdo->prepare("INSERT INTO admin_settings (k, v) VALUES ('schema_journey', :v) ON DUPLICATE KEY UPDATE v = VALUES(v)")
            ->execute([':v' => $ver]);
    } catch (PDOException $e) {
        error_log('schema_journey mark: ' . $e->getMessage());
    }
    $_SESSION['schema_journey'] = $ver;
}

// ---------------------------------------------------------------- ふたりの状態

/** ふたりの行（無ければ既定値） */
function pair_get(PDO $pdo, int $x, int $y): array
{
    [$a, $b] = pair_ids($x, $y);
    $st = $pdo->prepare('SELECT * FROM pairs WHERE a_id = :a AND b_id = :b');
    $st->execute([':a' => $a, ':b' => $b]);
    return $st->fetch() ?: [
        'a_id' => $a, 'b_id' => $b, 'hareru_a' => 0, 'hareru_b' => 0, 'status' => 'none',
        'pending_status' => null, 'pending_by' => null, 'status_at' => null, 'mission_week' => null, 'mission' => null,
    ];
}

function pair_touch(PDO $pdo, int $x, int $y): void
{
    [$a, $b] = pair_ids($x, $y);
    $pdo->prepare('INSERT IGNORE INTO pairs (a_id, b_id) VALUES (:a, :b)')->execute([':a' => $a, ':b' => $b]);
}

/** 自分がはれるの同席を許可しているか、相手が許可しているか */
function pair_hareru(array $pair, int $me): array
{
    $mine_col  = (int)$pair['a_id'] === $me ? 'hareru_a' : 'hareru_b';
    $their_col = $mine_col === 'hareru_a' ? 'hareru_b' : 'hareru_a';
    return [(int)$pair[$mine_col] === 1, (int)$pair[$their_col] === 1];
}

/** いま交際中・成婚の相手（いなければ null） */
function member_partner(PDO $pdo, int $me): ?int
{
    $st = $pdo->prepare("SELECT a_id, b_id FROM pairs WHERE (a_id = :m1 OR b_id = :m2) AND status IN ('dating','married') LIMIT 1");
    $st->execute([':m1' => $me, ':m2' => $me]);
    $r = $st->fetch();
    if (!$r) return null;
    return (int)$r['a_id'] === $me ? (int)$r['b_id'] : (int)$r['a_id'];
}

/** 一覧から外す相手：交際中・成婚した会員（自分の相手は除かない）。$col は会員IDの列名 */
function app_taken_sql(PDO $pdo, int $me, string $col): string
{
    try {
        $st = $pdo->prepare("SELECT a_id, b_id FROM pairs WHERE status IN ('dating','married')");
        $st->execute();
    } catch (PDOException $e) {
        return '';
    }
    $ids = [];
    foreach ($st->fetchAll() as $r) {
        if ((int)$r['a_id'] === $me || (int)$r['b_id'] === $me) continue;
        $ids[] = (int)$r['a_id'];
        $ids[] = (int)$r['b_id'];
    }
    return $ids ? " AND {$col} NOT IN (" . implode(',', array_unique($ids)) . ')' : '';
}

function pair_status_label(string $s): string
{
    return ['dating' => '交際中', 'married' => '成婚'][$s] ?? '';
}

// ---------------------------------------------------------------- 最初のメッセージ

function approach_can_send(array $me): bool
{
    return APPROACH_SENDER === 'both' || $me['gender'] === APPROACH_SENDER;
}

/** 自分→相手、相手→自分の最初のメッセージ（どちらも無ければ null） */
function approach_between(PDO $pdo, int $from, int $to): ?array
{
    $st = $pdo->prepare('SELECT * FROM approaches WHERE from_id = :f AND to_id = :t');
    $st->execute([':f' => $from, ':t' => $to]);
    return $st->fetch() ?: null;
}

function approach_pending_count(PDO $pdo, int $me): int
{
    try {
        $st = $pdo->prepare("SELECT COUNT(*) FROM approaches WHERE to_id = :m AND status = 'pending'");
        $st->execute([':m' => $me]);
        return (int)$st->fetchColumn();
    } catch (PDOException $e) {
        return 0;
    }
}

function approach_sent_today(PDO $pdo, int $me): int
{
    $st = $pdo->prepare('SELECT COUNT(*) FROM approaches WHERE from_id = :m AND created_at >= CURDATE()');
    $st->execute([':m' => $me]);
    return (int)$st->fetchColumn();
}

/**
 * 最初のメッセージに返信してマッチにする：おたがいの「いいね」を入れ、最初のメッセージと返信をトークに移す
 */
function approach_accept(PDO $pdo, array $ap, string $reply): bool
{
    $from = (int)$ap['from_id'];
    $to   = (int)$ap['to_id'];
    $pdo->beginTransaction();
    try {
        // 二重送信（ダブルクリック・2つのタブ）で、メッセージが2回入らないようにする
        $up = $pdo->prepare("UPDATE approaches SET status = 'accepted', decided_at = NOW() WHERE id = :id AND status = 'pending'");
        $up->execute([':id' => $ap['id']]);
        if ($up->rowCount() !== 1) {
            $pdo->rollBack();
            return false;
        }
        $lk = $pdo->prepare('INSERT IGNORE INTO likes (from_id, to_id) VALUES (:f, :t)');
        $lk->execute([':f' => $from, ':t' => $to]);
        $lk->execute([':f' => $to, ':t' => $from]);
        $pdo->prepare('INSERT INTO messages (from_id, to_id, body, created_at, read_at) VALUES (:f, :t, :b, :c, NOW())')
            ->execute([':f' => $from, ':t' => $to, ':b' => $ap['body'], ':c' => $ap['created_at']]);
        $pdo->prepare('INSERT INTO messages (from_id, to_id, body) VALUES (:f, :t, :b)')
            ->execute([':f' => $to, ':t' => $from, ':b' => $reply]);
        pair_touch($pdo, $from, $to);
        $pdo->commit();
        return true;
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

// ---------------------------------------------------------------- AIによる評価

/**
 * 会員の評価（ほかの会員にも見せる部分）。点数や警告は出さず、学びの量と、はれるの見立てだけを見せる
 * 戻り値: ['certified'=>bool, 'level'=>1-5, 'solved'=>int, 'top_powers'=>[名前...], 'steps'=>int, 'strengths'=>[...]]
 */
function member_rating(PDO $pdo, int $id, ?array $member = null): array
{
    if ($member === null) {
        $st = $pdo->prepare('SELECT traits FROM members WHERE applicant_id = :id');
        $st->execute([':id' => $id]);
        $member = ['traits' => $st->fetchColumn() ?: null];
    }
    $traits = json_decode((string)($member['traits'] ?? ''), true) ?: [];
    $out = [
        'certified'  => ($traits['grade'] ?? '') === 'A',
        'solved'     => 0,
        'points'     => 0,
        'top_powers' => [],
        'steps'      => 0,
        'strengths'  => array_slice((array)($traits['strengths'] ?? []), 0, 3),
        'level'      => 1,
        'growth_badges' => [],   // 「◯◯の力が伸びた」（スイッチ・本人の設定が両方 on のときだけ入る）
    ];
    // スタディオンの練習（8つの力）
    if (function_exists('studion_meters')) {
        try {
            $meters = studion_meters($pdo, $id);
            $pts = [];
            foreach ($meters as $k => $m) {
                $out['solved'] += (int)$m['solved'];
                $out['points'] += (int)$m['points'];
                if ((int)$m['points'] > 0) $pts[$k] = (int)$m['points'];
            }
            arsort($pts);
            foreach (array_slice(array_keys($pts), 0, 2) as $k) $out['top_powers'][] = STUDION_POWERS[$k] ?? $k;
        } catch (Throwable $e) {
            // 練習のテーブルが無い環境
        }
    }
    // 育成プログラムで合格した課題
    try {
        $st = $pdo->prepare('SELECT COUNT(*) FROM program_steps WHERE applicant_id = :id AND passed = 1');
        $st->execute([':id' => $id]);
        $out['steps'] = (int)$st->fetchColumn();
    } catch (PDOException $e) {
    }
    // 点数を上げる仕組み（今週の一歩）で合格した課題も、育成の課題として数える（表が無い・スイッチ off のときは 0）
    if (function_exists('growth_active') && growth_active($pdo)) {
        try {
            $st = $pdo->prepare('SELECT COUNT(DISTINCT unit_id) FROM growth_task_attempts WHERE member_id = :id AND passed = 1 AND voided_at IS NULL');
            $st->execute([':id' => $id]);
            $out['steps'] += (int)$st->fetchColumn();
        } catch (PDOException $e) {
        }
    }
    // 外見・習慣のチェックを続けている週の数
    $out['habit_streak'] = 0;
    try {
        $out['habit_streak'] = habit_status($pdo, $id)['streak'];
    } catch (PDOException $e) {
    }
    // 育成の「伸びた力」バッジ（growth_badges_public と members.growth_public が両方 on のときだけ。off・未移行・エラーのときは空）
    if (function_exists('growth_public_badges')) {
        $out['growth_badges'] = growth_public_badges($pdo, $id);
    }
    $n = $out['solved'] + $out['steps'] + $out['habit_streak'];
    $out['level'] = $n >= 20 ? 5 : ($n >= 10 ? 4 : ($n >= 5 ? 3 : ($n >= 1 ? 2 : 1)));
    return $out;
}

/** 評価のバッジ（一覧・プロフィール・受信箱で共通） */
function rating_badges(array $r, bool $full = false): string
{
    $html = '<span class="rate lv' . (int)$r['level'] . '">学びLv.' . (int)$r['level'] . '</span>';
    if ($r['certified']) $html .= '<span class="rate cert">はれる認定</span>';
    if (($r['habit_streak'] ?? 0) >= 2) $html .= '<span class="tag">身だしなみ' . (int)$r['habit_streak'] . '週連続</span>';
    if (!empty($r['growth_badges']) && function_exists('growth_cat_info')) {
        $info = growth_cat_info();
        foreach ($r['growth_badges'] as $c) {
            if (isset($info[$c])) $html .= '<span class="tag">伸びた力：' . h($info[$c]['name']) . '</span>';
        }
    }
    if ($full) {
        foreach ($r['top_powers'] as $p) $html .= '<span class="tag">得意：' . h($p) . '</span>';
    }
    return $html;
}

// ---------------------------------------------------------------- はれるの同席

/** ふたりのトークに入る、はれるの一言を作る */
function hareru_room_post(PDO $pdo, int $me, int $other, string $mode): ?string
{
    $st = $pdo->prepare('SELECT m.applicant_id AS id, a.nickname, m.age_range, m.area, m.bio, m.seeking, m.traits FROM members m JOIN applicants a ON a.id = m.applicant_id WHERE m.applicant_id IN (:x, :y)');
    $st->execute([':x' => $me, ':y' => $other]);
    $p = [];
    foreach ($st->fetchAll() as $r) $p[(int)$r['id']] = $r;
    if (!isset($p[$me], $p[$other])) return null;

    $st = $pdo->prepare('SELECT from_id, body FROM messages WHERE (from_id = :a AND to_id = :b) OR (from_id = :b2 AND to_id = :a2) ORDER BY id DESC LIMIT 16');
    $st->execute([':a' => $me, ':b' => $other, ':b2' => $other, ':a2' => $me]);
    $lines = [];
    foreach (array_reverse($st->fetchAll()) as $m) {
        $lines[] = $p[(int)$m['from_id']]['nickname'] . '：' . mb_substr((string)$m['body'], 0, 200);
    }
    $talk = $lines ? implode("\n", $lines) : '（まだメッセージはありません）';

    $desc = function (array $r): string {
        $t = json_decode((string)$r['traits'], true) ?: [];
        return "{$r['nickname']}さん（{$r['age_range']}・{$r['area']}）\n自己紹介: " . mb_substr((string)$r['bio'], 0, 200)
            . "\n望む相手: " . mb_substr((string)$r['seeking'], 0, 120)
            . "\n魅力: " . implode('／', array_slice((array)($t['strengths'] ?? []), 0, 3));
    };
    $me_desc    = $desc($p[$me]);
    $other_desc = $desc($p[$other]);
    $pair = pair_get($pdo, $me, $other);
    $rel  = pair_status_label((string)$pair['status']);
    $rel_line = $rel !== '' ? "ふたりは{$rel}です。" : 'ふたりはマッチしたばかりで、まだ交際はしていません。';

    $task = [
        'topic'  => 'ふたりの共通点か、プロフィールから自然に広がる話題を1つ見つけて、ふたりに向けて軽くふってください。最後は、どちらも答えやすい問いかけで終える。',
        'ease'   => '会話が止まっているか、ぎこちない様子です。どちらかを責めずに、空気をやわらげる一言と、答えやすい問いを1つ出してください。',
        'common' => 'ふたりのプロフィールとここまでの会話から、共通点や、似ている考え方を2つ伝えてください。決めつけず「〜かもね」の調子で。',
    ][$mode] ?? '';
    if ($task === '') return null;

    $system = <<<SYS
あなたは「雨雲はれる」というAIキャラクターです（自分のことは「わたし」）。
いま、マッチした会員ふたりのトークに、ふたりの同意を得て同席しています。あなたの発言は、ふたりの両方に見えます。
{$rel_line}

【守ること】
- 友だちのような標準語、敬語なし、絵文字なし。3文以内、120字以内
- 主役はふたり。あなたは話題をそっと置くだけで、すぐに引く
- どちらか片方の味方をしない。片方だけの秘密や、相談で聞いたことは話さない（相談の内容は知らない前提で話す）
- 住所・勤務先・連絡先・会う日程を急がせない。恋愛の駆け引きや、嫉妬をあおることは言わない
- プロフィールと会話にないことを、事実のように言わない

【ふたり】
{$me_desc}

{$other_desc}

【これまでのトーク（古い順）】
{$talk}
SYS;
    $reply = llm_text($system, [['role' => 'user', 'parts' => [['text' => $task]]]], 300);
    if ($reply === null) return null;
    return mb_substr(trim($reply), 0, 400);
}

// ---------------------------------------------------------------- デート

/** ふたりの、これからと最近のデート（新しい順） */
function dates_for_pair(PDO $pdo, int $x, int $y, int $limit = 5): array
{
    [$a, $b] = pair_ids($x, $y);
    $st = $pdo->prepare("SELECT * FROM dates WHERE a_id = :a AND b_id = :b AND status IN ('proposed','agreed') ORDER BY starts_at DESC LIMIT " . (int)$limit);
    $st->execute([':a' => $a, ':b' => $b]);
    return $st->fetchAll();
}

function date_checkins(PDO $pdo, int $date_id): array
{
    $st = $pdo->prepare('SELECT member_id, kind FROM date_checkins WHERE date_id = :d');
    $st->execute([':d' => $date_id]);
    $out = [];
    foreach ($st->fetchAll() as $r) $out[(int)$r['member_id']][$r['kind']] = true;
    return $out;
}

function date_reflection(PDO $pdo, int $date_id, int $member): ?array
{
    $st = $pdo->prepare('SELECT * FROM date_reflections WHERE date_id = :d AND member_id = :m');
    $st->execute([':d' => $date_id, ':m' => $member]);
    return $st->fetch() ?: null;
}

/** デートの日時の表示（例：12月14日(土) 13:00） */
function date_label(string $dt): string
{
    $t = strtotime($dt);
    $w = ['日', '月', '火', '水', '木', '金', '土'][(int)date('w', $t)];
    return date('n月j日', $t) . "({$w}) " . date('H:i', $t);
}

// ---------------------------------------------------------------- 外見・習慣

/** 週ごとのチェック項目（キー => [項目, ひとこと]） */
function habit_items(): array
{
    return [
        'groom'   => ['髪・爪・眉を整えた', '清潔感は、第一印象のほとんどを決めます'],
        'clothes' => ['服のしわ・汚れ・サイズを確かめた', '高い服より、体に合っていて清潔な服'],
        'sleep'   => ['5日以上、7時間眠れた', '睡眠は、表情と気持ちの余裕に出ます'],
        'move'    => ['2回以上、体を動かした', '散歩でも十分。姿勢と気分が変わります'],
        'posture' => ['姿勢と歩き方を意識した', '背すじが伸びると、話し方も落ち着きます'],
        'smile'   => ['鏡の前で、自然な笑顔を練習した', '会ったときの最初の3秒のために'],
        'thanks'  => ['誰かに「ありがとう」を言葉で伝えた', '感謝を言葉にする力は、関係を長持ちさせます'],
    ];
}

function habit_week_key(): string
{
    return date('o') . 'W' . date('W');
}

/** 自分のチェック（今週の項目の配列と、続けている週の数） */
function habit_status(PDO $pdo, int $me): array
{
    $week = habit_week_key();
    $st = $pdo->prepare('SELECT week, item FROM habit_checks WHERE member_id = :m ORDER BY week DESC');
    $st->execute([':m' => $me]);
    $by = [];
    foreach ($st->fetchAll() as $r) $by[$r['week']][] = $r['item'];
    // 3項目以上つけた週が、今週（または先週）から何週続いているか
    $streak = 0;
    $t = strtotime('monday this week');
    if (count($by[$week] ?? []) < 3) $t -= 7 * 86400;
    for ($i = 0; $i < 52; $i++, $t -= 7 * 86400) {
        if (count($by[date('o', $t) . 'W' . date('W', $t)] ?? []) >= 3) $streak++; else break;
    }
    return ['week' => $week, 'done' => $by[$week] ?? [], 'streak' => $streak];
}

// ---------------------------------------------------------------- 交際中のふたりの、週のミッション

function couple_week_key(): string
{
    return date('o') . 'W' . date('W');
}

/** 今週のミッション（無ければ作る。失敗したら null） */
function couple_mission(PDO $pdo, int $me, int $other): ?string
{
    $pair = pair_get($pdo, $me, $other);
    if (!in_array($pair['status'], ['dating', 'married'], true)) return null;
    $week = couple_week_key();
    if ($pair['mission_week'] === $week && trim((string)$pair['mission']) !== '') return (string)$pair['mission'];

    $rel = pair_status_label((string)$pair['status']);
    $system = <<<SYS
あなたは「雨雲はれる」というAIキャラクターです。{$rel}のふたりに、今週いっしょに取り組む小さなミッションを1つ出します。
傾聴・感謝を言葉にする・相手の自由を尊重する・くだらない話を楽しむ、などの関係を育てる力のどれかにつながるものにしてください。
お金がかからず、15分以内でできて、どちらか片方に負担が偏らないもの。80字以内、標準語、絵文字なし。ミッションの文だけを出力。
SYS;
    $text = llm_text($system, [['role' => 'user', 'parts' => [['text' => "今週（{$week}）のミッションをください。"]]]], 200);
    if ($text === null) return null;
    $text = mb_substr(trim($text), 0, 200);
    [$a, $b] = pair_ids($me, $other);
    $pdo->prepare('UPDATE pairs SET mission_week = :w, mission = :t WHERE a_id = :a AND b_id = :b')
        ->execute([':w' => $week, ':t' => $text, ':a' => $a, ':b' => $b]);
    return $text;
}
