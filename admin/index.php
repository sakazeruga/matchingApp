<?php
declare(strict_types=1);
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/flag_lib.php';
require_once dirname(__DIR__) . '/assessment/short_lib.php';

$allowed_statuses = ['', 'pending', 'approved', 'rejected'];
$filter = $_GET['status'] ?? '';
if (!in_array($filter, $allowed_statuses, true)) {
    $filter = '';
}
$allowed_sorts = [
    'date'        => '申請が新しい順',
    'love'        => '恋愛力スコアが高い順',
    'cute'        => 'かわいげスコアが高い順',
    'grade'       => 'AI判定が良い順',
    'discrepancy' => '乖離スコアが大きい順',
];
$sort = $_GET['sort'] ?? 'date';
if (!isset($allowed_sorts[$sort])) {
    $sort = 'date';
}
$grade_filter = $_GET['grade'] ?? '';
if (!in_array($grade_filter, ['', 'A', 'B', 'C', 'none'], true)) {
    $grade_filter = '';
}
$warn_only = ($_GET['warn'] ?? '') === '1';
$related_filter = $_GET['related'] ?? '';   // '' すべて／'only' 関係者だけ／'exclude' 関係者を除く
if (!in_array($related_filter, ['', 'only', 'exclude'], true)) {
    $related_filter = '';
}

$pdo = get_pdo();

// ステータス別件数
$counts = $pdo->query(
    "SELECT status, COUNT(*) AS cnt FROM results GROUP BY status"
)->fetchAll();
$count_map = ['pending' => 0, 'approved' => 0, 'rejected' => 0];
foreach ($counts as $row) {
    $count_map[$row['status']] = (int)$row['cnt'];
}
$count_all = array_sum($count_map);

// 一覧取得
$sql = "SELECT a.id, a.nickname, a.email, a.submitted_at, a.is_related, a.member_approved, r.status, av.verdict AS ai_verdict
        FROM applicants a
        JOIN results r ON r.applicant_id = a.id
        LEFT JOIN ai_verdicts av ON av.applicant_id = a.id";
$params = [];
if ($filter !== '') {
    $sql .= " WHERE r.status = :status";
    $params[':status'] = $filter;
}
$sql .= " ORDER BY a.submitted_at DESC";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$applicants = $stmt->fetchAll();

// 点数・回答傾向・AIの評価（テーブルが無い環境でも一覧は出す）
$scores  = [];   // [applicant_id][type] => ['total'=>, 'warn'=>, 'cats'=>[code=>score], 'session'=>]
$reports = [];   // [applicant_id] => ['grade'=>, 'round'=>, 'data'=>[]]
$stages  = [];   // [applicant_id] => stage
// どの設問セットで答えたか（簡易25問か）を、保存された回答の question_id から判別する
$sets = [];   // [session_id] => 'female_short25' | null
try {
    $by_session = [];
    foreach ($pdo->query("SELECT session_id, question_id FROM assessment_responses")->fetchAll() as $r) {
        $by_session[(int)$r['session_id']][] = (int)$r['question_id'];
    }
    foreach ($pdo->query("SELECT id, assessment_type FROM assessment_sessions")->fetchAll() as $r) {
        $sets[(int)$r['id']] = short_detect_set((string)$r['assessment_type'], $by_session[(int)$r['id']] ?? []);
    }
} catch (Throwable $e) {
    error_log('admin list sets error: ' . $e->getMessage());
}
try {
    $rows = $pdo->query(
        "SELECT applicant_id, assessment_type, session_id, category_code, category_score, total_score, has_warning, warning_details
         FROM assessment_scores ORDER BY session_id"
    )->fetchAll();
    foreach ($rows as $s) {
        $aid  = (int)$s['applicant_id'];
        $type = $s['assessment_type'];
        $sid  = (int)$s['session_id'];
        // 同じ種類を何度か受けていたら、最新のセッションだけを使う
        if (!isset($scores[$aid][$type]) || $scores[$aid][$type]['session'] < $sid) {
            $scores[$aid][$type] = ['session' => $sid, 'total' => (float)$s['total_score'], 'warn' => false, 'cats' => [], 'flags' => [], 'set' => $sets[$sid] ?? null];
        }
        if ($scores[$aid][$type]['session'] === $sid) {
            $scores[$aid][$type]['cats'][$s['category_code']] = (float)$s['category_score'];
            if ((int)$s['has_warning'] === 1) {
                $scores[$aid][$type]['warn'] = true;
                // warning_details は同じセッションの全行に同じものが入っている
                if (!$scores[$aid][$type]['flags']) {
                    $scores[$aid][$type]['flags'] = flag_details($s['warning_details']);
                }
            }
        }
    }
} catch (Throwable $e) {
    error_log('admin list scores error: ' . $e->getMessage());
}
try {
    $rows = $pdo->query("SELECT applicant_id, round, grade, report FROM ai_reports ORDER BY id")->fetchAll();
    foreach ($rows as $r) {
        $reports[(int)$r['applicant_id']] = [
            'grade' => $r['grade'],
            'round' => (int)$r['round'],
            'data'  => json_decode((string)$r['report'], true) ?: [],
        ];
    }
    foreach ($pdo->query("SELECT applicant_id, stage FROM screening")->fetchAll() as $r) {
        $stages[(int)$r['applicant_id']] = $r['stage'];
    }
} catch (Throwable $e) {
    error_log('admin list reports error: ' . $e->getMessage());
}

