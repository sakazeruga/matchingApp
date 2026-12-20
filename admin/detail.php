<?php
declare(strict_types=1);
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/flag_lib.php';
require_once dirname(__DIR__) . '/assessment/short_lib.php';

$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$id) {
    header('Location: index.php');
    exit;
}

$pdo = get_pdo();

$stmt = $pdo->prepare(
    "SELECT a.id, a.nickname, a.email, a.submitted_at,
            a.is_related, a.member_approved, a.member_approved_at, ic.code AS invite_code,
            r.status, r.reject_reason, r.created_at AS result_at
     FROM applicants a
     JOIN results r ON r.applicant_id = a.id
     LEFT JOIN invite_codes ic ON ic.id = a.invite_code_id
     WHERE a.id = :id"
);
$stmt->execute([':id' => $id]);
$applicant = $stmt->fetch();

if (!$applicant) {
    header('Location: index.php');
    exit;
}

$stmt = $pdo->prepare(
    "SELECT question_id, answer FROM responses
     WHERE applicant_id = :id ORDER BY question_id"
);
$stmt->execute([':id' => $id]);
$responses = $stmt->fetchAll();

$response_map = [];
foreach ($responses as $r) {
    $response_map[(int)$r['question_id']] = $r['answer'];
}

// AIの検証レポート・進行状況（マイグレーション前でも画面が壊れないようにする）
$reports = [];
$screening = null;
$steps = [];
try {
    $rs = $pdo->prepare('SELECT round, grade, report, created_at FROM ai_reports WHERE applicant_id = :id ORDER BY id DESC');
    $rs->execute([':id' => $id]);
    foreach ($rs->fetchAll() as $r) {
        $r['data'] = json_decode((string)$r['report'], true) ?: [];
        $reports[] = $r;
    }
    $ss = $pdo->prepare('SELECT s.stage, s.grade, s.paid, s.round, a.gender FROM screening s JOIN applicants a ON a.id = s.applicant_id WHERE s.applicant_id = :id');
    $ss->execute([':id' => $id]);
    $screening = $ss->fetch() ?: null;
    $ps = $pdo->prepare('SELECT round, step_no, title, passed, attempts FROM program_steps WHERE applicant_id = :id ORDER BY round, step_no');
    $ps->execute([':id' => $id]);
    $steps = $ps->fetchAll();
} catch (Throwable $e) {
    error_log('admin detail report error: ' . $e->getMessage());
}

// 診断の点数と要注意フラグ（種類ごとに最新の回）
$assess = [];   // [type] => ['total'=>, 'at'=>, 'flags'=>[]]
try {
    $as = $pdo->prepare(
        'SELECT assessment_type, session_id, total_score, has_warning, warning_details, calculated_at
         FROM assessment_scores WHERE applicant_id = :id ORDER BY session_id'
    );
    $as->execute([':id' => $id]);
    foreach ($as->fetchAll() as $a) {
        $t = $a['assessment_type'];
        if (!isset($assess[$t]) || $assess[$t]['session'] !== (int)$a['session_id']) {
            // どの設問セットで答えたか（簡易25問か）を、保存された回答の question_id から判別する
            $qs = $pdo->prepare('SELECT question_id FROM assessment_responses WHERE session_id = :s');
            $qs->execute([':s' => (int)$a['session_id']]);
            $assess[$t] = [
                'set'     => short_detect_set($t, array_column($qs->fetchAll(), 'question_id')),
                'session' => (int)$a['session_id'],
                'total'   => (float)$a['total_score'],
                'at'      => (string)$a['calculated_at'],
                'flags'   => (int)$a['has_warning'] === 1 ? flag_details($a['warning_details']) : [],
            ];
        }
    }
} catch (Throwable $e) {
    error_log('admin detail report error: ' . $e->getMessage());
}
$stage_labels = [
    'assessment' => '査定中', 'dialog' => 'はれる対話中', 'passed' => '合格（本登録待ち）', 'gray' => '不合格B（有料案内待ち）',
    'out' => '不合格C（有料案内待ち）', 'program' => '育成工程中', 'registered' => '本登録済み',
];
$grade_colors = ['A' => '#27ae60', 'B' => '#e67e22', 'C' => '#c0392b'];

