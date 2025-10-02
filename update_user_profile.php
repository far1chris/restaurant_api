<?php
require __DIR__ . '/config.php';
header('Content-Type: application/json; charset=utf-8');

// รับ JSON หรือ form
$raw = file_get_contents('php://input');
$data = json_decode($raw, true);
if (!is_array($data)) $data = $_POST;

$userId = isset($data['user_id']) ? (int)$data['user_id'] : 0;
if ($userId <= 0) {
  http_response_code(400);
  echo json_encode(['status'=>'error','message'=>'missing user_id'], JSON_UNESCAPED_UNICODE);
  exit;
}

// อนุญาตอัปเดตเฉพาะฟิลด์โปรไฟล์ทั่วไป
$input = [
  'name'             => $data['name']             ?? null,
  'email'            => $data['email']            ?? null,
  'phone'            => $data['phone']            ?? null,
  'profile_picture'  => $data['profile_picture']  ?? ($data['avatar'] ?? null),
];

try {
  // ดึง column ที่มีจริง
  $cols = [];
  foreach ($pdo->query("DESCRIBE tb_user") as $r) $cols[$r['Field']] = true;

  // หา id column
  $idCol = isset($cols['user_id']) ? 'user_id' : (isset($cols['id']) ? 'id' : null);
  if (!$idCol) throw new RuntimeException('tb_user must have user_id or id');

  // สร้าง SET จากฟิลด์ที่ทั้ง "ส่งมา" และ "มีอยู่จริงในตาราง"
  $set = [];
  $params = [':id' => $userId];
  foreach ($input as $k => $v) {
    if ($v !== null && isset($cols[$k])) {
      $set[] = "`$k` = :$k";
      $params[":$k"] = $v;
    }
  }

  if (empty($set)) {
    echo json_encode(['status'=>'success','updated'=>0], JSON_UNESCAPED_UNICODE);
    exit;
  }

  $sql = "UPDATE tb_user SET ".implode(', ', $set)." WHERE `$idCol` = :id";
  $stmt = $pdo->prepare($sql);
  $stmt->execute($params);

  echo json_encode(['status'=>'success','updated'=>$stmt->rowCount()], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
  http_response_code(500);
  echo json_encode(['status'=>'error','message'=>$e->getMessage()], JSON_UNESCAPED_UNICODE);
}
