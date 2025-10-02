<?php
require 'config.php';
require 'admin_guard.php';
header('Content-Type: application/json; charset=utf-8');
$admin_user_id = (int)($_GET['admin_user_id'] ?? 0);
require_admin($pdo, $admin_user_id);
$rows = $pdo->query('SELECT category_id, category_name FROM tb_category ORDER BY category_id DESC')->fetchAll(PDO::FETCH_ASSOC);
echo json_encode($rows, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);