<?php
header('Content-Type: application/json; charset=utf-8');

function pdo() {
  if (file_exists(__DIR__.'/db.php')) { require __DIR__.'/db.php'; if (isset($pdo)) return $pdo; }
  return new PDO('mysql:host=localhost;dbname=restaurant_db;charset=utf8mb4','root','',[
    PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC
  ]);
}
function tableExists(PDO $pdo, string $name): bool {
  $q=$pdo->prepare("SHOW TABLES LIKE :t"); $q->execute([':t'=>$name]); return (bool)$q->fetchColumn();
}
function columnExists(PDO $pdo, string $table, string $col): bool {
  $q=$pdo->prepare("SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
                    WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=:t AND COLUMN_NAME=:c LIMIT 1");
  $q->execute([':t'=>$table, ':c'=>$col]); return (bool)$q->fetchColumn();
}

try {
  $pdo = pdo();

  // ensure table = tb_comment
  if (!tableExists($pdo,'tb_comment')) {
    $pdo->exec("CREATE TABLE tb_comment (
      comment_id INT AUTO_INCREMENT PRIMARY KEY,
      post_id INT NOT NULL,
      user_id INT NOT NULL,
      username VARCHAR(120) NULL,
      `text` TEXT NOT NULL,
      created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
      KEY idx_post(post_id), KEY idx_user(user_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
  }

  $postId = (int)($_GET['post_id'] ?? 0);
  $limit  = max(1, (int)($_GET['limit'] ?? 200));
  $offset = max(0, (int)($_GET['offset'] ?? 0));
  $order  = strtolower($_GET['order'] ?? 'asc'); // asc | desc
  if ($postId<=0) throw new Exception('post_id is required');

  // real column names (กันเคสสคีมาเดิม)
  $pk   = columnExists($pdo,'tb_comment','comment_id') ? 'comment_id' : 'id';
  $tcol = columnExists($pdo,'tb_comment','text')       ? 'text'       : 'comment';
  $dir  = ($order==='desc') ? 'DESC' : 'ASC';

  $sql = "
    SELECT
      {$pk}         AS id,
      {$pk}         AS comment_id,
      post_id,
      user_id,
      COALESCE(username,'ผู้ใช้ทั่วไป') AS username,
      `{$tcol}`     AS `text`,
      created_at
    FROM tb_comment
    WHERE post_id = :pid
    ORDER BY created_at {$dir}, {$pk} {$dir}
    LIMIT :limit OFFSET :offset
  ";
  $st = $pdo->prepare($sql);
  $st->bindValue(':pid', $postId, PDO::PARAM_INT);
  $st->bindValue(':limit', $limit, PDO::PARAM_INT);
  $st->bindValue(':offset', $offset, PDO::PARAM_INT);
  $st->execute();

  echo json_encode($st->fetchAll(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

} catch (Throwable $e) {
  http_response_code(500);
  echo json_encode(['status'=>'error','message'=>$e->getMessage()], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}
