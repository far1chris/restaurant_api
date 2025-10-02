<?php
ob_clean();
header('Content-Type: application/json; charset=utf-8');
require 'config.php';

$in = json_decode(file_get_contents('php://input'), true) ?: [];
$rid    = (int)($in['report_id'] ?? 0);
$status = trim((string)($in['status'] ?? '')); // 'Resolved' | 'Rejected'

if ($rid<=0 || !in_array($status, ['Resolved','Rejected'], true)) {
  http_response_code(400);
  echo json_encode(['status'=>'error','message'=>'bad params']); exit;
}

$stmt = $pdo->prepare("UPDATE tb_report SET status=? WHERE report_id=?");
$ok = $stmt->execute([$status, $rid]);

echo json_encode($ok ? ['status'=>'success'] : ['status'=>'error']);
