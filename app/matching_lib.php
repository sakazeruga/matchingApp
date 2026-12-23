<?php
declare(strict_types=1);
// マッチング（女性が選ぶ「今週の3人」→ 気になる → 男性が72時間以内に1通）の DB まわり。
// 決まった式・判定は matching_core.php（DB を使わない）。lib.php から読み込む。
//
// 大事な約束：スイッチ（matching_enabled）が off、または migration_v4_matching.sql が未実行のときは、
// どの関数も「新しい流れは無い」と答え、既存の画面・動きを一切変えない。
require_once __DIR__ . '/matching_core.php';

if (!defined('MATCHING_MAN_OPEN_MAX')) define('MATCHING_MAN_OPEN_MAX', 2);  // 男性が同時に待たされる「気になる」の数の上限（人気の男性に集中しないように）

// ---------------------------------------------------------------- スイッチと移行の確認

/** admin_settings の値（無い・読めない時は $default） */
function matching_setting(PDO $pdo, string $k, ?string $default = null): ?string
{
    try {
        $st = $pdo->prepare('SELECT v FROM admin_settings WHERE k = :k');
        $st->execute([':k' => $k]);
        $v = $st->fetchColumn();
        return $v === false ? $default : (string)$v;
    } catch (Throwable $e) {
        return $default;
    }
}

function matching_setting_set(PDO $pdo, string $k, string $v): void
{
    $pdo->prepare('INSERT INTO admin_settings (k, v) VALUES (:k, :v) ON DUPLICATE KEY UPDATE v = VALUES(v)')->execute([':k' => $k, ':v' => $v]);
}

/** 機能全体のスイッチ。管理画面の設定があればそれ、無ければ定数 MATCHING_ENABLED（既定 off） */
function matching_enabled(PDO $pdo): bool
{
    $v = matching_setting($pdo, 'matching_enabled');
    return $v === null ? (bool)MATCHING_ENABLED : $v === '1';
}

/** 関係者でない会員のプールを動かすか（既定 off。届出・法の確認が済むまで開けない） */
function matching_general_open(PDO $pdo): bool
{
    $v = matching_setting($pdo, 'matching_general');
    return $v === null ? (bool)MATCHING_GENERAL_POOL : $v === '1';
}

/** migration_v4_matching.sql が流れているか（新しい列・表が揃っているか）。無ければ、スイッチが on でも何もしない */
function matching_schema_ready(PDO $pdo): bool
{
    static $ready = null;
    if ($ready !== null) return $ready;
    try {
        $n = 0;
        foreach (['age_verified_at', 'flag_cleared_at', 'priorities'] as $c) {
            $st = $pdo->query("SHOW COLUMNS FROM members LIKE '" . $c . "'");
            if ($st && $st->fetch()) $n++;
        }
        $t = $pdo->query("SHOW TABLES LIKE 'introductions'");
        $ready = $n === 3 && $t && $t->fetch() !== false;
    } catch (Throwable $e) {
        $ready = false;
    }
    return $ready;
}

// ---------------------------------------------------------------- 会員ごとの関門

/** 関門の材料（無ければ null）。要注意フラグ・通報の中身は、ここから外へ出さない */
function matching_facts(PDO $pdo, int $id): ?array
{
    $st = $pdo->prepare(
        "SELECT a.is_related, m.suspended, m.age_verified_at, m.flag_cleared_at, m.priorities, m.area, m.age_range,
                (SELECT COUNT(*) FROM assessment_scores s WHERE s.applicant_id = m.applicant_id AND s.has_warning = 1) AS warns,
                (SELECT COUNT(*) FROM reports r WHERE r.reported_id = m.applicant_id AND r.status = 'open') AS reps
         FROM members m JOIN applicants a ON a.id = m.applicant_id WHERE m.applicant_id = :id"
    );
    $st->execute([':id' => $id]);
    return $st->fetch() ?: null;
}

/**
 * この会員の関門の状態：'off' | 'closed' | 'suspended' | 'age_unverified' | 'hold' | 'ok'
 * 'off'・'closed' は、新しい流れの外（今のままの動き）。DB エラーのときも安全側（'off'）。
 */
