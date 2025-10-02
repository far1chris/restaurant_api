<?php
require 'config.php';
require 'admin_guard.php';
header('Content-Type: application/json; charset=utf-8');
$data = json_decode(file_get_contents('php://input'), true) ?: [];
$admin_user_id = (int)($data['admin_user_id'] ?? 0);
$name = trim($data['name'] ?? '');
require_admin($pdo, $admin_user_id);
if ($name === '') { echo json_encode(['status'=>'error','message'=>'empty']); exit; }
$stmt = $pdo->prepare('INSERT INTO tb_category(category_name) VALUES (?)');
$ok = $stmt->execute([$name]);
echo json_encode(['status' => $ok ? 'success' : 'error']);