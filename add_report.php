<?php
ob_clean();
header('Content-Type: application/json; charset=utf-8');
require 'config.php';

try {
  $in = json_decode(file_get_contents('php://input'), true) ?: [];

  $userId = (int)($in['user_id'] ?? 0);
  $restId = (int)($in['restaurant_id'] ?? 0);
  $reviewId = isset($in['review_id']) ? (int)$in['review_id'] : null; // optional
  $issue   = trim((string)($in['issue_type'] ?? 'อื่นๆ'));
  $details = trim((string)($in['details'] ?? ''));

  if ($userId<=0 || $restId<=0) {
    http_response_code(400);
    echo json_encode(['status'=>'error','message'=>'bad params']); exit;
  }

  $stmt = $pdo->prepare("
    INSERT INTO tb_report (user_id, restaurant_id, review_id, issue_type, details, status)
    VALUES (?, ?, ?, ?, ?, 'Pending')
  ");
  $ok = $stmt->execute([$userId, $restId, $reviewId, $issue, $details]);

  echo json_encode($ok
    ? ['status'=>'success','report_id'=>$pdo->lastInsertId()]
    : ['status'=>'error','message'=>'insert failed']
  , JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
} catch (Throwable $e) {
  http_response_code(500);
  echo json_encode(['status'=>'error','message'=>$e->getMessage()]);
}
