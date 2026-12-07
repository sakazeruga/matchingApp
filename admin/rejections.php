<?php
declare(strict_types=1);
require_once __DIR__ . '/auth.php';

$pdo = get_pdo();

$cats = [
    'ban'   => ['label' => '仮登録：禁忌の回答', 'color' => '#c0392b'],
    'ai'    => ['label' => '仮登録：AIスクリーニング', 'color' => '#8e44ad'],
    'admin' => ['label' => '管理者の否認', 'color' => '#7f8c8d'],
    'B'     => ['label' => '診断：B（グレー）', 'color' => '#e67e22'],
    'C'     => ['label' => '診断：C（アウト）', 'color' => '#a93226'],
];
$filter = (string)($_GET['cat'] ?? '');
if ($filter !== '' && !isset($cats[$filter])) $filter = '';

$rows = [];

// 仮登録（申請フォーム）・管理者による否認
$st = $pdo->query(
    "SELECT a.id, a.nickname, a.gender, a.submitted_at AS at, r.reject_reason
     FROM applicants a JOIN results r ON r.applicant_id = a.id
     WHERE r.status = 'rejected'
     ORDER BY a.id DESC LIMIT 500"
);
foreach ($st->fetchAll() as $r) {
    $reason = (string)$r['reject_reason'];
    if (preg_match('/^Q(\d+)：(.*)$/u', $reason, $m)) {
        $q = QUESTIONS[(int)$m[1]]['text'] ?? '';
        $cat = 'ban';
        $text = "Q{$m[1]}「{$q}」で「{$m[2]}」を選択";
    } elseif (str_starts_with($reason, 'AI審査')) {
        $cat = 'ai';
        $text = $reason;
    } else {
        $cat = 'admin';
        $text = $reason !== '' ? $reason : '（理由なし）';
    }
    $rows[] = ['id' => (int)$r['id'], 'nickname' => $r['nickname'], 'gender' => $r['gender'], 'at' => $r['at'],
               'cat' => $cat, 'text' => $text, 'concerns' => [], 'stage' => '', 'round' => 0];
}

// 診断（はれる対話）でB・Cだった人（現在まだ合格していない人）
$stage_labels = ['gray' => '有料案内待ち', 'out' => '有料案内待ち', 'program' => '育成工程中'];
try {
    $st = $pdo->query(
        "SELECT a.id, a.nickname, a.gender, rp.created_at AS at, s.stage, s.grade, s.round, rp.report
         FROM screening s
         JOIN applicants a ON a.id = s.applicant_id
         JOIN ai_reports rp ON rp.id = (SELECT MAX(id) FROM ai_reports WHERE applicant_id = s.applicant_id)
         WHERE s.grade IN ('B','C') AND s.stage IN ('gray','out','program')
         ORDER BY rp.id DESC LIMIT 500"
    );
    foreach ($st->fetchAll() as $r) {
        $d = json_decode((string)$r['report'], true) ?: [];
        $rows[] = ['id' => (int)$r['id'], 'nickname' => $r['nickname'], 'gender' => $r['gender'], 'at' => $r['at'],
                   'cat' => $r['grade'], 'text' => (string)($d['summary'] ?? ''), 'concerns' => (array)($d['concerns'] ?? []),
                   'stage' => $stage_labels[$r['stage']] ?? $r['stage'], 'round' => (int)$r['round']];
    }
} catch (Throwable $e) {
    error_log('rejections: ' . $e->getMessage());
}

usort($rows, fn($a, $b) => strcmp((string)$b['at'], (string)$a['at']));

// 件数と、禁忌の内訳
$counts = array_fill_keys(array_keys($cats), 0);
$ban_detail = [];
foreach ($rows as $r) {
    $counts[$r['cat']]++;
    if ($r['cat'] === 'ban') $ban_detail[$r['text']] = ($ban_detail[$r['text']] ?? 0) + 1;
}
arsort($ban_detail);

