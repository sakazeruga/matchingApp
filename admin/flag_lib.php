<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/assessment/questions.php';

// 要注意フラグ（assessment_scores.warning_details）を、管理画面で読める形にする
// 戻り値: [['kind'=>'自己認識'|'誠実性', 'sub'=>'K-1', 'text'=>設問文, 'answer'=>選んだ答え, 'score'=>1〜5 または カテゴリ点]]
function flag_details(?string $json): array
{
    $warns = json_decode((string)$json, true);
    if (!is_array($warns)) return [];

    static $by_sub = null;
    if ($by_sub === null) {
        $by_sub = [];
        foreach (ASSESSMENT_QUESTIONS as $q) {
            $by_sub[$q['sub']] = $q;
        }
    }
    // assessment/step.php で利用者に見せている選択肢と同じ言葉
    $likert = [1 => '全くそう思わない', 2 => 'そう思わない', 3 => 'どちらでもない', 4 => 'そう思う', 5 => 'とてもそう思う'];

    $out = [];
    foreach ($warns as $w) {
        if (!is_array($w)) continue;
        $sub   = (string)($w['sub'] ?? '');
        $kind  = ($w['type'] ?? '') === 'sincerity_warning' ? '誠実性' : '自己認識';
        $q     = $by_sub[$sub] ?? null;
        $score = $w['score'] ?? null;

        if ($sub === 'K' || $q === null) {
            // カテゴリ全体の点数が低いときのフラグ
            $out[] = [
                'kind'   => $kind,
                'sub'    => $sub === 'K' ? 'K（全体）' : $sub,
                'text'   => $sub === 'K' ? '「' . (CATEGORY_LABELS['K'] ?? 'K') . '」の点数が30点未満' : (string)($w['message'] ?? ''),
                'answer' => '',
                'score'  => is_numeric($score) ? (string)$score . '点' : '',
            ];
            continue;
        }

        $answer = '';
        $n = is_numeric($score) ? (int)$score : null;
        if ($n !== null) {
            if (($q['q_type'] ?? '') === 'scenario') {
                foreach ((array)($q['options'] ?? []) as $opt) {
                    if ((int)($opt['score'] ?? 0) === $n) { $answer = (string)$opt['label']; break; }
                }
            } elseif (($q['q_type'] ?? '') === 'reverse_likert') {
                // 逆転項目は点数を反転して保存しているので、元の答えに戻す
                $answer = $likert[6 - $n] ?? '';
            } else {
                $answer = $likert[$n] ?? '';
            }
        }
        $out[] = [
            'kind'   => $kind,
            'sub'    => $sub,
            'text'   => (string)$q['text'],
            'answer' => $answer,
            'score'  => $n !== null ? $n . '/5' : '',
        ];
    }
    return $out;
}
