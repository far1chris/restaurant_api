<?php
require 'config.php';
require 'admin_guard.php';
header('Content-Type: application/json; charset=utf-8');
$admin_user_id = (int)($_GET['admin_user_id'] ?? 0);
require_admin($pdo, $admin_user_id);
$rows = $pdo->query('SELECT restaurant_id, name, address, rating FROM tb_restaurants ORDER BY restaurant_id DESC')->fetchAll(PDO::FETCH_ASSOC);
echo json_encode($rows, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);