// 1行ぶんの表示用データをまとめる
foreach ($applicants as &$row) {
    $aid = (int)$row['id'];
    $row['love']   = $scores[$aid]['love_score'] ?? null;
    $row['cute']   = $scores[$aid]['cute_score'] ?? null;
    $row['report'] = $reports[$aid] ?? null;
    $row['stage']  = $stages[$aid] ?? null;
    $row['warn']   = ($row['love']['warn'] ?? false) || ($row['cute']['warn'] ?? false);
    $row['grade']  = $row['report']['grade'] ?? null;
    $row['disc']   = isset($row['report']['data']['discrepancy']) ? (int)$row['report']['data']['discrepancy'] : null;
}
unset($row);

// 絞り込み
$applicants = array_values(array_filter($applicants, function (array $row) use ($grade_filter, $warn_only, $related_filter): bool {
    if ($warn_only && !$row['warn']) return false;
    if ($related_filter === 'only' && !(int)$row['is_related']) return false;
    if ($related_filter === 'exclude' && (int)$row['is_related']) return false;
    if ($grade_filter === 'none') return $row['grade'] === null;
    if ($grade_filter !== '' && $row['grade'] !== $grade_filter) return false;
    return true;
}));

// 並べ替え（値の無い人は最後に回す）
if ($sort !== 'date') {
    $key = function (array $row) use ($sort): ?float {
        switch ($sort) {
            case 'love':        return isset($row['love']) ? $row['love']['total'] : null;
            case 'cute':        return isset($row['cute']) ? $row['cute']['total'] : null;
            case 'grade':       return $row['grade'] !== null ? (float)(['A' => 3, 'B' => 2, 'C' => 1][$row['grade']] ?? 0) : null;
            case 'discrepancy': return $row['disc'] !== null ? (float)$row['disc'] : null;
        }
        return null;
    };
    usort($applicants, function (array $x, array $y) use ($key): int {
        $a = $key($x);
        $b = $key($y);
        if ($a === null && $b === null) return 0;
        if ($a === null) return 1;
        if ($b === null) return -1;
        return $b <=> $a;
    });
}

$status_labels = [
    'pending'  => ['label' => '審査待ち', 'color' => '#e67e22'],
    'approved' => ['label' => '承認済み', 'color' => '#27ae60'],
    'rejected' => ['label' => '否認済み', 'color' => '#c0392b'],
];
$stage_labels = [
    'assessment' => '査定中', 'dialog' => 'はれる対話中', 'passed' => '合格（承認・本登録待ち）', 'gray' => '不合格B',
    'out' => '不合格C', 'program' => '育成工程中', 'registered' => '本登録済み',
];
$grade_colors   = ['A' => '#27ae60', 'B' => '#e67e22', 'C' => '#c0392b'];
$verdict_colors = ['入会推奨' => '#27ae60', '保留' => '#e67e22', '非推奨' => '#c0392b'];

