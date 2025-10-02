<?php
// delete_owned_restaurant.php — soft delete ร้านโดยเจ้าของ
ob_clean();
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib_auth.php';

try {
  // รับได้ทั้ง JSON body และ form/query
  $raw = file_get_contents('php://input');
  $in  = $raw ? (json_decode($raw, true) ?: []) : [];
  $in  = array_merge($_GET, $_POST, is_array($in) ? $in : []);

  $uid = (int)($in['user_id'] ?? 0);
  $rid = (int)($in['restaurant_id'] ?? 0);

  if ($uid <= 0 || $rid <= 0) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => 'user_id & restaurant_id required'], JSON_UNESCAPED_UNICODE);
    exit;
  }

  // เช็คสิทธิ์ตามระบบเดิม
  requireBusinessApproved($pdo, $uid);     // ต้องได้รับอนุมัติเป็นผู้ประกอบการ
  requireRestaurantOwner($pdo, $uid, $rid); // ต้องเป็นเจ้าของร้านนี้

  // ทำ soft delete โดยใช้ deleted_at (ไม่มี is_deleted)
  $sql = "UPDATE tb_restaurants
          SET deleted_at = NOW()
          WHERE restaurant_id = ?
            AND owner_user_id = ?
            AND deleted_at IS NULL";
  $st  = $pdo->prepare($sql);
  $st->execute([$rid, $uid]);

  if ($st->rowCount() === 0) {
    // อาจลบไปแล้ว หรือไม่พบ/ไม่ใช่เจ้าของ (กันกรณี race condition)
    http_response_code(404);
    echo json_encode(['status' => 'error', 'message' => 'not found or already deleted'], JSON_UNESCAPED_UNICODE);
    exit;
  }

  echo json_encode(['status' => 'success', 'message' => 'deleted'], JSON_UNESCAPED_UNICODE);

} catch (Throwable $e) {
  http_response_code(500);
  echo json_encode(['status' => 'error', 'message' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
}