function matching_gate(PDO $pdo, int $id): string
{
    static $cache = [];
    if (isset($cache[$id])) return $cache[$id];
    try {
        $enabled = matching_enabled($pdo);
        $ready   = $enabled && matching_schema_ready($pdo);
        if (!$ready) return $cache[$id] = 'off';
        $f = matching_facts($pdo, $id);
        if (!$f) return $cache[$id] = 'off';
        return $cache[$id] = matching_gate_state([
            'enabled' => true, 'schema_ok' => true,
            'is_related' => (int)$f['is_related'] === 1, 'general_open' => matching_general_open($pdo),
            'suspended' => (int)$f['suspended'] === 1,
            'age_verified' => $f['age_verified_at'] !== null,
            // 要注意（運営の確認待ち）。育成の再診断で新しい警告が出て、まだ確認されていない場合も、確認待ちに戻す（スイッチ growth_enabled が off のときは false）
            'flag_hold' => ((int)$f['warns'] > 0 && $f['flag_cleared_at'] === null)
                           || (function_exists('growth_retest_hold') && growth_retest_hold($pdo, $id)),
            'reported_hold' => (int)$f['reps'] > 0,
        ]);
    } catch (Throwable $e) {
        error_log('matching_gate: ' . $e->getMessage());
        return 'off';
    }
}

/** 新しい流れの中にいる会員か（入れない理由があっても、流れの中にはいる） */
function matching_new_flow(PDO $pdo, int $id): bool
{
    return !in_array(matching_gate($pdo, $id), ['off', 'closed'], true);
}

/** 上の流れの中で、実際にマッチングの操作ができる会員か */
function matching_ok(PDO $pdo, int $id): bool
{
    return matching_gate($pdo, $id) === 'ok';
}

// ---------------------------------------------------------------- 大切にしたい力（女性の入力）

/** @return string[] 保存済みの力のキー（無ければ空） */
function matching_priorities(array $facts): array
{
    $p = matching_parse_priorities((string)($facts['priorities'] ?? ''), array_keys(STUDION_POWERS), MATCHING_PRIORITY_COUNT);
    return $p ?? [];
}

// ---------------------------------------------------------------- 今週の紹介の作成

/** 紹介の候補になる男性（同じプール＝関係者どうし／一般どうしだけ）。要注意（未確認）・通報中・停止・年齢未確認・交際中は入れない */
function matching_men_pool(PDO $pdo, int $is_related): array
{
    $st = $pdo->prepare(
        "SELECT m.applicant_id AS id, a.nickname, m.age_range, m.area, m.bio, m.seeking, m.traits
         FROM members m JOIN applicants a ON a.id = m.applicant_id
         WHERE a.gender = 'male' AND m.suspended = 0 AND m.age_verified_at IS NOT NULL AND a.is_related = :rel
           AND (m.flag_cleared_at IS NOT NULL OR NOT EXISTS (SELECT 1 FROM assessment_scores s WHERE s.applicant_id = m.applicant_id AND s.has_warning = 1))
           AND NOT EXISTS (SELECT 1 FROM reports r WHERE r.reported_id = m.applicant_id AND r.status = 'open')"
        . app_taken_sql($pdo, 0, 'm.applicant_id') . ' ORDER BY m.applicant_id'
    );
    $st->execute([':rel' => $is_related]);
    $men = [];
    foreach ($st->fetchAll() as $r) {
        $id = (int)$r['id'];
        if (function_exists('growth_retest_hold') && growth_retest_hold($pdo, $id)) continue;   // 再診断の警告が未確認の人は、紹介に出さない
        $meters = studion_meters($pdo, $id);
        $r['points'] = []; $r['solved_by'] = [];
        foreach ($meters as $k => $m) { $r['points'][$k] = (int)$m['points']; $r['solved_by'][$k] = (int)$m['solved']; }
        $r['rating'] = member_rating($pdo, $id, $r);
        $men[$id] = $r;
    }
    return $men;
}

/** 今週すでに出した女性の数（男性ごと） */
function matching_exposure(PDO $pdo, string $week): array
{
    $st = $pdo->prepare('SELECT man_id, COUNT(*) AS c FROM introductions WHERE week_key = :w GROUP BY man_id');
    $st->execute([':w' => $week]);
    $out = [];
    foreach ($st->fetchAll() as $r) $out[(int)$r['man_id']] = (int)$r['c'];
    return $out;
}

