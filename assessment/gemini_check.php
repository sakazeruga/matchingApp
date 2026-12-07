<?php
// Geminiモデル確認用スクリプト（確認後は必ず削除）
require_once dirname(__DIR__) . '/config.php';

$api_key = GEMINI_API_KEY;
if ($api_key === '') { exit('API KEYが未設定'); }

$candidates = [
    'v1beta' => ['gemini-3.5-flash-lite', 'gemini-3.1-flash-lite', 'gemini-3.0-flash', 'gemini-3.5-flash'],
    'v1'     => ['gemini-3.5-flash-lite', 'gemini-3.1-flash-lite'],
];

echo '<pre>';
foreach ($candidates as $version => $models) {
    foreach ($models as $model) {
        $url  = "https://generativelanguage.googleapis.com/{$version}/models/{$model}:generateContent?key={$api_key}";
        $body = json_encode(['contents'=>[['role'=>'user','parts'=>[['text'=>'Hi']]]],'generationConfig'=>['maxOutputTokens'=>10]]);
        $ctx  = stream_context_create(['http'=>['method'=>'POST','header'=>"Content-Type: application/json\r\n",'content'=>$body,'timeout'=>10,'ignore_errors'=>true]]);
        $resp = @file_get_contents($url, false, $ctx);
        $data = json_decode($resp, true);
        $text = $data['candidates'][0]['content']['parts'][0]['text'] ?? null;
        $err  = $data['error']['message'] ?? '(no response)';
        if ($text !== null) {
            echo "[OK] {$version}/{$model}\n";
        } else {
            echo "[NG] {$version}/{$model}: " . mb_substr($err, 0, 100) . "\n";
        }
    }
}
echo '</pre>';
