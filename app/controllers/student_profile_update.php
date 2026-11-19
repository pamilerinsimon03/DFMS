<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../models/User.php';

if (!isset($_SESSION['user_id']) || User::isAdmin($_SESSION['user_id'])) {
    header("Location: /public/index.php");
    exit();
}

header("Location: /app/controllers/profile.php");
exit();
