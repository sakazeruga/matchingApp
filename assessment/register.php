<?php
declare(strict_types=1);
require_once __DIR__ . '/flow_lib.php';
require_once __DIR__ . '/flow_ui.php';

$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$id) { http_response_code(400); exit('申請IDが必要です。'); }
flow_require_applicant($id);

$pdo = get_pdo();
$s = screening_get($pdo, $id);
if ($s['stage'] !== 'passed') {
    header('Location: ' . flow_url($s['stage'], $id));
    exit;
}

// 招待制：診断に通っても、運営が管理画面で承認するまで、会員は作らない（デモIDは対象外）
$ap = $pdo->prepare('SELECT member_approved FROM applicants WHERE id = :id');
$ap->execute([':id' => $id]);
if ((int)$ap->fetchColumn() !== 1 && !member_demo($id)) {
    ui_head('承認待ち');
    ?>
<div class="card">
    <span class="badge" style="background:#e67e22">承認待ち</span>
    <h1>診断は、ここまで完了しました</h1>
    <p><?= h($s['nickname']) ?>さん、診断お疲れさまでした。本登録は、運営の承認が済んでからになります。</p>
    <p>承認ができたら、このページから本登録に進めます。しばらくしてから、<b>同じブラウザで</b>このページをもう一度開いてください。</p>
    <a class="btn-sub" href="register.php?id=<?= (int)$id ?>">もう一度確認する</a>
</div>
<?php
    ui_foot();
    exit;
}

$report  = latest_report($pdo, $id);
$data    = $report['data'] ?? [];
$profile = $data['profile'] ?? [];
$ages    = ['20代前半', '20代後半', '30代前半', '30代後半', '40代前半', '40代後半', '50代以上'];

$default_bio     = trim(($profile['personality'] ?? '') . ' ' . ($profile['features'] ?? ''));
$default_seeking = (string)($profile['seeking'] ?? '');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $pw      = (string)($_POST['password'] ?? '');
    $pw2     = (string)($_POST['password2'] ?? '');
    $age     = (string)($_POST['age_range'] ?? '');
    $area    = trim((string)($_POST['area'] ?? ''));
    $bio     = trim((string)($_POST['bio'] ?? ''));
    $seeking = trim((string)($_POST['seeking'] ?? ''));

    $err = null;
    if (strlen($pw) < 8)                                $err = 'パスワードは8文字以上にしてください。';
    elseif ($pw !== $pw2)                               $err = 'パスワードが一致しません。';
    elseif (!in_array($age, $ages, true))               $err = '年代を選んでください。';
    elseif ($area === '' || mb_strlen($area) > 50)      $err = 'お住まいのエリアを50文字以内で入力してください。';
    elseif (mb_strlen($bio) < 10 || mb_strlen($bio) > 500) $err = '自己紹介は10〜500文字で入力してください。';
    elseif (mb_strlen($seeking) > 300)                  $err = '望む相手は300文字以内で入力してください。';

    if ($err === null && !is_debug_nick((string)$s['nickname'])) {
        $dup = $pdo->prepare('SELECT 1 FROM members m JOIN applicants a ON a.id = m.applicant_id WHERE a.email = :e AND a.id <> :id AND a.nickname NOT LIKE :dbg LIMIT 1');
        $dup->execute([':e' => $s['email'], ':id' => $id, ':dbg' => str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], DEBUG_NICK_PREFIX) . '%']);
        if ($dup->fetchColumn()) $err = 'このメールアドレスは、すでに会員登録されています。';
    }

    if ($err !== null) {
        ui_set_flash(false, $err);
        header('Location: register.php?id=' . $id);
        exit;
    }

    $traits = json_encode([
        'grade'       => $s['grade'],
        'personality' => $profile['personality'] ?? '',
        'features'    => $profile['features'] ?? '',
        'seeking'     => $profile['seeking'] ?? '',
        'strengths'   => $data['strengths'] ?? [],
    ], JSON_UNESCAPED_UNICODE);

    $pdo->prepare(
        'INSERT INTO members (applicant_id, password_hash, age_range, area, bio, seeking, traits)
         VALUES (:id, :pw, :age, :area, :bio, :seek, :traits)
         ON DUPLICATE KEY UPDATE password_hash = VALUES(password_hash), age_range = VALUES(age_range), area = VALUES(area),
                                 bio = VALUES(bio), seeking = VALUES(seeking), traits = VALUES(traits)'
    )->execute([
        ':id' => $id, ':pw' => password_hash($pw, PASSWORD_DEFAULT), ':age' => $age, ':area' => $area,
        ':bio' => $bio, ':seek' => $seeking, ':traits' => $traits,
    ]);
    screening_update($pdo, $id, ['stage' => 'registered']);
    try {
        $pdo->prepare("UPDATE results SET status = 'approved' WHERE applicant_id = :id")->execute([':id' => $id]);
    } catch (Throwable $e) {
        error_log('results approve error: ' . $e->getMessage());
    }

    session_regenerate_id(true);
    $_SESSION['applicant_id'] = $id;
    $_SESSION['member_id']    = $id;
    header('Location: ../app/index.php');
    exit;
}

$token = csrf_token();
ui_head('本登録');
?>
<div class="card">
<?php ui_flash(); ?>
    <span class="badge" style="background:#27ae60">診断結果：合格</span>
    <h1>本登録に進めます</h1>
    <p><?= h($s['nickname']) ?>さん、診断お疲れさまでした。本登録の手続きに進みましょう。</p>
<?php if (!empty($data['strengths'])): ?>
    <div class="note"><strong>はれるから見た、あなたの良いところ</strong><br><?= h(implode('／', $data['strengths'])) ?></div>
<?php endif; ?>

    <form method="post">
        <input type="hidden" name="csrf_token" value="<?= h($token) ?>">

        <label class="lbl" for="password">パスワード（8文字以上）</label>
        <input type="password" id="password" name="password" minlength="8" required autocomplete="new-password">
        <label class="lbl" for="password2">パスワード（確認）</label>
        <input type="password" id="password2" name="password2" minlength="8" required autocomplete="new-password">
        <p style="font-size:.78rem;color:#888;margin-top:.4rem">ログインには、申請時のメールアドレスとこのパスワードを使います。</p>

        <label class="lbl" for="age_range">年代</label>
        <select id="age_range" name="age_range" required>
            <option value="">選んでください</option>
<?php foreach ($ages as $a): ?>
            <option value="<?= h($a) ?>"><?= h($a) ?></option>
<?php endforeach; ?>
        </select>

        <label class="lbl" for="area">お住まいのエリア</label>
        <input type="text" id="area" name="area" maxlength="50" required placeholder="例：東京都">

        <label class="lbl" for="bio">自己紹介（はれるがまとめた案です。自由に直してください）</label>
        <textarea id="bio" name="bio" maxlength="500" required><?= h($default_bio) ?></textarea>

        <label class="lbl" for="seeking">望む相手・関係</label>
        <textarea id="seeking" name="seeking" maxlength="300" style="min-height:80px"><?= h($default_seeking) ?></textarea>

        <p style="font-size:.78rem;color:#888;margin:.8rem 0">顔写真の登録はありません。プロフィールは、登録済みの異性の会員にだけ表示されます。</p>
        <button class="btn" type="submit">本登録する</button>
    </form>
<?php if (member_demo($id)): ?>
    <a class="btn-sub" href="flow.php?id=<?= (int)$id ?>&reset=1" onclick="return confirm('デモの進行状況をすべてリセットします。よろしいですか？')">［デモ］最初からやり直す</a>
<?php endif; ?>
</div>
<?php ui_foot();
