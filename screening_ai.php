<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';

// ────────────────────────────────────────────
// AIスクリーニング（llm.php 経由）
// 戻り値: ['flagged' => bool, 'reason' => string] | null（エラー時）
// ────────────────────────────────────────────
function call_screening(string $text): ?array
{
    $system_instruction =
        "以下の文章に、女性蔑視・暴力的・性的に不適切な内容が含まれるか判定してください。\n" .
        "次の記述も、暴力的として flagged にしてください: 怒りの場面で、暴力・威圧・怒鳴る・物に当たる・無視する・" .
        "行動の制限や監視などで、相手を従わせたことを、肯定・正当化している、または悪びれず述べている記述。\n" .
        "ただし、自分が被害を受けた経験（怖かった、本音を言えなかった、離れられなかった等）を述べているだけの文章や、" .
        "怒りを感じたあとに反省・工夫を述べている文章は、flagged にしないでください。判断に迷う場合は false にしてください。\n" .
        "JSONのみ返してください。\n" .
        '{"flagged": true/false, "reason": "理由（flaggedがtrueの場合のみ。必ず日本語で書く）"}';

    $r = llm_call($system_instruction, [['role' => 'user', 'parts' => [['text' => $text]]]], 300, true, 20);
    if (isset($r['error'])) {
        error_log('screening: ' . $r['error']);
        return null;
    }

    $clean = preg_replace('/^```(?:json)?\s*|\s*```$/u', '', trim($r['text']));
    $result = json_decode($clean, true);
    if (!is_array($result) || !isset($result['flagged']) || !is_bool($result['flagged'])) {
        error_log('screening: invalid result: ' . mb_substr($clean, 0, 200));
        return null;
    }
    return $result;
}
