<?php
require 'config.php';
require 'admin_guard.php';
header('Content-Type: application/json; charset=utf-8');
$data = json_decode(file_get_contents('php://input'), true) ?: [];
$admin_user_id = (int)($data['admin_user_id'] ?? 0);
$category_id = (int)($data['category_id'] ?? 0);
require_admin($pdo, $admin_user_id);
$stmt = $pdo->prepare('DELETE FROM tb_category WHERE category_id = ?');
$ok = $stmt->execute([$category_id]);
echo json_encode(['status' => $ok ? 'success' : 'error']);