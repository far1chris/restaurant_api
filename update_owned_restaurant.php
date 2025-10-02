<?php
ob_clean(); header('Content-Type: application/json; charset=utf-8');
require_once 'config.php'; require_once 'lib_auth.php';

try {
  $in = json_decode(file_get_contents('php://input'), true) ?? [];
  $uid = (int)($in['user_id'] ?? 0);
  $rid = (int)($in['restaurant_id'] ?? 0);
  if ($uid<=0 || $rid<=0) { http_response_code(400); echo json_encode(['status'=>'error','message'=>'user_id & restaurant_id required']); exit; }

  requireBusinessApproved($pdo, $uid);
  requireRestaurantOwner($pdo, $uid, $rid);

  // ฟิลด์ที่อนุญาตให้แก้
  $fields = ['name','category_id','address','avg_price','opening_hour','phone','latitude','longitude','rating'];
  $set = []; $bind = [':rid'=>$rid];
  foreach ($fields as $f) {
    if (array_key_exists($f, $in)) {
      $set[] = "$f = :$f";
      $bind[":$f"] = is_null($in[$f]) ? null : (is_numeric($in[$f]) ? (float)$in[$f] : trim($in[$f]));
    }
  }
  if (!$set) { echo json_encode(['status'=>'success','message'=>'nothing to update']); exit; }

  $sql = "UPDATE tb_restaurants SET ".implode(',', $set).", updated_at = NOW() WHERE restaurant_id=:rid AND deleted_at IS NULL";
  $pdo->prepare($sql)->execute($bind);

  echo json_encode(['status'=>'success','message'=>'updated'], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
  http_response_code(500);
  echo json_encode(['status'=>'error','message'=>$e->getMessage()], JSON_UNESCAPED_UNICODE);
}
