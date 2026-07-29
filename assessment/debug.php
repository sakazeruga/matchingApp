<?php
ini_set('display_errors', '1');
ini_set('display_startup_errors', '1');
error_reporting(E_ALL);

echo "PHP: " . PHP_VERSION . "<br>";

echo "Loading questions.php...<br>";
require_once __DIR__ . '/questions.php';
echo "questions.php OK<br>";

echo "Loading ScoringEngine.php...<br>";
require_once __DIR__ . '/ScoringEngine.php';
echo "ScoringEngine.php OK<br>";

echo "Creating engine...<br>";
$e = new ScoringEngine('love_score');
echo "Engine OK<br>";

echo "Selecting random questions...<br>";
$ids = $e->selectRandomQuestions(3);
echo "Selected " . count($ids) . " questions: " . implode(', ', $ids) . "<br>";

echo "<strong>All OK</strong>";
