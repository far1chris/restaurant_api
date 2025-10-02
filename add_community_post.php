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
  $q = $pdo->prepare("SHOW TABLES LIKE :t");
  $q->execute([':t'=>$name]);
  return (bool)$q->fetchColumn();
}
function columnExists(PDO $pdo, string $table, string $col): bool {
  $q = $pdo->prepare("
    SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c
    LIMIT 1
  ");
  $q->execute([':t'=>$table, ':c'=>$col]);
  return (bool)$q->fetchColumn();
}

/** ดึง JSON ถ้ามี; ถ้าไม่ใช่ JSON จะใช้ $_POST */
function inBody(): array {
  $raw = file_get_contents('php://input');
  if ($raw) {
    $data = json_decode($raw, true);
    if (is_array($data)) return $data;
  }
  return $_POST ?? [];
}

try {
  $pdo = pdo();

  // --- เตรียมตารางที่จำเป็น (รันครั้งแรกจะสร้างให้) ---
  $pdo->exec("CREATE TABLE IF NOT EXISTS tb_post (
    post_id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    content TEXT NOT NULL,
    restaurant_id INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_user(user_id),
    INDEX idx_restaurant(restaurant_id),
    INDEX idx_created_at(created_at)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

  // ตาราง like/comment (สำหรับนับในอนาคต)
  $pdo->exec("CREATE TABLE IF NOT EXISTS tb_post_like (
    post_id INT NOT NULL, user_id INT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (post_id, user_id),
    INDEX idx_like_post(post_id)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
  $pdo->exec("CREATE TABLE IF NOT EXISTS tb_post_comment (
    id INT AUTO_INCREMENT PRIMARY KEY,
    post_id INT NOT NULL,
    user_id INT NOT NULL,
    comment TEXT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_cmt_post (post_id)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

  // --- อ่านอินพุต ---
  $in   = inBody();
  $userId = (int)($in['user_id'] ?? 0);
  $username = trim((string)($in['username'] ?? $in['user_name'] ?? '')); // แค่ใช้คืนค่า ไม่ได้เก็บในตาราง
  $content  = trim((string)($in['content'] ?? $in['text'] ?? ''));
  $restaurantId = isset($in['restaurant_id']) ? (int)$in['restaurant_id'] : null;
  $restaurantName  = isset($in['restaurant_name'])  ? trim((string)$in['restaurant_name'])  : null;
  $restaurantImage = isset($in['restaurant_image']) ? trim((string)$in['restaurant_image']) : null;

  if ($userId <= 0 || $content === '') {
    throw new Exception('bad params: user_id/content required');
  }

  // --- บันทึกโพสต์ ---
  $pdo->beginTransaction();
  $stmt = $pdo->prepare("INSERT INTO tb_post(user_id, content, restaurant_id) VALUES(?,?,?)");
  $stmt->execute([$userId, $content, $restaurantId ?: null]);
  $postId = (int)$pdo->lastInsertId();

  $tsStmt = $pdo->prepare("SELECT created_at, restaurant_id FROM tb_post WHERE post_id=?");
  $tsStmt->execute([$postId]);
  $row = $tsStmt->fetch();
  $createdAt = $row['created_at'] ?? date('Y-m-d H:i:s');
  $restaurantId = isset($row['restaurant_id']) ? (int)$row['restaurant_id'] : ($restaurantId ?: null);
  $pdo->commit();

  // --- ดึงข้อมูลร้าน (ถ้ามี) เพื่อแนบในผลลัพธ์ ---
  $restaurant = null;
  if ($restaurantId && $restaurantId > 0) {
    $restTable = null; $keyCol = null;
    if (tableExists($pdo,'tb_restaurant'))      { $restTable='tb_restaurant';   $keyCol='id'; }
    elseif (tableExists($pdo,'tb_restaurants')) { $restTable='tb_restaurants';  $keyCol='restaurant_id'; }
    elseif (tableExists($pdo,'restaurants'))    { $restTable='restaurants';     $keyCol='id'; }

    if ($restTable && $keyCol) {
      // เลือกคอลัมน์อย่างปลอดภัยตามที่มีจริง
      $nameCol = columnExists($pdo,$restTable,'name') ? 'name' : null;
      $imgCol  = columnExists($pdo,$restTable,'image_url') ? 'image_url' : null;
      $foodCol = columnExists($pdo,$restTable,'food_image_url') ? 'food_image_url' : null;
      $addrCol = columnExists($pdo,$restTable,'address') ? 'address' : null;
      $latCol  = columnExists($pdo,$restTable,'latitude') ? 'latitude' : null;
      $lngCol  = columnExists($pdo,$restTable,'longitude') ? 'longitude' : null;

      $cols = ["{$keyCol} AS restaurant_id"];
      if ($nameCol) $cols[] = "{$nameCol} AS name";
      if ($imgCol)  $cols[] = "{$imgCol} AS image_url";
      if ($foodCol) $cols[] = "{$foodCol} AS food_image_url";
      if ($addrCol) $cols[] = "{$addrCol} AS address";
      if ($latCol)  $cols[] = "{$latCol} AS latitude";
      if ($lngCol)  $cols[] = "{$lngCol} AS longitude";

      $sql = "SELECT ".implode(',', $cols)." FROM {$restTable} WHERE {$keyCol} = :rid LIMIT 1";
      $rs = $pdo->prepare($sql);
      $rs->execute([':rid'=>$restaurantId]);
      $r = $rs->fetch();
      if ($r) {
        // ถ้าไม่มี food_image_url ให้ fallback เป็น image_url
        if (!empty($r['image_url']) && empty($r['food_image_url'])) {
          $r['food_image_url'] = $r['image_url'];
        }
        // ทำให้ key ตรงตามรูปแบบฝั่งแอป
        $restaurant = [
          'restaurant_id' => (int)($r['restaurant_id'] ?? $restaurantId),
          'id'            => (int)($r['restaurant_id'] ?? $restaurantId),
          'name'          => $r['name'] ?? ($restaurantName ?: 'ร้านอาหาร'),
          'image_url'     => $r['image_url'] ?? $restaurantImage,
          'food_image_url'=> $r['food_image_url'] ?? ($r['image_url'] ?? $restaurantImage),
          'address'       => $r['address'] ?? null,
          'latitude'      => isset($r['latitude'])  ? (float)$r['latitude']  : null,
          'longitude'     => isset($r['longitude']) ? (float)$r['longitude'] : null,
        ];
      }
    }
  }

  // ถ้ายังไม่มีข้อมูลร้านจาก DB แต่อินพุตมีชื่อ/รูป → แนบไว้ให้ UI แสดงได้
  if ($restaurant === null && ($restaurantId || $restaurantName || $restaurantImage)) {
    $restaurant = [
      'restaurant_id' => (int)($restaurantId ?? 0),
      'id'            => (int)($restaurantId ?? 0),
      'name'          => $restaurantName ?? 'ร้านอาหาร',
      'image_url'     => $restaurantImage,
      'food_image_url'=> $restaurantImage,
    ];
  }

  // --- ส่งกลับ (เคาน์เตอร์เริ่มต้น 0 และ liked_by_me=false) ---
  echo json_encode([
    'status' => 'success',
    'id'     => $postId,
    'post_id'=> $postId,
    'user_id'=> $userId,
    'username'=> $username,     // อาจว่าง หากไม่ได้ส่งมา
    'content'=> $content,
    'restaurant_id'=> $restaurantId,
    'created_at'   => $createdAt,
    'timestamp'    => $createdAt,
    'like_count'   => 0,
    'comment_count'=> 0,
    'liked_by_me'  => false,
    'restaurant'   => $restaurant,
  ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

} catch (Throwable $e) {
  if (isset($pdo) && $pdo->inTransaction()) { $pdo->rollBack(); }
  http_response_code(500);
  echo json_encode(['status'=>'error','message'=>$e->getMessage()], JSON_UNESCAPED_UNICODE);
}
