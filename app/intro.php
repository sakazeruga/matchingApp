<?php
declare(strict_types=1);
// 女性の「今週の紹介」：大切にしたい力の入力、毎週の最大3人、気になる／見送る／あとで。
// マッチングのスイッチが off・未移行・プール外のときは、この画面は無いものとして、ホームへ戻す。
require_once __DIR__ . '/lib.php';

$pdo = get_pdo();
$me  = app_require_login($pdo);
$mid = (int)$me['applicant_id'];

if ($me['gender'] !== 'female' || !matching_new_flow($pdo, $mid)) { header('Location: index.php'); exit; }
$gate = matching_gate($pdo, $mid);
$week = matching_week_key();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    app_verify_csrf();
    $action = (string)($_POST['action'] ?? '');
    if ($gate !== 'ok') {
        app_set_flash(false, matching_gate_message($gate) ?: 'いまは操作できません。');
    } elseif ($action === 'save_priorities') {
        $p = matching_parse_priorities((array)($_POST['powers'] ?? []), array_keys(STUDION_POWERS), MATCHING_PRIORITY_COUNT);
        if ($p === null) {
            app_set_flash(false, '大切にしたい力を、ちょうど' . MATCHING_PRIORITY_COUNT . 'つ選んでください。');
        } else {
            $pdo->prepare('UPDATE members SET priorities = :p WHERE applicant_id = :id')->execute([':p' => implode(',', $p), ':id' => $mid]);
            app_set_flash(true, '保存しました。');
        }
    } elseif (in_array($action, ['interested', 'passed', 'later'], true)) {
        $iid = (int)($_POST['intro'] ?? 0);
        $st = $pdo->prepare("SELECT * FROM introductions WHERE id = :id AND woman_id = :w AND week_key = :wk AND status IN ('shown','later')");
        $st->execute([':id' => $iid, ':w' => $mid, ':wk' => $week]);
        $in = $st->fetch();
        if (!$in) {
            app_set_flash(false, 'この紹介は、すでに対応済みか、見つかりませんでした。');
        } elseif ($action === 'interested') {
            $man = (int)$in['man_id'];
            if (!matching_ok($pdo, $man) || app_is_blocked($pdo, $mid, $man) || member_partner($pdo, $mid) !== null || member_partner($pdo, $man) !== null) {
                app_set_flash(false, 'この方は、いまはご紹介できなくなりました。');
            } elseif (matching_man_open_count($pdo, $man) >= MATCHING_MAN_OPEN_MAX) {
                app_set_flash(false, 'この方は、いま他の方への返信の途中です。「あとで」にしておくと、次の週にもう一度ご紹介します。');
            } else {
                $up = $pdo->prepare(
                    "UPDATE introductions SET status = 'interested', interested_at = NOW(), decided_at = NOW(),
                            expires_at = DATE_ADD(NOW(), INTERVAL " . (int)MATCHING_WRITE_HOURS . " HOUR)
                     WHERE id = :id AND woman_id = :w AND status IN ('shown','later')"
                );
                $up->execute([':id' => $iid, ':w' => $mid]);
                app_set_flash(true, '「気になる」を伝えました。お相手が' . MATCHING_WRITE_HOURS . '時間以内に1通を書くと、「届いた」に表示されます。');
            }
        } else {
            $tag = (string)($_POST['pass_tag'] ?? '');
            $tag = isset(matching_pass_tags()[$tag]) ? $tag : null;
            $new = $action === 'passed' ? 'passed' : 'later';
            $pdo->prepare('UPDATE introductions SET status = :s, pass_tag = :t, decided_at = NOW() WHERE id = :id AND woman_id = :w AND status IN (\'shown\',\'later\')')
                ->execute([':s' => $new, ':t' => $action === 'passed' ? $tag : null, ':id' => $iid, ':w' => $mid]);
            app_set_flash(true, $action === 'passed' ? '見送りました。お相手には伝わりません。' : '「あとで」にしました。次の週に、もう一度ご紹介します。');
        }
    }
    header('Location: intro.php');
    exit;
}

$facts = matching_facts($pdo, $mid) ?: [];
$prio  = matching_priorities($facts);
$rows  = [];
if ($gate === 'ok' && count($prio) === MATCHING_PRIORITY_COUNT) {
    try {
        matching_expire($pdo);
        matching_ensure_week($pdo, $mid, $week);
    } catch (Throwable $e) {
        error_log('matching_ensure_week: ' . $e->getMessage());
    }
    $st = $pdo->prepare(
        'SELECT i.*, a.nickname, m.age_range, m.area, m.bio, m.traits
         FROM introductions i JOIN members m ON m.applicant_id = i.man_id JOIN applicants a ON a.id = i.man_id
         WHERE i.woman_id = :w AND i.week_key = :wk ORDER BY i.rank_no'
    );
    $st->execute([':w' => $mid, ':wk' => $week]);
    foreach ($st->fetchAll() as $r) {
        $open = in_array($r['status'], ['shown', 'later'], true);
        if ($open && (!matching_ok($pdo, (int)$r['man_id']) || app_is_blocked($pdo, $mid, (int)$r['man_id']))) continue;  // いまは出せない人は、見せない
        $rows[] = $r;
    }
}
$labels = STUDION_POWERS;