/**
 * 1人の女性の「今週の紹介」を、足りない分だけ作る。作った数を返す。
 * 条件：関門が 'ok'、大切にしたい力が3つ入力済み。同じ週に作る行は UNIQUE で重ならない。
 * @param array $men matching_men_pool の結果（女性と同じプール）
 * @param array $exposure 今週の男性ごとの露出数（作るたびに更新する）
 */
function matching_generate_for_woman(PDO $pdo, int $wid, string $week, array $men, array &$exposure): int
{
    if (!matching_ok($pdo, $wid)) return 0;
    $f = matching_facts($pdo, $wid);
    $g = $pdo->prepare('SELECT gender FROM applicants WHERE id = :id');
    $g->execute([':id' => $wid]);
    if (!$f || $g->fetchColumn() !== 'female') return 0;
    $prio = matching_priorities($f);
    if (count($prio) !== MATCHING_PRIORITY_COUNT) return 0;
    if (member_partner($pdo, $wid) !== null) return 0;

    $st = $pdo->prepare('SELECT man_id, week_key, status FROM introductions WHERE woman_id = :w');
    $st->execute([':w' => $wid]);
    $this_week = 0; $seen = []; $later = [];
    foreach ($st->fetchAll() as $r) {
        $mid = (int)$r['man_id'];
        if ($r['week_key'] === $week) { $this_week++; $seen[$mid] = true; continue; }
        if ($r['status'] === 'later') { $later[$mid] = true; continue; }   // 「あとで」は、もう一度出せる（減点つき）
        $seen[$mid] = true;                                                 // 一度出した人は、出さない
    }
    $need = MATCHING_WEEKLY_COUNT - $this_week;
    if ($need <= 0) return 0;

    $all_points = [];
    foreach ($men as $m) {
        foreach (array_keys(STUDION_POWERS) as $k) $all_points[$k][] = (int)($m['points'][$k] ?? 0);
    }
    $scored = [];
    foreach ($men as $mid => $m) {
        if (isset($seen[$mid]) || app_is_blocked($pdo, $wid, (int)$mid)) continue;
        $sc = matching_score(
            $prio, $m['points'], $all_points,
            (int)($m['rating']['habit_streak'] ?? 0), (int)($m['rating']['steps'] ?? 0),
            (string)$m['area'] !== '' && (string)$m['area'] === (string)$f['area'],
            (string)$m['age_range'] !== '' && (string)$m['age_range'] === (string)$f['age_range'],
            isset($later[$mid])
        );
        $scored[] = ['id' => (int)$mid, 'total' => $sc['total'], 'parts' => $sc['parts']];
    }
    $picked = matching_pick($scored, $exposure, $need, MATCHING_EXPOSURE_MAX);
    $by_id = [];
    foreach ($scored as $s) $by_id[$s['id']] = $s;

    $ins = $pdo->prepare('INSERT IGNORE INTO introductions (woman_id, man_id, week_key, rank_no, score_parts) VALUES (:w, :m, :wk, :r, :p)');
    $made = 0;
    foreach ($picked as $i => $mid) {
        $parts = ['total' => $by_id[$mid]['total']] + $by_id[$mid]['parts'];
        $ins->execute([':w' => $wid, ':m' => $mid, ':wk' => $week, ':r' => $this_week + $i + 1, ':p' => json_encode($parts, JSON_UNESCAPED_UNICODE)]);
        if ($ins->rowCount() === 1) { $made++; $exposure[$mid] = ($exposure[$mid] ?? 0) + 1; }
    }
    return $made;
}

/** 全員分を作る（管理画面の操作用）。返り値：作った紹介の数 */
function matching_generate_all(PDO $pdo, string $week): int
{
    $women = $pdo->query("SELECT m.applicant_id AS id, a.is_related FROM members m JOIN applicants a ON a.id = m.applicant_id WHERE a.gender = 'female' ORDER BY m.applicant_id")->fetchAll();
    $pools = [];
    $exposure = matching_exposure($pdo, $week);
    $made = 0;
    foreach ($women as $w) {
        $rel = (int)$w['is_related'];
        $pools[$rel] ??= matching_men_pool($pdo, $rel);
        $made += matching_generate_for_woman($pdo, (int)$w['id'], $week, $pools[$rel], $exposure);
    }
    return $made;
}

