<?php
declare(strict_types=1);
require_once __DIR__ . '/flow_lib.php';
require_once __DIR__ . '/flow_ui.php';

$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$id) { http_response_code(400); exit('申請IDが必要です。'); }
flow_require_applicant($id);

$pdo = get_pdo();
$s = screening_get($pdo, $id);
if (!in_array($s['stage'], ['gray', 'out'], true)) {
    header('Location: ' . flow_url($s['stage'], $id));
    exit;
}

$grade  = $s['stage'] === 'out' ? 'C' : 'B';
$report = latest_report($pdo, $id);
$data   = $report['data'] ?? [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    if ($grade === 'C' && ($_POST['agree'] ?? '') !== '1') {
        ui_set_flash(false, '内容をご確認のうえ、チェックを入れてください。');
        header('Location: paywall.php?id=' . $id);
        exit;
    }
    // デモ：課金処理は行わず、有料会員として育成工程へ進める
    screening_update($pdo, $id, ['paid' => 1, 'stage' => 'program']);
    header('Location: program.php?id=' . $id);
    exit;
}

$token = csrf_token();
ui_head($grade === 'C' ? '重要なお知らせ' : '有料会員のご案内');
?>
<div class="card">
<?php ui_flash(); ?>
<?php if ($grade === 'B'): ?>
    <span class="badge" style="background:#e67e22">診断結果：あと一歩</span>
    <h1>本登録の前に、一緒に整えませんか</h1>
    <p>診断の結果、本登録の前に、もう少し深く見ておきたい点が見つかりました。<br>改善できる見込みは十分にあります。</p>
<?php else: ?>
    <span class="badge" style="background:#c0392b">診断結果：重要なお知らせ</span>
    <h1>このままでは、本登録をお約束できません</h1>
    <div class="note warn">
        自己申告のスコアと、対話から見えたあなたの実像に、<strong>大きなズレ</strong>がありました。<br>
        コンサルプログラムを受けていただいても、<strong>本登録を保証するものではありません</strong>。
    </div>
<?php endif; ?>

<?php if (!empty($data['summary'])): ?>
    <h2>診断の要約</h2>
    <p><?= nl2br(h($data['summary'])) ?></p>
<?php endif; ?>
<?php if (!empty($data['concerns'])): ?>
    <h2>見ておきたい点</h2>
    <ul><?php foreach ($data['concerns'] as $c): ?><li><?= h($c) ?></li><?php endforeach; ?></ul>
<?php endif; ?>

    <h2>コンサルプログラムについて</h2>
    <ul>
        <li>雨雲はれると一緒に、4つの課題に取り組みます。書いた内容には、はれるがフィードバックを返します。</li>
        <li>すべての課題を終えたら、もう一度、はれると対話（再診断）をします。</li>
        <li>再診断で合格となれば、本登録に進めます。</li>
        <li>有料会員のあいだの会話・課題の内容は、プライバシーが保護された環境で扱われ、AIの学習・改善には使われません。</li>
        <li>今回はデモのため、課金処理は行われません。</li>
    </ul>

    <form method="post">
        <input type="hidden" name="csrf_token" value="<?= h($token) ?>">
<?php if ($grade === 'C'): ?>
        <label style="display:flex;gap:.6rem;align-items:flex-start;font-size:.88rem;line-height:1.6;margin:1rem 0">
            <input type="checkbox" name="agree" value="1" style="margin-top:.3rem">
            <span>上記を理解したうえで、本登録が保証されないことに同意し、有料会員としてプログラムを始めます。</span>
        </label>
<?php endif; ?>
        <button class="btn" type="submit">有料会員になってプログラムを始める（デモ）</button>
    </form>
    <a class="btn-sub" href="../index.php">いまはやめる</a>
<?php if (member_demo($id)): ?>
    <a class="btn-sub" href="flow.php?id=<?= (int)$id ?>&reset=1" onclick="return confirm('デモの進行状況をすべてリセットします。よろしいですか？')">［デモ］最初からやり直す</a>
<?php endif; ?>
</div>
<?php ui_foot();
