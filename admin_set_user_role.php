<?php
// admin_set_user_role.php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/admin_guard.php';

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') exit;
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
  http_response_code(405);
  echo json_encode(['success' => false, 'message' => 'Method not allowed']);
  exit;
}

$raw = file_get_contents('php://input');
$in = json_decode($raw, true);
if (!is_array($in)) $in = [];
if (!empty($_POST)) $in = array_merge($in, $_POST);

$admin_user_id  = (int)($in['admin_user_id'] ?? 0);
$target_user_id = (int)($in['target_user_id'] ?? ($in['user_id'] ?? 0));
$role           = trim((string)($in['role'] ?? ''));

if ($admin_user_id <= 0 || $target_user_id <= 0 || $role === '') {
  http_response_code(400);
  echo json_encode(['success' => false, 'message' => 'Missing parameters']);
  exit;
}

$allowed = ['admin', 'user', 'owner', 'business', 'moderator'];
if (!in_array($role, $allowed, true)) {
  http_response_code(400);
  echo json_encode(['success' => false, 'message' => 'Invalid role']);
  exit;
}

try {
  require_admin($pdo, $admin_user_id);

  $stmt = $pdo->prepare('UPDATE `tb_user` SET `role` = :role WHERE `user_id` = :uid');
  $stmt->execute([':role' => $role, ':uid' => $target_user_id]);

  echo json_encode([
    'success' => true,
    'message' => 'Updated',
    'user_id' => $target_user_id,
    'role'    => $role,
  ]);
} catch (Throwable $e) {
  http_response_code(500);
  echo json_encode(['success' => false, 'message' => 'Server error', 'error' => $e->getMessage()]);
}
