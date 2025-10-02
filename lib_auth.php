<?php
function requireBusinessApproved(PDO $pdo, int $uid) {
  $st = $pdo->prepare("SELECT business_status FROM tb_user WHERE user_id=?");
  $st->execute([$uid]);
  $status = $st->fetchColumn();
  if ($status !== 'approved') {
    http_response_code(403);
    echo json_encode(['status'=>'error','message'=>'บัญชีนี้ยังไม่เป็นผู้ประกอบการที่อนุมัติ'], JSON_UNESCAPED_UNICODE);
    exit;
  }
}

function requireRestaurantOwner(PDO $pdo, int $uid, int $rid) {
  $st = $pdo->prepare("SELECT owner_user_id FROM tb_restaurants WHERE restaurant_id=? AND deleted_at IS NULL");
  $st->execute([$rid]);
  $owner = (int)$st->fetchColumn();
  if ($owner !== $uid) {
    http_response_code(403);
    echo json_encode(['status'=>'error','message'=>'ไม่ได้เป็นเจ้าของร้านนี้'], JSON_UNESCAPED_UNICODE);
    exit;
  }
}