// 今の条件を保ったままリンクを作る
function list_url(array $change): string
{
    global $filter, $sort, $grade_filter, $warn_only, $related_filter;
    $q = array_merge(
        ['status' => $filter, 'sort' => $sort, 'grade' => $grade_filter, 'warn' => $warn_only ? '1' : '', 'related' => $related_filter],
        $change
    );
    $q = array_filter($q, fn($v) => $v !== '' && $v !== 'date');
    return 'index.php' . ($q ? '?' . http_build_query($q) : '');
}

// 点数の小さな棒グラフ（カテゴリごと）と、いちばん高い・低いカテゴリ
function score_block(?array $s, string $type): string
{
    if (!$s) return '<span class="muted">未回答</span>';
    $cats = $s['cats'];
    $order = array_keys(CATEGORY_WEIGHTS[$type] ?? []);
    $html = '<div class="score-total">' . h(number_format($s['total'], 1)) . '<small>点</small>'
          . (!empty($s['set']) ? ' <span class="short-mark" title="女性向けの簡易版（25問）。カテゴリごとの設問が少ないので、男性の74問の点数とは精度が違います">' . h(short_set_label($s['set'])) . '</span>' : '')
          . ($s['warn'] ? ' <span class="warn" title="要注意フラグあり">要注意</span>' : '') . '</div>';
    $html .= '<div class="bars">';
    foreach ($order as $code) {
        if (!isset($cats[$code])) continue;
        $v = max(0.0, min(100.0, $cats[$code]));
        $label = CATEGORY_LABELS[$code] ?? $code;
        $cls = $v < 40 ? 'low' : ($v >= 70 ? 'high' : '');
        $html .= '<span class="bar ' . $cls . '" title="' . h($label . '：' . number_format($v, 1) . '点') . '">'
               . '<i style="height:' . round($v) . '%"></i></span>';
    }
    $html .= '</div>';
    if (count($cats) >= 2) {
        arsort($cats);
        $hi = array_key_first($cats);
        $lo = array_key_last($cats);
        $html .= '<div class="hilo">高：' . h(CATEGORY_LABELS[$hi] ?? $hi) . '<br>低：' . h(CATEGORY_LABELS[$lo] ?? $lo) . '</div>';
    }
    if (!empty($s['flags'])) {
        $html .= '<ul class="flags">';
        foreach ($s['flags'] as $f) {
            $full = $f['sub'] . '　' . $f['text'] . ($f['answer'] !== '' ? '　→ ' . $f['answer'] : '') . ($f['score'] !== '' ? '（' . $f['score'] . '）' : '');
            $html .= '<li title="' . h($full) . '"><b>' . h($f['kind'] . ' ' . $f['sub']) . '</b>'
                   . '<span class="fq">' . h($f['text']) . '</span>'
                   . ($f['answer'] !== '' ? '<span class="fa">→ ' . h($f['answer']) . ($f['score'] !== '' ? '（' . h($f['score']) . '）' : '') . '</span>' : '')
                   . '</li>';
        }
        $html .= '</ul>';
    }
    return $html;
}

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);
?>
<!DOCTYPE html>
<html lang="ja">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>申請一覧 | 管理画面</title>
    <style>
        *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
        body { font-family: 'Hiragino Kaku Gothic ProN','Meiryo',sans-serif; background: #f0f4f8; color: #333; }
        .topbar {
            background: #2c3e50; color: #fff;
            padding: .8rem 1.5rem; display: flex;
            align-items: center; justify-content: space-between;
        }
        .topbar h1 { font-size: 1rem; }
        .topbar a { color: #aab; font-size: .85rem; text-decoration: none; }
        .topbar a:hover { color: #fff; }
        .container { max-width: 1320px; margin: 1.5rem auto; padding: 0 1rem; }
        .tabs { display: flex; gap: .5rem; margin-bottom: 1rem; flex-wrap: wrap; }
        .tab {
            padding: .4rem 1rem; border-radius: 20px;
            font-size: .85rem; text-decoration: none;
            background: #fff; color: #555; border: 1px solid #ddd;
            transition: background .15s;
        }
        .tab.active { background: #2c3e50; color: #fff; border-color: #2c3e50; }
        .tab:hover:not(.active) { background: #e8edf2; }
        .tools { display: flex; gap: .6rem 1.2rem; flex-wrap: wrap; align-items: center;
                 margin-bottom: 1rem; font-size: .85rem; }
        .tools select { padding: .3rem .5rem; border: 1px solid #ccc; border-radius: 6px; font-size: .85rem; }
        .tools button { padding: .3rem .9rem; border: none; border-radius: 6px; background: #2c3e50; color: #fff; cursor: pointer; }
        .tools .hint { color: #888; font-size: .8rem; }
        .flash {
            padding: .7rem 1rem; border-radius: 6px;
            margin-bottom: 1rem; font-size: .9rem;
        }
        .flash.success { background: #eafaf1; border: 1px solid #a9dfbf; color: #1e8449; }
        .flash.error   { background: #fdedec; border: 1px solid #f5b7b1; color: #922b21; }
        .table-wrap { overflow-x: auto; border-radius: 8px; box-shadow: 0 1px 6px rgba(0,0,0,.07); }
        table { width: 100%; border-collapse: collapse; background: #fff; min-width: 1100px; }
        th { background: #2c3e50; color: #fff; padding: .7rem .8rem;
             font-size: .82rem; text-align: left; white-space: nowrap; }
        th a { color: #fff; text-decoration: none; }
        th a:hover { text-decoration: underline; }
        th a.on::after { content: ' ▼'; font-size: .7rem; }
        td { padding: .7rem .8rem; font-size: .88rem; border-bottom: 1px solid #eee; vertical-align: top; }
        tr:last-child td { border-bottom: none; }
        tr:hover td { background: #f8f9fb; }
        .badge, .verdict-badge {
            display: inline-block; padding: 2px 8px; border-radius: 12px;
            font-size: .76rem; font-weight: bold; color: #fff; white-space: nowrap;
        }
        .email { display: block; color: #888; font-size: .76rem; word-break: break-all; }
        .muted { color: #bbb; font-size: .8rem; }
        .stage { display: block; color: #666; font-size: .76rem; margin-top: .3rem; }
        .score-total { font-weight: bold; font-size: 1rem; white-space: nowrap; }
        .score-total small { font-weight: normal; font-size: .72rem; color: #888; margin-left: 1px; }
        .warn { display: inline-block; background: #c0392b; color: #fff; font-size: .68rem;
                padding: 0 6px; border-radius: 8px; vertical-align: middle; }
        .short-mark { display: inline-block; background: #8e6bbf; color: #fff; font-size: .68rem;
                padding: 0 6px; border-radius: 8px; vertical-align: middle; font-weight: normal; }
        .bars { display: flex; gap: 2px; align-items: flex-end; height: 26px; margin: .3rem 0 .2rem; }
        .bar { width: 9px; height: 100%; background: #eef2f6; border-radius: 2px; display: flex; align-items: flex-end; }
        .bar i { display: block; width: 100%; background: #5a87b8; border-radius: 2px; }
        .bar.high i { background: #27ae60; }
        .bar.low i { background: #c0392b; }
        .hilo { font-size: .72rem; color: #666; line-height: 1.5; white-space: nowrap; }
        .flags { list-style: none; margin-top: .35rem; font-size: .72rem; line-height: 1.5; max-width: 260px; }
        .flags li { border-left: 3px solid #c0392b; padding-left: .4rem; margin-top: .35rem; }
        .flags b { display: block; color: #922b21; white-space: nowrap; }
        .flags .fq { display: block; color: #444; }
        .flags .fa { display: block; color: #922b21; font-weight: bold; }
        .ai-head { white-space: nowrap; }
        .disc { font-size: .76rem; color: #666; margin-left: .3rem; }
        .summary { font-size: .8rem; color: #444; line-height: 1.55; margin-top: .3rem; max-width: 300px;
                   display: -webkit-box; -webkit-line-clamp: 3; -webkit-box-orient: vertical; overflow: hidden; }
        .concerns { font-size: .74rem; color: #c0392b; margin-top: .2rem; }
        .detail-link { color: #2980b9; text-decoration: none; font-size: .85rem; white-space: nowrap; }
        .detail-link:hover { text-decoration: underline; }
        .empty { text-align: center; padding: 2rem; color: #999; font-size: .9rem; }
    </style>
</head>
<body>
<div class="topbar">
    <h1>雨雲はれる 管理画面</h1>
    <div><a href="funnel.php" style="margin-right:1.2rem">段階ごとの人数</a><a href="invites.php" style="margin-right:1.2rem">招待コード</a><a href="rejections.php" style="margin-right:1.2rem">落選理由</a><a href="reports.php" style="margin-right:1.2rem">通報</a><a href="matching.php" style="margin-right:1.2rem">マッチング</a><a href="growth.php" style="margin-right:1.2rem">育成</a><a href="password.php" style="margin-right:1.2rem">パスワード変更</a><a href="logout.php">ログアウト</a></div>
</div>
<div class="container">
    <?php if ($flash): ?>
    <div class="flash <?= h($flash['type']) ?>"><?= h($flash['message']) ?></div>
    <?php endif; ?>

    <div class="tabs">
        <a href="<?= h(list_url(['status' => ''])) ?>" class="tab <?= $filter === '' ? 'active' : '' ?>">
            全件 (<?= $count_all ?>)
        </a>
        <a href="<?= h(list_url(['status' => 'pending'])) ?>" class="tab <?= $filter === 'pending' ? 'active' : '' ?>">
            審査待ち (<?= $count_map['pending'] ?>)
        </a>
        <a href="<?= h(list_url(['status' => 'approved'])) ?>" class="tab <?= $filter === 'approved' ? 'active' : '' ?>">
            承認済み (<?= $count_map['approved'] ?>)
        </a>
        <a href="<?= h(list_url(['status' => 'rejected'])) ?>" class="tab <?= $filter === 'rejected' ? 'active' : '' ?>">
            否認済み (<?= $count_map['rejected'] ?>)
        </a>
    </div>

    <form class="tools" method="get" action="index.php">
        <?php if ($filter !== ''): ?><input type="hidden" name="status" value="<?= h($filter) ?>"><?php endif; ?>
        <label>並べ替え
            <select name="sort">
                <?php foreach ($allowed_sorts as $k => $label): ?>
                <option value="<?= h($k) ?>" <?= $sort === $k ? 'selected' : '' ?>><?= h($label) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label>AI判定
            <select name="grade">
                <option value="">すべて</option>
                <option value="A" <?= $grade_filter === 'A' ? 'selected' : '' ?>>A（入会推奨）</option>
                <option value="B" <?= $grade_filter === 'B' ? 'selected' : '' ?>>B（保留）</option>
                <option value="C" <?= $grade_filter === 'C' ? 'selected' : '' ?>>C（非推奨）</option>
                <option value="none" <?= $grade_filter === 'none' ? 'selected' : '' ?>>まだ判定なし</option>
            </select>
        </label>
        <label>関係者
            <select name="related">
                <option value="">すべて</option>
                <option value="only" <?= $related_filter === 'only' ? 'selected' : '' ?>>関係者だけ</option>
                <option value="exclude" <?= $related_filter === 'exclude' ? 'selected' : '' ?>>関係者を除く</option>
            </select>
        </label>
        <label><input type="checkbox" name="warn" value="1" <?= $warn_only ? 'checked' : '' ?>> 要注意フラグのある人だけ</label>
        <button type="submit">表示</button>
        <span class="hint">棒はカテゴリごとの点数（緑70点以上・赤40点未満）。棒にカーソルを置くと名前と点数が出ます。赤い線の欄は要注意フラグの内訳（設問と、本人が選んだ答え）。</span>
    </form>

    <?php if (empty($applicants)): ?>
        <div class="empty">該当する申請はありません。</div>
    <?php else: ?>
    <div class="table-wrap">
    <table>
        <thead>
            <tr>
                <th>ID</th>
                <th>ニックネーム</th>
                <th><a href="<?= h(list_url(['sort' => 'date'])) ?>" class="<?= $sort === 'date' ? 'on' : '' ?>">申請日時</a></th>
                <th>ステータス</th>
                <th><a href="<?= h(list_url(['sort' => 'love'])) ?>" class="<?= $sort === 'love' ? 'on' : '' ?>">恋愛力スコア</a></th>
                <th><a href="<?= h(list_url(['sort' => 'cute'])) ?>" class="<?= $sort === 'cute' ? 'on' : '' ?>">かわいげスコア</a></th>
                <th><a href="<?= h(list_url(['sort' => 'grade'])) ?>" class="<?= $sort === 'grade' ? 'on' : '' ?>">AIの評価</a>
                    ／ <a href="<?= h(list_url(['sort' => 'discrepancy'])) ?>" class="<?= $sort === 'discrepancy' ? 'on' : '' ?>">乖離</a></th>
                <th>操作</th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($applicants as $row):
            $s  = $status_labels[$row['status']] ?? ['label' => (string)$row['status'], 'color' => '#888'];
            $av = $row['ai_verdict'] ?? null;
            $rep = $row['report'];
            $d   = $rep['data'] ?? [];
            $concerns = array_values(array_filter((array)($d['concerns'] ?? [])));
        ?>
            <tr>
                <td><?= h((string)$row['id']) ?></td>
                <td><?= h($row['nickname']) ?><?php if ((int)$row['is_related']): ?> <span class="badge" style="background:#8e6bbf">関係者</span><?php endif; ?><span class="email"><?= h($row['email']) ?></span></td>
                <td style="white-space:nowrap"><?= h($row['submitted_at']) ?></td>
                <td>
                    <span class="badge" style="background:<?= $s['color'] ?>"><?= h($s['label']) ?></span>
                    <?php if ($row['stage']): ?><span class="stage"><?= h($stage_labels[$row['stage']] ?? $row['stage']) ?></span><?php endif; ?>
                    <?php if ($row['stage'] === 'passed' && !(int)$row['member_approved']): ?><span class="badge" style="background:#e67e22;margin-top:.3rem">承認待ち</span><?php endif; ?>
                    <?php if ((int)$row['member_approved'] && $row['stage'] !== 'registered'): ?><span class="stage" style="color:#27ae60">本登録を承認済み</span><?php endif; ?>
                </td>
                <td><?= score_block($row['love'], 'love_score') ?></td>
                <td><?= score_block($row['cute'], 'cute_score') ?></td>
                <td>
                    <?php if ($rep): ?>
                    <div class="ai-head">
                        <span class="verdict-badge" style="background:<?= $grade_colors[$rep['grade']] ?? '#888' ?>">
                            <?= h($rep['grade']) ?><?= $av ? '・' . h($av) : '' ?>
                        </span>
                        <?php if ($row['disc'] !== null): ?><span class="disc">乖離 <?= (int)$row['disc'] ?>/100</span><?php endif; ?>
                        <?php if ($rep['round'] > 1): ?><span class="disc"><?= (int)$rep['round'] ?>回目</span><?php endif; ?>
                    </div>
                    <?php if (!empty($d['summary'])): ?>
                    <div class="summary" title="<?= h((string)$d['summary']) ?>"><?= h((string)$d['summary']) ?></div>
                    <?php endif; ?>
                    <?php if ($concerns): ?>
                    <div class="concerns" title="<?= h(implode('／', $concerns)) ?>">懸念 <?= count($concerns) ?>件</div>
                    <?php endif; ?>
                    <?php elseif ($av): ?>
                    <span class="verdict-badge" style="background:<?= $verdict_colors[$av] ?? '#888' ?>"><?= h($av) ?></span>
                    <?php else: ?>
                    <span class="muted">未実施</span>
                    <?php endif; ?>
                </td>
                <td>
                    <a class="detail-link" href="detail.php?id=<?= (int)$row['id'] ?>">詳細</a>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <?php endif; ?>
</div>
</body>
</html>
