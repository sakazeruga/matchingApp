<?php
declare(strict_types=1);

// スタディオンの回答の記録を取り込む。さくらの cron から15分ごとに実行する:
//   /usr/local/bin/php /home/<アカウント>/www/matchingApp/cron/studion_sync.php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/studion.php';

if (!studion_enabled()) {
    fwrite(STDERR, "studion: not configured\n");
    exit(0);
}

$lock = fopen(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'amagumo_studion_sync.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) exit(0);   // 前回の実行がまだ続いている

$r = studion_sync(get_pdo());
if (is_array($r)) {
    fwrite(STDERR, "studion sync failed: {$r['error']}\n");
    exit(1);
}
echo "studion sync: {$r} records\n";
