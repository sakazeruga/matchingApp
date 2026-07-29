<?php
ini_set('display_errors', '1');
ini_set('display_startup_errors', '1');
error_reporting(E_ALL);

echo "PHP: " . PHP_VERSION . "<br>";

echo "config.php ... ";
require_once dirname(__DIR__) . '/config.php';
echo "OK<br>";

echo "questions.php ... ";
require_once __DIR__ . '/questions.php';
echo "OK<br>";

echo "ScoringEngine.php ... ";
require_once __DIR__ . '/ScoringEngine.php';
echo "OK<br>";

echo "全部OK";
