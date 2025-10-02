<?php
require 'config.php';
header('Content-Type: application/json; charset=utf-8');

$data = json_decode(file_get_contents('php://input'), true) ?: [];
$userId = (int)($data['user_id'] ?? 0);
$prefs  = $data['preferences'] ?? null;

if ($userId <= 0 || !is_array($prefs)) {
  http_response_code(400);
  echo json_encode(['status'=>'error','message'=>'invalid input']); exit;
}

$stmt = $pdo->prepare('UPDATE tb_user SET preferences = :prefs WHERE user_id = :uid');
$ok = $stmt->execute([':prefs'=>json_encode($prefs, JSON_UNESCAPED_UNICODE), ':uid'=>$userId]);
echo json_encode(['status'=>$ok?'success':'error']);
