<?php
header('Content-Type: application/json; charset=utf-8');
require __DIR__.'/db.php'; // ต้องได้ $pdo (PDO) และไม่ echo/print อะไร

$pid = (int)($_REQUEST['post_id'] ?? 0);
$uid = (int)($_REQUEST['user_id'] ?? 0);
if ($pid <= 0 || $uid <= 0) {
  http_response_code(400);
  echo json_encode(['status'=>'error','message'=>'bad params']);
  exit;
}

/* ensure table & unique key */
$pdo->exec("CREATE TABLE IF NOT EXISTS tb_post_like (
  id INT AUTO_INCREMENT PRIMARY KEY,
  post_id INT NOT NULL,
  user_id INT NOT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_post_user (post_id, user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

try {
  $liked = null;

  // 1) try like (insert)
  $ins = $pdo->prepare("INSERT INTO tb_post_like(post_id,user_id) VALUES(?,?)");
  try {
    $ins->execute([$pid, $uid]);
    $liked = true;
  } catch (PDOException $e) {
    // 1062 = duplicate -> unlike
    if (($e->errorInfo[1] ?? 0) == 1062) {
      $pdo->prepare("DELETE FROM tb_post_like WHERE post_id=? AND user_id=?")
          ->execute([$pid, $uid]);
      $liked = false;
    } else {
      throw $e;
    }
  }

  // 2) count
  $st = $pdo->prepare("SELECT COUNT(*) FROM tb_post_like WHERE post_id=?");
  $st->execute([$pid]);
  $count = (int)$st->fetchColumn();

  echo json_encode(['status'=>'ok','liked'=>$liked,'like_count'=>$count],
                   JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
} catch (Throwable $e) {
  http_response_code(500);
  echo json_encode(['status'=>'error','message'=>$e->getMessage()]);
}
