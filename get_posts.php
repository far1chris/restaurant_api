<?php
header('Content-Type: application/json; charset=utf-8');

function pdo() {
  if (file_exists(__DIR__.'/db.php')) { require __DIR__.'/db.php'; if (isset($pdo)) return $pdo; }
  return new PDO('mysql:host=localhost;dbname=restaurant_db;charset=utf8mb4','root','',[
    PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC
  ]);
}
function exists(PDO $pdo, $t) {
  $q=$pdo->prepare("SHOW TABLES LIKE :t"); $q->execute([':t'=>$t]); return (bool)$q->fetchColumn();
}

try {
  $pdo = pdo();

  $limit  = isset($_GET['limit'])  ? max(1,(int)$_GET['limit'])  : 50;
  $offset = isset($_GET['offset']) ? max(0,(int)$_GET['offset']) : 0;
  $viewer = isset($_GET['user_id']) ? (int)$_GET['user_id'] : 0; // <-- ผู้ที่กำลังดู เพื่อเช็ค liked_by_me

  // ตารางร้านที่มีอยู่จริง
  $restTable = null;
  foreach (['tb_restaurant','tb_restaurants','restaurants'] as $t) {
    if (exists($pdo,$t)) { $restTable = $t; break; }
  }

  $joinRestaurant = '';
  $selectRestaurant = '';
  if ($restTable) {
    $joinRestaurant = "LEFT JOIN {$restTable} r ON r.restaurant_id = p.restaurant_id";
    $selectRestaurant = ",
      r.name  AS restaurant_name,
      r.image_url AS restaurant_image,
      r.address AS restaurant_address,
      r.latitude, r.longitude";
  }

  $joinUser = exists($pdo,'tb_user') ? "LEFT JOIN tb_user u ON u.user_id = p.user_id" : "";
  $selectUser = exists($pdo,'tb_user') ? ", u.name AS username" : "";

  // รวมยอดไลก์/คอมเมนต์ และเช็ค liked_by_me
  $sql = "
    SELECT 
      p.post_id, p.user_id, p.content, p.restaurant_id, p.created_at
      {$selectUser}
      {$selectRestaurant}
      , COALESCE(lc.like_count,0)       AS like_count
      , COALESCE(cc.comment_count,0)    AS comment_count
      , CASE WHEN ul.user_id IS NULL THEN 0 ELSE 1 END AS user_liked
    FROM tb_post p
    {$joinUser}
    {$joinRestaurant}
    LEFT JOIN (
      SELECT post_id, COUNT(*) AS like_count
      FROM tb_post_like GROUP BY post_id
    ) lc ON lc.post_id = p.post_id
    LEFT JOIN (
      SELECT post_id, COUNT(*) AS comment_count
      FROM tb_comment GROUP BY post_id
    ) cc ON cc.post_id = p.post_id
    LEFT JOIN tb_post_like ul
      ON ul.post_id = p.post_id AND ul.user_id = :viewer
    ORDER BY p.created_at DESC
    LIMIT :limit OFFSET :offset
  ";

  $st = $pdo->prepare($sql);
  $st->bindValue(':viewer', $viewer, PDO::PARAM_INT);
  $st->bindValue(':limit',  $limit,  PDO::PARAM_INT);
  $st->bindValue(':offset', $offset, PDO::PARAM_INT);
  $st->execute();

  $rows = $st->fetchAll();
  $out = [];
  foreach ($rows as $row) {
    $item = [
      'id'=>(int)$row['post_id'],
      'post_id'=>(int)$row['post_id'],
      'user_id'=>(int)$row['user_id'],
      'username'=>$row['username'] ?? 'ผู้ใช้ทั่วไป',
      'content'=>$row['content'],
      'restaurant_id'=> isset($row['restaurant_id']) ? (int)$row['restaurant_id'] : null,
      'created_at'=>$row['created_at'],
      'timestamp'=>$row['created_at'],
      'like_count'=>(int)$row['like_count'],
      'comment_count'=>(int)$row['comment_count'],
      'user_liked'=>(int)$row['user_liked'],
    ];
    if ($restTable && !empty($row['restaurant_id'])) {
      $item['restaurant'] = [
        'restaurant_id'=>(int)$row['restaurant_id'],
        'id'=>(int)$row['restaurant_id'],
        'name'=>$row['restaurant_name'] ?? 'ร้านอาหาร',
        'image_url'=>$row['restaurant_image'] ?? null,
        'address'=>$row['restaurant_address'] ?? null,
        'latitude'=> isset($row['latitude']) ? (float)$row['latitude'] : null,
        'longitude'=> isset($row['longitude']) ? (float)$row['longitude'] : null,
      ];
    }
    $out[] = $item;
  }
  echo json_encode($out, JSON_UNESCAPED_UNICODE);

} catch (Throwable $e) {
  http_response_code(500);
  echo json_encode(['status'=>'error','message'=>$e->getMessage()]);
}
