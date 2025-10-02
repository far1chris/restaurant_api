<?php
ob_clean();
header('Content-Type: application/json; charset=utf-8');
error_reporting(E_ALL & ~E_NOTICE & ~E_WARNING);
ini_set('display_errors', 0);

function pdo() {
  if (file_exists(__DIR__.'/db.php')) { require __DIR__.'/db.php'; if (isset($pdo)) return $pdo; }
  return new PDO('mysql:host=localhost;dbname=restaurant_db;charset=utf8mb4','root','',[
    PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC
  ]);
}
function tableExists(PDO $pdo, string $name): bool {
  $q = $pdo->prepare("SHOW TABLES LIKE :t"); $q->execute([':t'=>$name]); return (bool)$q->fetchColumn();
}
function columnExists(PDO $pdo, string $table, string $col): bool {
  $q=$pdo->prepare("SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
                    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME=:t AND COLUMN_NAME=:c LIMIT 1");
  $q->execute([':t'=>$table,':c'=>$col]); return (bool)$q->fetchColumn();
}
function indexExists(PDO $pdo, string $table, string $index): bool {
  $q=$pdo->prepare("SELECT 1 FROM INFORMATION_SCHEMA.STATISTICS
                    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME=:t AND INDEX_NAME=:i LIMIT 1");
  $q->execute([':t'=>$table,':i'=>$index]); return (bool)$q->fetchColumn();
}

try {
  $pdo = pdo();

  $limit  = isset($_REQUEST['limit'])  ? max(1,(int)$_REQUEST['limit'])  : 50;
  $offset = isset($_REQUEST['offset']) ? max(0,(int)$_REQUEST['offset']) : 0;
  $uid    = isset($_REQUEST['user_id'])? max(0,(int)$_REQUEST['user_id']) : 0;

  // comments table (ถ้ายังไม่มี)
  $pdo->exec("CREATE TABLE IF NOT EXISTS tb_comment (
    comment_id INT AUTO_INCREMENT PRIMARY KEY,
    post_id INT NOT NULL,
    user_id INT NOT NULL,
    username VARCHAR(120) NULL,
    text TEXT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    KEY idx_post(post_id)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

  // likes table index (อย่าล้มถ้ามีอยู่แล้ว)
  if (tableExists($pdo,'tb_post_like') && !indexExists($pdo,'tb_post_like','uq_post_user')) {
    try { $pdo->exec("ALTER TABLE tb_post_like ADD UNIQUE KEY uq_post_user (post_id, user_id)"); } catch (Throwable $e) {}
  }

  // ถ้าไม่มี tb_post เลย → ตอบลิสต์ว่าง ๆ
  if (!tableExists($pdo,'tb_post')) {
    echo json_encode([], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES); exit;
  }

  // join ร้านอาหาร (เลือกตามตารางที่มี)
  $restTable = null; $joinRestaurant = ''; $selectRestaurant = '';
  if (tableExists($pdo,'tb_restaurant')) {
    $restTable = 'tb_restaurant';
    $joinRestaurant = "LEFT JOIN tb_restaurant r ON r.id = p.restaurant_id";
  } elseif (tableExists($pdo,'tb_restaurants')) {
    $restTable = 'tb_restaurants';
    $joinRestaurant = "LEFT JOIN tb_restaurants r ON r.restaurant_id = p.restaurant_id";
  } elseif (tableExists($pdo,'restaurants')) {
    $restTable = 'restaurants';
    $joinRestaurant = "LEFT JOIN restaurants r ON r.id = p.restaurant_id";
  }
  if ($restTable) {
    $selectRestaurant = ",
      r.name AS restaurant_name,
      r.image_url AS restaurant_image,
      r.address AS restaurant_address,
      r.latitude, r.longitude";
  }

  // join ผู้ใช้ (มีคอลัมน์ไหนใช้ได้ก็หยิบ)
  $joinUser = ""; $selectUser = "";
  if (tableExists($pdo,'tb_user')) {
    $userKey = columnExists($pdo,'tb_user','user_id') ? 'user_id'
             : (columnExists($pdo,'tb_user','id') ? 'id' : null);
    if ($userKey) {
      $nameCol = columnExists($pdo,'tb_user','name') ? 'name'
               : (columnExists($pdo,'tb_user','username') ? 'username' : null);
      $joinUser = "LEFT JOIN tb_user u ON u.{$userKey} = p.user_id";
      if ($nameCol) $selectUser = ", u.{$nameCol} AS username";
    }
  }

  // นับ like/comment + ธง liked_by_me (ถ้าส่ง user_id มาและมีตาราง like)
  $commentCountExpr = "(SELECT COUNT(*) FROM tb_comment c WHERE c.post_id=p.post_id)";
  $likeCountExpr = tableExists($pdo,'tb_post_like')
    ? "(SELECT COUNT(*) FROM tb_post_like l WHERE l.post_id=p.post_id)"
    : "0";
  $likedCol = ($uid > 0 && tableExists($pdo,'tb_post_like'))
      ? "EXISTS(SELECT 1 FROM tb_post_like l2 WHERE l2.post_id=p.post_id AND l2.user_id=:uid) AS liked_by_me"
      : "0 AS liked_by_me";

  // fallback คอลัมน์วันที่
  $createdCol = columnExists($pdo,'tb_post','created_at') ? 'p.created_at'
              : (columnExists($pdo,'tb_post','timestamp') ? 'p.timestamp'
              : (columnExists($pdo,'tb_post','updated_at') ? 'p.updated_at'
              : 'NOW()'));

  $sql = "
    SELECT
      p.post_id, p.user_id, p.content, p.restaurant_id, {$createdCol} AS created_at
      {$selectUser}
      {$selectRestaurant}
      , {$likeCountExpr}    AS like_count
      , {$commentCountExpr} AS comment_count
      , {$likedCol}
    FROM tb_post p
    {$joinUser}
    {$joinRestaurant}
    ORDER BY {$createdCol} DESC
    LIMIT :limit OFFSET :offset
  ";
  $st = $pdo->prepare($sql);
  if ($uid > 0 && strpos($likedCol,'EXISTS(') !== false) {
    $st->bindValue(':uid', $uid, PDO::PARAM_INT);
  }
  $st->bindValue(':limit', $limit, PDO::PARAM_INT);
  $st->bindValue(':offset', $offset, PDO::PARAM_INT);
  $st->execute();

  $rows = $st->fetchAll();

  $out = [];
  foreach ($rows as $row) {
    $item = [
      'id'            => (int)$row['post_id'],
      'post_id'       => (int)$row['post_id'],
      'user_id'       => isset($row['user_id']) ? (int)$row['user_id'] : null,
      'username'      => $row['username'] ?? 'ผู้ใช้ทั่วไป',
      'content'       => $row['content'],
      'restaurant_id' => isset($row['restaurant_id']) ? (int)$row['restaurant_id'] : null,
      'created_at'    => $row['created_at'],
      'timestamp'     => $row['created_at'],
      'like_count'    => (int)($row['like_count'] ?? 0),
      'comment_count' => (int)($row['comment_count'] ?? 0),
      'liked_by_me'   => !empty($row['liked_by_me']) ? 1 : 0,
    ];
    if ($restTable && !empty($row['restaurant_id'])) {
      $item['restaurant'] = [
        'restaurant_id' => (int)$row['restaurant_id'],
        'id'            => (int)$row['restaurant_id'],
        'name'          => $row['restaurant_name'] ?? 'ร้านอาหาร',
        'image_url'     => $row['restaurant_image'] ?? null,
        'address'       => $row['restaurant_address'] ?? null,
        'latitude'      => isset($row['latitude']) ? (float)$row['latitude'] : null,
        'longitude'     => isset($row['longitude']) ? (float)$row['longitude'] : null,
      ];
    }
    $out[] = $item;
  }

  echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  exit;

} catch (Throwable $e) {
  http_response_code(500);
  echo json_encode(['status'=>'error','message'=>$e->getMessage()], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  exit;
}