$token = admin_csrf_token();

$status_labels = [
    'pending'  => ['label' => '審査待ち', 'color' => '#e67e22'],
    'approved' => ['label' => '承認済み', 'color' => '#27ae60'],
    'rejected' => ['label' => '否認済み', 'color' => '#c0392b'],
];
$sl = $status_labels[$applicant['status']];

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);
?>
<!DOCTYPE html>
<html lang="ja">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>申請詳細 #<?= (int)$id ?> | 管理画面</title>
    <style>
        *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
        body { font-family: 'Hiragino Kaku Gothic ProN','Meiryo',sans-serif; background: #f0f4f8; color: #333; }
        .topbar {
            background: #2c3e50; color: #fff;
            padding: .8rem 1.5rem; display: flex;
            align-items: center; justify-content: space-between;
        }
        .topbar a { color: #aab; font-size: .85rem; text-decoration: none; }
        .topbar a:hover { color: #fff; }
        .topbar h1 { font-size: 1rem; }
        .container { max-width: 720px; margin: 1.5rem auto; padding: 0 1rem; }
        .flash {
            padding: .7rem 1rem; border-radius: 6px;
            margin-bottom: 1rem; font-size: .9rem;
        }
        .flash.success { background: #eafaf1; border: 1px solid #a9dfbf; color: #1e8449; }
        .flash.error   { background: #fdedec; border: 1px solid #f5b7b1; color: #922b21; }
        .card {
            background: #fff; border-radius: 10px;
            box-shadow: 0 1px 6px rgba(0,0,0,.07);
            padding: 1.5rem; margin-bottom: 1.2rem;
        }
        .card h2 { font-size: 1rem; color: #2c3e50; margin-bottom: 1rem;
                   padding-bottom: .5rem; border-bottom: 2px solid #eee; }
        .info-grid {
            display: grid; grid-template-columns: 140px 1fr;
            gap: .5rem 1rem; font-size: .9rem;
        }
        .info-grid dt { color: #888; }
        .info-grid dd { color: #333; word-break: break-all; }
        .badge {
            display: inline-block; padding: 2px 10px; border-radius: 12px;
            font-size: .82rem; font-weight: bold; color: #fff;
        }
        .qa-item { margin-bottom: 1.1rem; }
        .qa-item:last-child { margin-bottom: 0; }
        .q-label {
            font-size: .8rem; font-weight: bold;
            color: #fff; background: #2c3e50;
            display: inline-block; padding: 2px 8px;
            border-radius: 4px; margin-bottom: .3rem;
        }
        .q-text { font-size: .88rem; color: #555; margin-bottom: .3rem; }
        .a-text {
            background: #f8f9fb; border-left: 3px solid #4a90d9;
            padding: .5rem .8rem; border-radius: 0 4px 4px 0;
            font-size: .9rem; white-space: pre-wrap; word-break: break-word;
        }
        .actions { display: flex; gap: .8rem; flex-wrap: wrap; }
        .btn {
            padding: .6rem 1.4rem; border: none; border-radius: 6px;
            font-size: .95rem; cursor: pointer; transition: opacity .15s;
        }
        .btn:hover { opacity: .85; }
        .btn-approve { background: #27ae60; color: #fff; }
        .btn-reject  { background: #c0392b; color: #fff; }
        .danger-zone { border: 1px solid #f5b7b1; }
        .danger-text { font-size: .85rem; color: #922b21; margin-bottom: .8rem; line-height: 1.6; }
        .danger-label { display: block; font-size: .85rem; margin-bottom: .8rem; }
        .danger-label input { display: block; margin-top: .3rem; padding: .4rem .6rem; width: 10rem; border: 1px solid #ccc; border-radius: 6px; }
        .back { color: #2980b9; text-decoration: none; font-size: .88rem; }
        .back:hover { text-decoration: underline; }
    </style>
</head>
<body>
<div class="topbar">
    <h1>申請詳細 #<?= (int)$id ?></h1>
    <div style="display:flex;gap:1.2rem">
        <a href="index.php">← 一覧へ</a>
        <a href="logout.php">ログアウト</a>
    </div>
</div>
<div class="container">
    <?php if ($flash): ?>
    <div class="flash <?= h($flash['type']) ?>"><?= h($flash['message']) ?></div>
    <?php endif; ?>

    <!-- 基本情報 -->
    <div class="card">
        <h2>申請者情報</h2>
        <dl class="info-grid">
            <dt>ID</dt>
            <dd><?= (int)$applicant['id'] ?></dd>
            <dt>ニックネーム</dt>
            <dd><?= h($applicant['nickname']) ?></dd>
            <dt>メールアドレス</dt>
            <dd><?= h($applicant['email']) ?></dd>
            <dt>申請日時</dt>
            <dd><?= h($applicant['submitted_at']) ?></dd>
            <dt>使った合言葉</dt>
            <dd><?= $applicant['invite_code'] !== null ? '<code>' . h($applicant['invite_code']) . '</code>' : '（記録なし）' ?></dd>
            <dt>関係者</dt>
            <dd>
                <form method="post" action="applicant_flags.php" style="display:flex;gap:.8rem;align-items:center">
                    <input type="hidden" name="csrf_token" value="<?= h($token) ?>">
                    <input type="hidden" name="applicant_id" value="<?= (int)$id ?>">
                    <input type="hidden" name="action" value="set_related">
                    <label><input type="checkbox" name="is_related" value="1" <?= (int)$applicant['is_related'] ? 'checked' : '' ?>> 関係者（運営の身内・協力者など）</label>
                    <button class="btn" type="submit" style="padding:.25rem .8rem;font-size:.82rem;background:#2c3e50;color:#fff">保存</button>
                </form>
            </dd>
            <dt>ステータス</dt>
            <dd>
                <span class="badge" style="background:<?= $sl['color'] ?>">
                    <?= h($sl['label']) ?>
                </span>
            </dd>
            <?php if ($applicant['reject_reason']): ?>
            <dt>否認理由</dt>
            <dd><?= h($applicant['reject_reason']) ?></dd>
            <?php endif; ?>
        </dl>
    </div>

    <!-- 回答内容 -->
    <div class="card">
        <h2>回答内容</h2>
        <?php $qn = 0; foreach (questions_in_order() as $qid => $q): $qn++; ?>
        <div class="qa-item">
            <div class="q-label">Q<?= $qn ?></div>
            <div class="q-text"><?= h($q['text']) ?></div>
            <div class="a-text"><?= h($response_map[$qid] ?? '（未回答）') ?></div>
        </div>
        <?php endforeach; ?>
    </div>

    <!-- 進行状況・AI検証レポート -->
    <div class="card">
        <h2>進行状況</h2>
        <?php if ($screening): ?>
        <dl class="info-grid">
            <dt>性別</dt><dd><?= $screening['gender'] === 'female' ? '女性' : '男性' ?></dd>
            <dt>現在の段階</dt><dd><?= h($stage_labels[$screening['stage']] ?? $screening['stage']) ?></dd>
            <dt>有料会員</dt><dd><?= (int)$screening['paid'] ? 'はい' : 'いいえ' ?></dd>
            <dt>診断の回数</dt><dd><?= count($reports) ?>回</dd>
        </dl>
        <?php if ($steps): ?>
        <p style="font-size:.85rem;color:#555;margin-top:.8rem">育成工程：
            <?php foreach ($steps as $st): ?>
            <?= (int)$st['round'] ?>回目-課題<?= (int)$st['step_no'] ?><?= (int)$st['passed'] ? '✔' : '（未）' ?>
            <?php endforeach; ?>
        </p>
        <?php endif; ?>
        <?php else: ?>
        <p style="font-size:.88rem;color:#888">まだ審査の進行記録がありません。</p>
        <?php endif; ?>
    </div>

    <!-- 本登録の承認（招待制：承認するまで、本人は会員になれない） -->
    <div class="card">
        <h2>本登録の承認</h2>
        <?php $stg = $screening['stage'] ?? ''; ?>
        <?php if ((int)$applicant['member_approved'] === 1): ?>
        <p style="font-size:.9rem;margin-bottom:.8rem"><span class="badge" style="background:#27ae60">承認済み</span>
            <span style="font-size:.82rem;color:#666;margin-left:.5rem"><?= h((string)$applicant['member_approved_at']) ?></span></p>
        <?php if ($stg !== 'registered'): ?>
        <form method="post" action="applicant_flags.php" onsubmit="return confirm('承認を取り消しますか？')">
            <input type="hidden" name="csrf_token" value="<?= h($token) ?>">
            <input type="hidden" name="applicant_id" value="<?= (int)$id ?>">
            <input type="hidden" name="action" value="revoke_member">
            <button class="btn btn-reject" type="submit">承認を取り消す</button>
        </form>
        <?php else: ?>
        <p style="font-size:.82rem;color:#888">本登録は済んでいます。</p>
        <?php endif; ?>
        <?php elseif (in_array($stg, ['passed', 'gray', 'program'], true)): ?>
        <p style="margin-bottom:.8rem"><span class="badge" style="background:#e67e22">承認待ち</span></p>
        <p style="font-size:.85rem;color:#555;line-height:1.7;margin-bottom:.8rem">
            <?php if ($stg === 'passed'): ?>診断に通っています（判定A）。承認すると、本人が本登録に進めます。
            <?php else: ?>診断は B のままです。承認すると、運営の判断で「合格（本登録待ち）」に進め、本人が本登録に進めます。<?php endif; ?>
        </p>
        <form method="post" action="applicant_flags.php"
              onsubmit="return confirm('<?= $stg === 'passed' ? '本登録を承認しますか？' : '判定Bですが、運営の判断で承認し、本登録に進めます。よろしいですか？' ?>')">
            <input type="hidden" name="csrf_token" value="<?= h($token) ?>">
            <input type="hidden" name="applicant_id" value="<?= (int)$id ?>">
            <input type="hidden" name="action" value="approve_member">
            <button class="btn btn-approve" type="submit">本登録を承認する</button>
        </form>
        <?php else: ?>
        <p style="font-size:.85rem;color:#888">診断が終わっていない、または不合格（C）のため、承認の対象ではありません。</p>
        <?php endif; ?>
    </div>

    <!-- 診断の点数と要注意フラグ -->
    <div class="card">
        <h2>診断の点数と要注意フラグ</h2>
        <?php if (!$assess): ?>
        <p style="font-size:.88rem;color:#888">まだ診断の記録がありません。</p>
        <?php else: ?>
        <dl class="info-grid">
            <?php foreach (['love_score' => '恋愛力スコア', 'cute_score' => 'かわいげスコア'] as $t => $label): ?>
            <dt><?= h($label) ?></dt>
            <dd><?= isset($assess[$t]) ? h(number_format($assess[$t]['total'], 1)) . '点（' . h($assess[$t]['at']) . '）' . (!empty($assess[$t]['set']) ? ' <span class="badge" style="background:#8e6bbf;font-weight:normal">' . h(short_set_label($assess[$t]['set'])) . '</span>' : '') : '未回答' ?></dd>
            <?php endforeach; ?>
        </dl>
        <?php if (in_array(SHORT_SET_FEMALE, array_column($assess, 'set'), true)): ?>
        <p style="font-size:.78rem;color:#6c4a9e;line-height:1.6;margin-top:.6rem">簡易25問（女性向け）で答えています。カテゴリごとの設問は1〜4問なので、男性の点数とは精度が違います。小さな差（10点前後）は読まず、点が低いこと自体を不利にしないでください。</p>
        <?php endif; ?>
        <?php $flags = array_merge($assess['love_score']['flags'] ?? [], $assess['cute_score']['flags'] ?? []); ?>
        <?php if ($flags): ?>
        <p style="font-size:.85rem;color:#922b21;margin:1rem 0 .6rem;font-weight:bold">要注意フラグ <?= count($flags) ?>件</p>
        <?php foreach ($flags as $f): ?>
        <div class="qa-item">
            <div class="q-label" style="background:#c0392b"><?= h($f['kind'] . ' ' . $f['sub']) ?></div>
            <div class="q-text"><?= h($f['text']) ?></div>
            <div class="a-text" style="border-left-color:#c0392b"><?= h($f['answer'] !== '' ? $f['answer'] : '—') ?><?= $f['score'] !== '' ? '（' . h($f['score']) . '）' : '' ?></div>
        </div>
        <?php endforeach; ?>
        <p style="font-size:.78rem;color:#888;line-height:1.6">自己認識の4問（K-1・K-2・K-4・K-5）と誠実性の2問（N-1・N-5）で、5段階の2以下を選ぶと付きます。「自己認識の客観性」の点数が30点未満のときも付きます。</p>
        <?php else: ?>
        <p style="font-size:.85rem;color:#27ae60;margin-top:.8rem">要注意フラグはありません。</p>
        <?php endif; ?>
        <?php endif; ?>
    </div>

    <?php foreach ($reports as $r): $d = $r['data']; ?>
    <div class="card">
        <h2>AI検証レポート（<?= (int)$r['round'] ?>回目・<?= h($r['created_at']) ?>）</h2>
        <p style="margin-bottom:.8rem"><span class="badge" style="background:<?= $grade_colors[$r['grade']] ?? '#888' ?>">判定 <?= h($r['grade']) ?></span>
            <span style="font-size:.85rem;color:#666;margin-left:.6rem">乖離スコア <?= (int)($d['discrepancy'] ?? 0) ?>/100</span></p>
        <p style="font-size:.9rem;line-height:1.7;margin-bottom:.8rem"><?= h((string)($d['summary'] ?? '')) ?></p>
        <dl class="info-grid">
            <dt>良い点</dt><dd><?= h(implode('／', (array)($d['strengths'] ?? []))) ?></dd>
            <dt>懸念点</dt><dd><?= h(implode('／', (array)($d['concerns'] ?? [])) ?: 'なし') ?></dd>
            <dt>根拠</dt><dd><?= h(implode('／', (array)($d['evidence'] ?? []))) ?></dd>
            <dt>育成テーマ</dt><dd><?= h(implode('／', (array)($d['next_focus'] ?? [])) ?: 'なし') ?></dd>
            <dt>性格</dt><dd><?= h((string)($d['profile']['personality'] ?? '')) ?></dd>
            <dt>特徴</dt><dd><?= h((string)($d['profile']['features'] ?? '')) ?></dd>
            <dt>望む相手</dt><dd><?= h((string)($d['profile']['seeking'] ?? '')) ?></dd>
        </dl>
    </div>
    <?php endforeach; ?>

    <!-- アクション（審査待ちのみ表示） -->
    <?php if ($applicant['status'] === 'pending'): ?>
    <div class="card">
        <h2>審査アクション</h2>
        <div class="actions">
            <form method="post" action="action.php"
                  onsubmit="return confirm('承認しますか？')">
                <input type="hidden" name="csrf_token"    value="<?= h($token) ?>">
                <input type="hidden" name="applicant_id"  value="<?= (int)$id ?>">
                <input type="hidden" name="action"        value="approve">
                <button class="btn btn-approve" type="submit">承認する</button>
            </form>
            <form method="post" action="action.php"
                  onsubmit="return confirm('否認しますか？')">
                <input type="hidden" name="csrf_token"    value="<?= h($token) ?>">
                <input type="hidden" name="applicant_id"  value="<?= (int)$id ?>">
                <input type="hidden" name="action"        value="reject">
                <button class="btn btn-reject" type="submit">否認する</button>
            </form>
        </div>
    </div>
    <?php endif; ?>

    <!-- 削除（テスト送信やいたずらの申込を消す） -->
    <div class="card danger-zone">
        <h2>この申請を削除</h2>
        <p class="danger-text">回答、診断の記録、AIのレポート、会員情報、いいね・メッセージ、スタディオンのアカウントまで、すべて消えます。元に戻せません。メールは送りません。</p>
        <form method="post" action="delete.php"
              onsubmit="return confirm('#<?= (int)$id ?> を完全に削除します。元に戻せません。よろしいですか？')">
            <input type="hidden" name="csrf_token"   value="<?= h($token) ?>">
            <input type="hidden" name="applicant_id" value="<?= (int)$id ?>">
            <label class="danger-label">確認のため、申請ID（<?= (int)$id ?>）を入力してください
                <input type="text" name="confirm_id" inputmode="numeric" autocomplete="off" required>
            </label>
            <button class="btn btn-reject" type="submit">完全に削除する</button>
        </form>
    </div>
</div>
</body>
</html>
