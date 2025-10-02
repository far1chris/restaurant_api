<?php
require __DIR__ . '/config.php';
header('Content-Type: application/json; charset=utf-8');

/**
 * ลบโพสต์ชุมชนอย่างปลอดภัย
 * รับค่า: post_id, user_id, role (admin|user)
 * ตรวจคีย์หลักของ tb_post แบบยืดหยุ่น (post_id หรือ id)
 * ตรวจคอลัมน์เจ้าของโพสต์ถ้ามี (user_id/uid/author_id/created_by)
 * ลบทั้งคอมเมนต์และไลก์ที่อ้างถึงโพสต์ด้วย
 */

$pid  = isset($_POST['post_id']) ? (int)$_POST['post_id'] : 0;
$uid  = isset($_POST['user_id']) ? (int)$_POST['user_id'] : 0;
$role = strtolower(trim($_POST['role'] ?? 'user'));

if ($pid <= 0 || $uid <= 0) {
  http_response_code(400);
  echo json_encode(['status' => 'error', 'message' => 'missing post_id or user_id'], JSON_UNESCAPED_UNICODE);
  exit;
}

// อ่านคอลัมน์ของตารางเพื่อเลือกชื่อคอลัมน์ที่ถูกต้อง
function tableCols(PDO $pdo, string $table): array {
  $cols = [];
  foreach ($pdo->query("DESCRIBE `$table`") as $r) $cols[$r['Field']] = true;
  return $cols;
}

$cols = tableCols($pdo, 'tb_post');

// คีย์หลักของโพสต์
$idCol = isset($cols['post_id']) ? 'post_id' : (isset($cols['id']) ? 'id' : null);
if (!$idCol) {
  http_response_code(500);
  echo json_encode(['status'=>'error','message'=>'tb_post must contain post_id or id column'], JSON_UNESCAPED_UNICODE);
  exit;
}

// คอลัมน์เจ้าของโพสต์ (ถ้ามี)
$ownerCol = null;
foreach (['user_id','uid','author_id','created_by'] as $cand) {
  if (isset($cols[$cand])) { $ownerCol = $cand; break; }
}

try {
  $pdo->beginTransaction();

  // ตรวจสิทธิ์ลบ
  $allowed = ($role === 'admin');
  if (!$allowed) {
    if ($ownerCol) {
      $stmt = $pdo->prepare("SELECT `$ownerCol` FROM tb_post WHERE `$idCol` = :pid LIMIT 1");
      $stmt->execute([':pid' => $pid]);
      $owner = $stmt->fetchColumn();
      $allowed = ($owner !== false && (int)$owner === $uid);
    } else {
      // ถ้าไม่มีคอลัมน์บ่งชี้เจ้าของ หลักการ: อนุญาตเฉพาะ admin
      $allowed = false;
    }
  }

  if (!$allowed) {
    $pdo->rollBack();
    http_response_code(403);
    echo json_encode(['status'=>'error','message'=>'forbidden'], JSON_UNESCAPED_UNICODE);
    exit;
  }

  // ลบคอมเมนต์และไลก์ที่อ้างถึงโพสต์
  $pdo->prepare("DELETE FROM tb_post_comment WHERE post_id = :p")->execute([':p'=>$pid]);
  $pdo->prepare("DELETE FROM tb_post_like    WHERE post_id = :p")->execute([':p'=>$pid]);

  // ลบโพสต์
  $stmt = $pdo->prepare("DELETE FROM tb_post WHERE `$idCol` = :p");
  $stmt->execute([':p'=>$pid]);

  $pdo->commit();
  echo json_encode(['status'=>'success'], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
  if ($pdo->inTransaction()) $pdo->rollBack();
  http_response_code(500);
  echo json_encode(['status'=>'error','message'=>$e->getMessage()], JSON_UNESCAPED_UNICODE);
}
