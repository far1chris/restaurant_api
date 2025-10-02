<?php
header('Content-Type: application/json; charset=utf-8');

function pdo() {
  if (file_exists(__DIR__.'/db_connect.php')) { require __DIR__.'/db_connect.php'; if (isset($pdo)) return $pdo; }
  if (file_exists(__DIR__.'/config.php'))     { require __DIR__.'/config.php';     if (isset($pdo)) return $pdo; }
  if (file_exists(__DIR__.'/db.php'))         { require __DIR__.'/db.php';         if (isset($pdo)) return $pdo; }
  return new PDO('mysql:host=localhost;dbname=restaurant_db;charset=utf8mb4','root','',[
    PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC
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
function in_($k,$d=null){
  static $json=null;
  if ($json===null) {
    $ct = $_SERVER['CONTENT_TYPE'] ?? '';
    $json = (stripos($ct,'application/json')!==false)
      ? (json_decode(file_get_contents('php://input'),true) ?: []) : [];
  }
  return $_POST[$k] ?? $_GET[$k] ?? $json[$k] ?? $d;
}

try {
  $pdo = pdo();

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

  $pk   = columnExists($pdo,'tb_comment','comment_id') ? 'comment_id' : 'id';
  $tcol = columnExists($pdo,'tb_comment','text')       ? 'text'       : 'comment';

  $postId   = (int) in_('post_id', 0);
  $userId   = (int) in_('user_id', 0);
  $username = trim((string) in_('username', ''));
  $text     = trim((string) (in_('text','') ?: in_('comment','') ?: in_('content','')));

  if ($postId<=0 || $userId<=0 || $text==='') throw new Exception('bad params');

  // เติมชื่อให้ถ้าไม่ได้ส่งมา (ดึงจาก tb_user ถ้ามี)
  if ($username==='' && tableExists($pdo,'tb_user')) {
    $nameCol = columnExists($pdo,'tb_user','name') ? 'name' :
               (columnExists($pdo,'tb_user','username') ? 'username' : null);
    $idCol   = columnExists($pdo,'tb_user','user_id') ? 'user_id' :
               (columnExists($pdo,'tb_user','id') ? 'id' : null);
    if ($nameCol && $idCol) {
      $u = $pdo->prepare("SELECT {$nameCol} FROM tb_user WHERE {$idCol}=? LIMIT 1");
      $u->execute([$userId]);
      $username = (string)($u->fetchColumn() ?: '');
    }
  }

  $pdo->beginTransaction();
  $ins = $pdo->prepare("INSERT INTO tb_comment (post_id,user_id,username,`{$tcol}`) VALUES (?,?,?,?)");
  $ins->execute([$postId,$userId,$username,$text]);

  $newId = (int)$pdo->lastInsertId();
  if ($newId===0) { // เผื่อ PK ไม่ชื่อ id
    $q=$pdo->prepare("SELECT {$pk} FROM tb_comment WHERE post_id=? AND user_id=? ORDER BY {$pk} DESC LIMIT 1");
    $q->execute([$postId,$userId]);
    $newId=(int)$q->fetchColumn();
  }
  $q=$pdo->prepare("SELECT created_at FROM tb_comment WHERE {$pk}=?");
  $q->execute([$newId]);
  $createdAt = (string)$q->fetchColumn();

  // นับคอมเมนต์ด้วย tb_comment อย่างเดียว (ไม่ใช้ tb_post_comments)
  $commentCount = (int)$pdo->query("SELECT COUNT(*) FROM tb_comment WHERE post_id={$postId}")->fetchColumn();
  // like นับจาก tb_post_like ถ้ามี (จะใช้หรือไม่ใช้ก็ได้)
  $likeCount = tableExists($pdo,'tb_post_like')
    ? (int)$pdo->query("SELECT COUNT(*) FROM tb_post_like WHERE post_id={$postId}")->fetchColumn()
    : 0;

  $pdo->commit();

  echo json_encode([
    'status'=>'success',
    'post_id'=>$postId,
    'like_count'=>$likeCount,
    'comment_count'=>$commentCount,
    'comment'=>[
      'comment_id'=>$newId,
      'id'=>$newId,
      'post_id'=>$postId,
      'user_id'=>$userId,
      'username'=>$username,
      'text'=>$text,
      'created_at'=>$createdAt,
    ],
  ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

} catch (Throwable $e) {
  if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
  http_response_code(500);
  echo json_encode(['status'=>'error','message'=>$e->getMessage()], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}
