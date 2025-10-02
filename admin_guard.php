<?php
function json_error(int $code, string $msg) {
  http_response_code($code);
  echo json_encode(['status'=>'error','message'=>$msg], JSON_UNESCAPED_UNICODE);
  exit;
}

function require_admin(PDO $pdo, int $userId): void {
  if ($userId <= 0) json_error(401, 'missing admin_user_id');

  $stmt = $pdo->prepare('SELECT role, status FROM tb_user WHERE user_id = ?');
  $stmt->execute([$userId]);
  $row = $stmt->fetch(PDO::FETCH_ASSOC);
  if (!$row)                 json_error(401, "user $userId not found");
  if ($row['role'] !== 'admin')   json_error(403, "user $userId is not admin");
  if ($row['status'] !== 'active') json_error(403, "user $userId is not active");
}
