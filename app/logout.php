<?php
declare(strict_types=1);
require_once __DIR__ . '/lib.php';

unset($_SESSION['member_id']);
session_regenerate_id(true);
header('Location: login.php');
exit;
