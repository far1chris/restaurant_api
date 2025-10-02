<?php
require __DIR__ . '/config.php';
header('Content-Type: application/json; charset=utf-8');

$userId = isset($_GET['user_id']) ? (int)$_GET['user_id'] : 0;
if ($userId <= 0) {
  http_response_code(400);
  echo json_encode(['status'=>'error','message'=>'Missing user_id'], JSON_UNESCAPED_UNICODE);
  exit;
}

// --- helper: ตรวจว่ามีคอลัมน์ในตารางหรือไม่ ---
function hasColumn(PDO $pdo, string $table, string $col): bool {
  try {
    $st = $pdo->query("SHOW COLUMNS FROM `$table` LIKE " . $pdo->quote($col));
    return (bool)$st->fetch();
  } catch (Throwable $e) {
    return false;
  }
}

// เลือกคอลัมน์รายละเอียดแบบยืดหยุ่น (details_json หรือ details)
$detailsCol = null;
if (hasColumn($pdo, 'tb_restaurants', 'details_json')) {
  $detailsCol = 'details_json';
} elseif (hasColumn($pdo, 'tb_restaurants', 'details')) {
  $detailsCol = 'details';
}
$detailsSelect = $detailsCol ? "r.`$detailsCol` AS details," : "NULL AS details,";

// ตารางหมวดหมู่ของคุณคือ tb_category และชื่อคอลัมน์ category_name
$catTable   = 'tb_category';
$catNameCol = 'category_name';

$sql = "
SELECT 
  r.restaurant_id,
  r.name,
  r.rating,
  r.latitude,
  r.longitude,
  r.address,
  r.phone,
  r.opening_hour,
  r.image_url,
  r.category_id,
  c.`$catNameCol` AS category_name,
  r.avg_price,
  $detailsSelect
  f.name        AS food_name,
  f.description AS food_description,
  f.image_url   AS food_image_url
FROM tb_bookmark b
JOIN tb_restaurants r ON b.restaurant_id = r.restaurant_id
LEFT JOIN (
  SELECT t1.*
  FROM tb_fooditem t1
  JOIN (
    SELECT restaurant_id, MIN(food_id) AS min_id
    FROM tb_fooditem
    GROUP BY restaurant_id
  ) m ON m.restaurant_id = t1.restaurant_id AND m.min_id = t1.food_id
) f ON f.restaurant_id = r.restaurant_id
LEFT JOIN `$catTable` c ON r.category_id = c.category_id
WHERE b.user_id = :uid
ORDER BY b.created_at DESC, r.restaurant_id DESC
";

try {
  $stmt = $pdo->prepare($sql);
  $stmt->execute([':uid' => $userId]);
  $rows = $stmt->fetchAll();

  echo json_encode([
    'status' => 'success',
    'count'  => count($rows),
    'data'   => $rows,
  ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (Throwable $e) {
  http_response_code(500);
  echo json_encode(['status'=>'error','message'=>$e->getMessage()], JSON_UNESCAPED_UNICODE);
}