/** 女性が開いたとき、今週の分がまだ1件も無ければ作る（週に1回の確定） */
function matching_ensure_week(PDO $pdo, int $wid, string $week): void
{
    $st = $pdo->prepare('SELECT COUNT(*) FROM introductions WHERE woman_id = :w AND week_key = :wk');
    $st->execute([':w' => $wid, ':wk' => $week]);
    if ((int)$st->fetchColumn() > 0) return;
    $f = matching_facts($pdo, $wid);
    if (!$f) return;
    $men = matching_men_pool($pdo, (int)$f['is_related']);
    $exposure = matching_exposure($pdo, $week);
    matching_generate_for_woman($pdo, $wid, $week, $men, $exposure);
}

// ---------------------------------------------------------------- 気になる・期限

/** 期限（72時間）を過ぎた「気になる」を失効にする。返り値：失効にした数 */
function matching_expire(PDO $pdo): int
{
    $st = $pdo->prepare("UPDATE introductions SET status = 'expired', decided_at = NOW() WHERE status = 'interested' AND expires_at IS NOT NULL AND expires_at <= NOW()");
    $st->execute();
    return $st->rowCount();
}

/** 男性に届いている「気になる」（期限内のもの）。女性のプロフィールの公開部分だけ */
function matching_invites_for_man(PDO $pdo, int $mid): array
{
    $st = $pdo->prepare(
        "SELECT i.id, i.woman_id, i.expires_at, a.nickname, m.age_range, m.area, m.bio, m.seeking
         FROM introductions i JOIN members m ON m.applicant_id = i.woman_id JOIN applicants a ON a.id = i.woman_id
         WHERE i.man_id = :m AND i.status = 'interested' AND i.expires_at > NOW() AND m.suspended = 0"
        . app_hidden_sql($pdo, $mid, 'i.woman_id') . ' ORDER BY i.expires_at'
    );
    $st->execute([':m' => $mid]);
    return $st->fetchAll();
}

/** ヘッダーの数字用。新しい流れの外・エラーのときは 0 */
function matching_invite_count(PDO $pdo, array $me): int
{
    $id = (int)$me['applicant_id'];
    if ($me['gender'] !== 'male' || !matching_ok($pdo, $id)) return 0;
    try {
        return count(matching_invites_for_man($pdo, $id));
    } catch (Throwable $e) {
        return 0;
    }
}

/** 男性が、いま待たされている「気になる」の数（期限内） */
function matching_man_open_count(PDO $pdo, int $mid): int
{
    $st = $pdo->prepare("SELECT COUNT(*) FROM introductions WHERE man_id = :m AND status = 'interested' AND expires_at > NOW()");
    $st->execute([':m' => $mid]);
    return (int)$st->fetchColumn();
}

/**
 * 男性が「気になる」に応えて1通書く。成功なら null、失敗なら会員に見せる文を返す。
 * 最初のメッセージ（approaches）に入れ、紹介の行を 'written' にする。期限切れ・二重送信は SQL の条件で防ぐ。
 */
