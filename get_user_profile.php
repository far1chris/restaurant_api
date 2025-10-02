<?php
require __DIR__ . '/config.php';
header('Content-Type: application/json; charset=utf-8');

$userId = isset($_GET['user_id']) ? (int)$_GET['user_id'] : 0;
if ($userId <= 0) {
  http_response_code(400);
  echo json_encode(['status'=>'error','message'=>'missing user_id'], JSON_UNESCAPED_UNICODE);
  exit;
}

// หา column id ของ tb_user แบบยืดหยุ่น
function idCol(PDO $pdo): string {
  $cols = [];
  foreach ($pdo->query("DESCRIBE tb_user") as $r) $cols[$r['Field']] = true;
  if (isset($cols['user_id'])) return 'user_id';
  if (isset($cols['id'])) return 'id';
  throw new RuntimeException('tb_user must have user_id or id');
}

try {
  $key = idCol($pdo);

  $stmt = $pdo->prepare("SELECT * FROM tb_user WHERE `$key`=:id LIMIT 1");
  $stmt->execute([':id'=>$userId]);
  $row = $stmt->fetch(PDO::FETCH_ASSOC);

  if (!$row) {
    http_response_code(404);
    echo json_encode(['status'=>'error','message'=>'user not found'], JSON_UNESCAPED_UNICODE);
    exit;
  }

  // ปรับคีย์ให้อ่านง่ายฝั่งแอป
  $out = $row;
  $out['id'] = (int)($row[$key] ?? $userId);
  if (!isset($out['role']))            $out['role'] = 'user';
  if (!isset($out['is_business']))     $out['is_business'] = (int)($row['is_business'] ?? 0);
  if (!isset($out['business_status'])) $out['business_status'] = ($row['business_status'] ?? 'none');

  echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (Throwable $e) {
  http_response_code(500);
  echo json_encode(['status'=>'error','message'=>$e->getMessage()], JSON_UNESCAPED_UNICODE);
}
