<?php
require 'config.php'; // ควรตั้ง $pdo = new PDO(...); และ set charset utf8mb4
header('Content-Type: application/json; charset=utf-8');
// เปิด log ตอนดีบัก แล้วค่อยปิดตอนโปรดักชัน
// error_reporting(E_ALL); ini_set('display_errors',1);

function safe_json_input() {
  $raw = file_get_contents('php://input');
  if (!is_string($raw)) $raw = '';
  $trim = trim($raw);

  // กัน BOM/ขยะนำหน้า: หาตำแหน่ง { หรือ [
  if ($trim !== '') {
    $i = preg_match('/[\{\[]/', $trim, $m, PREG_OFFSET_CAPTURE) ? $m[0][1] : -1;
    $j = max(strrpos($trim, '}') ?: -1, strrpos($trim, ']') ?: -1);
    if ($i >= 0 && $j >= $i) {
      $trim = substr($trim, $i, $j - $i + 1);
    }
  }

  $data = json_decode($trim, true);
  if (!is_array($data)) $data = [];
  // fallback form-encoded
  foreach (['user_id','restaurant_id','rating','comment'] as $k) {
    if (!array_key_exists($k, $data) && isset($_POST[$k])) {
      $data[$k] = $_POST[$k];
    }
  }
  return $data;
}

try {
  $in = safe_json_input();
  $user_id       = (int)($in['user_id'] ?? 0);
  $restaurant_id = (int)($in['restaurant_id'] ?? 0);
  $rating        = (int)($in['rating'] ?? 0);
  $comment       = trim((string)($in['comment'] ?? ''));

  if ($user_id <= 0 || $restaurant_id <= 0) {
    http_response_code(400);
    echo json_encode(['status'=>'error','message'=>'missing user_id or restaurant_id']); exit;
  }
  if ($rating < 1 || $rating > 5) {
    http_response_code(400);
    echo json_encode(['status'=>'error','message'=>'rating must be 1..5']); exit;
  }

  // ตรวจว่ามีร้าน/ผู้ใช้จริงไหม (กัน FK fail แบบ error มองไม่เห็น)
  $st = $pdo->prepare("SELECT 1 FROM tb_restaurants WHERE restaurant_id=?");
  $st->execute([$restaurant_id]);
  if (!$st->fetchColumn()) {
    http_response_code(404);
    echo json_encode(['status'=>'error','message'=>'restaurant not found']); exit;
  }
  $st = $pdo->prepare("SELECT 1 FROM tb_user WHERE user_id=?");
  $st->execute([$user_id]);
  if (!$st->fetchColumn()) {
    http_response_code(404);
    echo json_encode(['status'=>'error','message'=>'user not found']); exit;
  }

  $pdo->beginTransaction();

  // นโยบาย: ถ้ามีรีวิวเดิมของ user เดียวกัน → อัปเดตแทน (หรือจะเปลี่ยนเป็น insert ตลอดก็ได้)
  $st = $pdo->prepare("SELECT review_id FROM tb_review WHERE restaurant_id=? AND user_id=? LIMIT 1");
  $st->execute([$restaurant_id, $user_id]);
  $exists = $st->fetchColumn();

  if ($exists) {
    $st = $pdo->prepare("UPDATE tb_review SET rating=?, comment=?, created_at=NOW() WHERE review_id=?");
    $st->execute([$rating, $comment, $exists]);
    $review_id = (int)$exists;
    $action = 'updated';
  } else {
    $st = $pdo->prepare("INSERT INTO tb_review(restaurant_id,user_id,rating,comment) VALUES (?,?,?,?)");
    $st->execute([$restaurant_id, $user_id, $rating, $comment]);
    $review_id = (int)$pdo->lastInsertId();
    $action = 'inserted';
  }

  // อัปเดตค่าเฉลี่ย rating ในตารางร้าน
  $st = $pdo->prepare("SELECT ROUND(AVG(rating),2) AS avg_rating, COUNT(*) AS cnt FROM tb_review WHERE restaurant_id=?");
  $st->execute([$restaurant_id]);
  $agg = $st->fetch(PDO::FETCH_ASSOC);
  $avg_rating = $agg && isset($agg['avg_rating']) ? (float)$agg['avg_rating'] : null;

  if ($avg_rating !== null) {
    // ถ้าคอลัมน์ rating ไม่มี ให้คอมเมนต์บรรทัดนี้ทิ้ง
    $st = $pdo->prepare("UPDATE tb_restaurants SET rating=? WHERE restaurant_id=?");
    $st->execute([$avg_rating, $restaurant_id]);
  }

  $pdo->commit();

  echo json_encode([
    'status'      => 'success',
    'action'      => $action,
    'review_id'   => $review_id,
    'avg_rating'  => $avg_rating,
  ], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);

} catch (Throwable $e) {
  if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
  http_response_code(500);
  echo json_encode(['status'=>'error','message'=>$e->getMessage()]);
}