function matching_man_send(PDO $pdo, int $mid, int $intro_id, string $body): ?string
{
    if (!matching_ok($pdo, $mid)) return matching_gate_message(matching_gate($pdo, $mid)) ?: 'いまは送れません。';
    $len = mb_strlen($body);
    if ($len < APPROACH_MIN_CHARS) return '最初のメッセージは、' . APPROACH_MIN_CHARS . '文字以上で書いてください。相手のプロフィールで気になったことに触れると、返事をもらいやすくなります。';
    if ($len > APPROACH_MAX_CHARS) return '最初のメッセージは、' . APPROACH_MAX_CHARS . '文字以内にしてください。';

    $st = $pdo->prepare("SELECT * FROM introductions WHERE id = :id AND man_id = :m");
    $st->execute([':id' => $intro_id, ':m' => $mid]);
    $in = $st->fetch();
    if (!$in) return 'この「気になる」は見つかりませんでした。';
    $wid = (int)$in['woman_id'];
    if ($in['status'] === 'expired' || ($in['status'] === 'interested' && matching_is_expired((string)$in['expires_at'], time()))) {
        return '期限（' . MATCHING_WRITE_HOURS . '時間）を過ぎたため、送れなくなりました。';
    }
    if ($in['status'] !== 'interested') return 'この「気になる」には、すでに対応しています。';
    if (app_is_blocked($pdo, $mid, $wid) || member_partner($pdo, $mid) !== null || member_partner($pdo, $wid) !== null || !matching_ok($pdo, $wid)) {
        return 'いまは、この方にメッセージを送れません。';
    }
    if (approach_between($pdo, $mid, $wid)) return 'この方には、すでに最初のメッセージを送っています。';

    $pdo->beginTransaction();
    try {
        $up = $pdo->prepare("UPDATE introductions SET status = 'written', decided_at = NOW() WHERE id = :id AND man_id = :m AND status = 'interested' AND expires_at > NOW()");
        $up->execute([':id' => $intro_id, ':m' => $mid]);
        if ($up->rowCount() !== 1) { $pdo->rollBack(); return '期限を過ぎたか、すでに対応済みです。'; }
        $pdo->prepare('INSERT INTO approaches (from_id, to_id, body) VALUES (:f, :t, :b)')->execute([':f' => $mid, ':t' => $wid, ':b' => $body]);
        $pdo->prepare('UPDATE introductions SET approach_id = :a WHERE id = :id')->execute([':a' => (int)$pdo->lastInsertId(), ':id' => $intro_id]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('matching_man_send: ' . $e->getMessage());
        return '送れませんでした。しばらくしてから、もう一度お試しください。';
    }
    return null;
}

// ---------------------------------------------------------------- はれるの助言

/**
 * 1通目の下書きへの助言（代筆はしない）。失敗したら null。
 * AIに渡すのは、相手の自己紹介・望む相手・エリア・年代と、下書きだけ。点・要注意・本名は渡さない。
 */
function matching_first_message_advice(PDO $pdo, int $woman_id, string $draft): ?string
{
    $st = $pdo->prepare('SELECT a.nickname, m.age_range, m.area, m.bio, m.seeking FROM members m JOIN applicants a ON a.id = m.applicant_id WHERE m.applicant_id = :id');
    $st->execute([':id' => $woman_id]);
    $w = $st->fetch();
    if (!$w) return null;
    $system = <<<SYS
あなたは「雨雲はれる」というAIキャラクターです。男性が、気になると言ってくれた女性に送る「最初の1通」を書こうとしています。
代筆はしません。下書きを読んで、返事をもらいやすくなる助言を、やさしい標準語で、3点以内・合計200字以内で出します。
視点：(1)相手のプロフィールのどこに触れると良いか (2)質問を1つ入れる (3)長すぎ・自分の話ばかり・定型文に見えないか。
下書きが空なら、書き出しの考え方だけを伝えてください。相手の評価・点数・順位は言いません。絵文字なし。
SYS;
    $user = "【相手のプロフィール】\nニックネーム: {$w['nickname']}／{$w['age_range']}／{$w['area']}\n自己紹介: "
          . mb_substr((string)$w['bio'], 0, 300) . "\n望む相手: " . mb_substr((string)$w['seeking'], 0, 200)
          . "\n\n【下書き】\n" . mb_substr($draft, 0, 500);
    $t = llm_text($system, [['role' => 'user', 'parts' => [['text' => $user]]]], 500);
    return $t === null ? null : mb_substr(trim($t), 0, 400);
}

// ---------------------------------------------------------------- マッチ後の声かけ

/** チャットの上に出す、はれるの声かけ（新しい流れの 'ok' の会員だけ。無ければ null） */
function matching_chat_nudge_for(PDO $pdo, int $me, int $other): ?array
{
    if (!matching_ok($pdo, $me)) return null;
    try {
        $st = $pdo->prepare(
            'SELECT COUNT(*) AS c, MIN(created_at) AS first_at, MAX(created_at) AS last_at FROM messages
             WHERE (from_id = :a AND to_id = :b) OR (from_id = :b2 AND to_id = :a2)'
        );
        $st->execute([':a' => $me, ':b' => $other, ':b2' => $other, ':a2' => $me]);
        $r = $st->fetch();
        [$x, $y] = pair_ids($me, $other);
        $d = $pdo->prepare('SELECT COUNT(*) FROM dates WHERE a_id = :a AND b_id = :b');
        $d->execute([':a' => $x, ':b' => $y]);
        return matching_chat_nudge([
            'msg_count' => (int)$r['c'], 'first_at' => $r['first_at'], 'last_at' => $r['last_at'],
            'has_date' => (int)$d->fetchColumn() > 0, 'now' => time(),
        ]);
    } catch (Throwable $e) {
        return null;
    }
}