$view = $filter === '' ? $rows : array_values(array_filter($rows, fn($r) => $r['cat'] === $filter));
?>
<!DOCTYPE html>
<html lang="ja">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>落選理由 | 管理画面</title>
<style>
*, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
body { font-family: 'Hiragino Kaku Gothic ProN','Meiryo',sans-serif; background: #f0f4f8; color: #333; }
.topbar { background: #2c3e50; color: #fff; padding: .8rem 1.5rem; display: flex; align-items: center; justify-content: space-between; }
.topbar h1 { font-size: 1rem; }
.topbar a { color: #aab; font-size: .85rem; text-decoration: none; margin-left: 1.2rem; }
.topbar a:hover { color: #fff; }
.container { max-width: 1000px; margin: 1.5rem auto; padding: 0 1rem; }
.tabs { display: flex; gap: .5rem; margin-bottom: 1.2rem; flex-wrap: wrap; }
.tab { padding: .4rem 1rem; border-radius: 20px; font-size: .85rem; text-decoration: none; background: #fff; color: #555; border: 1px solid #ddd; }
.tab.active { background: #2c3e50; color: #fff; border-color: #2c3e50; }
.card { background: #fff; border-radius: 10px; box-shadow: 0 1px 6px rgba(0,0,0,.07); padding: 1.1rem 1.3rem; margin-bottom: 1.2rem; }
.card h2 { font-size: .95rem; color: #2c3e50; margin-bottom: .6rem; }
.sum { display: flex; gap: .6rem; flex-wrap: wrap; }
.sum div { flex: 1 1 150px; border-radius: 8px; padding: .6rem .8rem; color: #fff; font-size: .8rem; }
.sum b { display: block; font-size: 1.4rem; }
table { width: 100%; border-collapse: collapse; background: #fff; border-radius: 8px; overflow: hidden; box-shadow: 0 1px 6px rgba(0,0,0,.07); }
th { background: #2c3e50; color: #fff; padding: .6rem .8rem; font-size: .82rem; text-align: left; white-space: nowrap; }
td { padding: .65rem .8rem; font-size: .86rem; border-bottom: 1px solid #eee; vertical-align: top; }
tr:last-child td { border-bottom: none; }
.badge { display: inline-block; padding: 2px 8px; border-radius: 12px; font-size: .75rem; font-weight: bold; color: #fff; white-space: nowrap; }
.link { color: #2980b9; text-decoration: none; font-size: .85rem; white-space: nowrap; }
.empty { text-align: center; padding: 2rem; color: #999; font-size: .9rem; }
details summary { cursor: pointer; color: #2980b9; font-size: .8rem; margin-top: .3rem; }
details ul { margin: .3rem 0 0 1.1rem; font-size: .82rem; color: #555; }
.muted { color: #999; font-size: .78rem; }
</style>
</head>
<body>
<div class="topbar">
    <h1>落選理由</h1>
    <div><a href="index.php">← 申請一覧</a><a href="logout.php">ログアウト</a></div>
</div>
<div class="container">

    <div class="card">
        <h2>件数</h2>
        <div class="sum">
<?php foreach ($cats as $k => $c): ?>
            <div style="background:<?= $c['color'] ?>"><b><?= (int)$counts[$k] ?></b><?= h($c['label']) ?></div>
<?php endforeach; ?>
        </div>
<?php if ($ban_detail): ?>
        <h2 style="margin-top:1rem">禁忌の回答の内訳</h2>
        <ul style="margin-left:1.1rem;font-size:.85rem;line-height:1.8">
<?php foreach ($ban_detail as $t => $n): ?>
            <li><?= h($t) ?>：<b><?= (int)$n ?>件</b></li>
<?php endforeach; ?>
        </ul>
<?php endif; ?>
    </div>

    <div class="tabs">
        <a href="rejections.php" class="tab <?= $filter === '' ? 'active' : '' ?>">すべて (<?= array_sum($counts) ?>)</a>
<?php foreach ($cats as $k => $c): ?>
        <a href="rejections.php?cat=<?= h($k) ?>" class="tab <?= $filter === $k ? 'active' : '' ?>"><?= h($c['label']) ?> (<?= (int)$counts[$k] ?>)</a>
<?php endforeach; ?>
    </div>

<?php if (!$view): ?>
    <div class="empty">該当する落選はありません。</div>
<?php else: ?>
    <table>
        <thead><tr><th>ID</th><th>日時</th><th>ニックネーム</th><th>性別</th><th>区分</th><th>理由</th><th></th></tr></thead>
        <tbody>
<?php foreach ($view as $r): $c = $cats[$r['cat']]; ?>
            <tr>
                <td><?= (int)$r['id'] ?></td>
                <td class="muted"><?= h((string)$r['at']) ?></td>
                <td><?= h($r['nickname']) ?></td>
                <td><?= $r['gender'] === 'female' ? '女性' : '男性' ?></td>
                <td><span class="badge" style="background:<?= $c['color'] ?>"><?= h($c['label']) ?></span>
<?php if ($r['stage'] !== ''): ?><div class="muted"><?= h($r['stage']) ?>・<?= (int)$r['round'] ?>回目</div><?php endif; ?></td>
                <td><?= h($r['text']) ?>
<?php if ($r['concerns']): ?>
                    <details><summary>懸念点（<?= count($r['concerns']) ?>）</summary>
                        <ul><?php foreach ($r['concerns'] as $cn): ?><li><?= h((string)$cn) ?></li><?php endforeach; ?></ul>
                    </details>
<?php endif; ?></td>
                <td><a class="link" href="detail.php?id=<?= (int)$r['id'] ?>">詳細</a></td>
            </tr>
<?php endforeach; ?>
        </tbody>
    </table>
<?php endif; ?>
</div>
</body>
</html>