app_head('今週の紹介', $me, 'intro');
?>
<h1>今週の紹介</h1>
<?php app_flash(); ?>
<?php if ($gate !== 'ok'): ?>
    <div class="card"><p class="sub"><?= h(matching_gate_message($gate)) ?></p></div>
<?php else: ?>

<div class="panel">
    <h2>あなたが大切にしたい力（<?= MATCHING_PRIORITY_COUNT ?>つ）</h2>
    <form method="post">
        <input type="hidden" name="csrf" value="<?= h(app_csrf()) ?>">
        <input type="hidden" name="action" value="save_priorities">
<?php foreach ($labels as $k => $label): ?>
        <label style="display:inline-flex;gap:.4rem;align-items:center;margin:.25rem .8rem .25rem 0;font-size:.9rem">
            <input type="checkbox" name="powers[]" value="<?= h($k) ?>" style="width:auto" <?= in_array($k, $prio, true) ? 'checked' : '' ?>> <?= h($label) ?>
        </label>
<?php endforeach; ?>
        <div class="sub" style="margin-top:.4rem">パートナーに大切にしてほしい力を選んでください。紹介は、この選択をもとに、毎週月曜に決まります。いつでも変えられます（次の週から反映）。</div>
        <button class="btn sm" type="submit" style="margin-top:.6rem">保存する</button>
    </form>
</div>

<?php if (count($prio) !== MATCHING_PRIORITY_COUNT): ?>
    <div class="hint">大切にしたい力を選ぶと、今週の紹介が表示されます。</div>
<?php elseif (!$rows): ?>
    <div class="card"><p class="sub">いま、ご紹介できる方がいません。新しい方が増えたら、お知らせします。</p></div>
<?php else: ?>
    <p class="sub" style="margin:.3rem 0 .6rem">今週は <?= count($rows) ?>人をご紹介します（人数は、会員の状況によって変わります）。</p>
<?php endif; ?>

<?php foreach ($rows as $r):
    $man = (int)$r['man_id'];
    $rating = member_rating($pdo, $man, $r);
    $solved_by = [];
    foreach (studion_meters($pdo, $man) as $k => $mt) $solved_by[$k] = (int)$mt['solved'];
    $lines = matching_fact_lines($rating, $solved_by, $prio, $labels);
    $open = in_array($r['status'], ['shown', 'later'], true); ?>
    <div class="card">
        <a class="row" href="profile.php?id=<?= $man ?>" style="color:inherit;text-decoration:none">
            <?= app_avatar((string)$r['nickname'], $man) ?>
            <div style="flex:1;min-width:0">
                <div class="name"><?= h($r['nickname']) ?></div>
                <div class="meta"><?= h($r['age_range']) ?>・<?= h($r['area']) ?></div>
                <div class="bio"><?= h(mb_strimwidth((string)$r['bio'], 0, 140, '…')) ?></div>
            </div>
        </a>
        <div class="reason" style="background:#f4f1fc;color:#4a3d8f">
            <b>学んだ記録</b>（事実の記録です。相性や人柄を示すものではありません）
            <ul style="margin:.3rem 0 0 1.1rem">
<?php foreach ($lines as $ln): ?>
                <li><?= h($ln) ?></li>
<?php endforeach; ?>
            </ul>
        </div>
<?php if ($open): ?>
        <form method="post" style="margin-top:.7rem">
            <input type="hidden" name="csrf" value="<?= h(app_csrf()) ?>">
            <input type="hidden" name="intro" value="<?= (int)$r['id'] ?>">
            <div style="display:flex;gap:.5rem;flex-wrap:wrap">
                <button class="btn sm" type="submit" name="action" value="interested" style="flex:1">気になる</button>
                <button class="btn ghost sm" type="submit" name="action" value="later">あとで</button>
                <button class="btn ghost sm" type="submit" name="action" value="passed" onclick="return confirm('今回は見送ります。お相手には伝わりません。')">見送る</button>
            </div>
            <div class="sub" style="margin-top:.4rem">見送る理由（任意・あなたにだけ記録されます）：
                <select name="pass_tag" style="width:auto;display:inline-block;padding:.2rem .4rem;font-size:.8rem">
                    <option value="">選ばない</option>
<?php foreach (matching_pass_tags() as $tk => $tl): ?>
                    <option value="<?= h($tk) ?>"><?= h($tl) ?></option>
<?php endforeach; ?>
                </select>
            </div>
        </form>
<?php elseif ($r['status'] === 'interested'): ?>
        <p class="sub" style="margin-top:.6rem">「気になる」を伝えました。お相手の1通を待っています（<?= h(matching_remaining_label((string)$r['expires_at'], time())) ?>）。</p>
<?php elseif ($r['status'] === 'written'): ?>
        <a class="btn full sm" style="margin-top:.6rem" href="inbox.php">メッセージが届いています</a>
<?php elseif ($r['status'] === 'expired'): ?>
        <p class="sub" style="margin-top:.6rem">今回は、メッセージが届きませんでした。</p>
<?php elseif ($r['status'] === 'passed'): ?>
        <p class="sub" style="margin-top:.6rem">見送りました。</p>
<?php endif; ?>
    </div>
<?php endforeach; ?>
<?php endif; ?>
<?php app_foot();
