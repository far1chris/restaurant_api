<?php
// admin_set_user_status.php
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

// ---- รับ JSON หรือ form ----
$raw = file_get_contents('php://input');
$in = json_decode($raw, true);
if (!is_array($in)) $in = [];
if (!empty($_POST)) $in = array_merge($in, $_POST);

$admin_user_id  = (int)($in['admin_user_id'] ?? 0);
$target_user_id = (int)($in['target_user_id'] ?? ($in['user_id'] ?? 0));
$status         = trim((string)($in['status'] ?? ''));

if ($admin_user_id <= 0 || $target_user_id <= 0 || $status === '') {
  http_response_code(400);
  echo json_encode(['success' => false, 'message' => 'Missing parameters']);
  exit;
}

// ปรับตามระบบของคุณ
$allowed = ['active', 'inactive', 'banned', 'blocked', 'approved', 'rejected', 'pending'];
if (!in_array($status, $allowed, true)) {
  http_response_code(400);
  echo json_encode(['success' => false, 'message' => 'Invalid status']);
  exit;
}

try {
  require_admin($pdo, $admin_user_id);

  // ตรวจคอลัมน์ที่มีอยู่จริงใน tb_user
  $candidates = ['status', 'user_status', 'account_status'];
  $colName = null;
  foreach ($candidates as $c) {
    $stmt = $pdo->prepare('SHOW COLUMNS FROM `tb_user` LIKE ?');
    $stmt->execute([$c]);
    if ($stmt->fetch()) { $colName = $c; break; }
  }
  if ($colName === null) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'No status column found']);
    exit;
  }

  $sql = "UPDATE `tb_user` SET `$colName` = :status WHERE `user_id` = :uid";
  $stmt = $pdo->prepare($sql);
  $stmt->execute([':status' => $status, ':uid' => $target_user_id]);

  echo json_encode([
    'success' => true,
    'message' => 'Updated',
    'user_id' => $target_user_id,
    'status'  => $status,
    'column'  => $colName,
  ]);
} catch (Throwable $e) {
  http_response_code(500);
  echo json_encode(['success' => false, 'message' => 'Server error', 'error' => $e->getMessage()]);
}
