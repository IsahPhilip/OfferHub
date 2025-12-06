<?php
session_start();
require_once __DIR__ . '../middleware/auth.php';
require_once __DIR__ . '../middleware/session_utils.php';

logout();
?>
