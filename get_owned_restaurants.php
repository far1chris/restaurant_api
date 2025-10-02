<?php
// get_owned_restaurants.php
// ดึง “ร้านของฉัน” ตาม user_id  และแนบรูป (เอารูปเมนูแรกก่อน ถ้าไม่มีใช้รูปร้าน)

if (ob_get_level()) { ob_clean(); }
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

require __DIR__ . '/config.php'; // <-- มี $pdo (PDO)

$uid   = isset($_GET['user_id']) ? (int)$_GET['user_id'] : 0;
$debug = isset($_GET['debug']) ? (int)$_GET['debug'] : 0;
if ($uid <= 0) { echo json_encode([]); exit; }

/* ---------- helpers ---------- */
function abs_url(string $u): string {
  $u = trim($u);
  if ($u === '' || stripos($u,'picsum.photos')!==false || stripos($u,'via.placeholder.com')!==false) return '';
  if (preg_match('#^https?://#i',$u)) return $u;
  $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS']!=='off') ? 'https':'http';
  $host   = $_SERVER['HTTP_HOST'] ?? '10.0.2.2';
  $base   = rtrim(dirname($_SERVER['SCRIPT_NAME']), '/\\');
  return $scheme.'://'.$host.$base.'/'.ltrim($u,'/');
}
function col_exists(PDO $pdo, string $table, string $col): bool {
  try {
    $st = $pdo->query("SHOW COLUMNS FROM `$table` LIKE ".$pdo->quote($col));
    return $st && $st->rowCount() > 0;
  } catch (Throwable $e) { return false; }
}
function table_exists(PDO $pdo, string $table): bool {
  try {
    $st = $pdo->query("SHOW TABLES LIKE ".$pdo->quote($table));
    return $st && $st->rowCount() > 0;
  } catch (Throwable $e) { return false; }
}

/* ---------- schema probes ---------- */
$hasOwn   = col_exists($pdo, 'tb_restaurants', 'owner_user_id');
$hasUser  = col_exists($pdo, 'tb_restaurants', 'user_id');
$hasDel   = col_exists($pdo, 'tb_restaurants', 'deleted_at');
$hasRImg  = col_exists($pdo, 'tb_restaurants', 'image_url');
$hasFood  = table_exists($pdo, 'tb_fooditem');
$hasBP    = table_exists($pdo, 'tb_business_profile');

/* ---------- SQL ---------- */
$select = "
SELECT
  r.restaurant_id,
  r.name,
  r.rating,
  r.latitude,
  r.longitude,
  r.address,
  r.opening_hour,
  r.phone
";
$select .= $hasRImg ? ", r.image_url AS restaurant_image_url" : ", NULL AS restaurant_image_url";
$select .= ",
  COALESCE(f.name, r.name) AS display_name,
  f.name        AS food_name,
  f.description AS food_description,
  f.image_url   AS food_image_url
";

$joinFood = "";
if ($hasFood) {
  // เมนูแรกของแต่ละร้าน
  $joinFood = "
LEFT JOIN (
  SELECT fi.*
  FROM tb_fooditem fi
  JOIN (
    SELECT restaurant_id, MIN(food_id) AS min_id
    FROM tb_fooditem
    GROUP BY restaurant_id
  ) x ON x.restaurant_id = fi.restaurant_id AND x.min_id = fi.food_id
) f ON f.restaurant_id = r.restaurant_id
";
} else {
  $joinFood = " ";
}

$where = [];
if ($hasOwn && $hasUser) {
  $where[] = "(r.owner_user_id = :uid OR r.user_id = :uid)";
} elseif ($hasOwn) {
  $where[] = "r.owner_user_id = :uid";
} elseif ($hasUser) {
  $where[] = "r.user_id = :uid";
} else {
  // ไม่มีคอลัมน์ map เจ้าของ → พยายาม map ผ่าน tb_business_profile
  if ($hasBP) {
    $where[] = "EXISTS (SELECT 1 FROM tb_business_profile bp WHERE bp.restaurant_id = r.restaurant_id AND bp.user_id = :uid)";
  } else {
    echo json_encode([]); exit;
  }
}
if ($hasDel) {
  $where[] = "(r.deleted_at IS NULL OR r.deleted_at = '0000-00-00 00:00:00')";
}

$sql = $select . "
FROM tb_restaurants r
$joinFood
" . (count($where) ? "WHERE ".implode(" AND ", $where) : "") . "
ORDER BY r.restaurant_id DESC
";

$st = $pdo->prepare($sql);
$st->bindValue(':uid', $uid, PDO::PARAM_INT);
$st->execute();

$out = [];
while ($row = $st->fetch(PDO::FETCH_ASSOC)) {
  $row['restaurant_id'] = (int)$row['restaurant_id'];
  $row['rating']        = isset($row['rating']) ? (float)$row['rating'] : null;
  $row['latitude']      = isset($row['latitude']) ? (float)$row['latitude'] : null;
  $row['longitude']     = isset($row['longitude']) ? (float)$row['longitude'] : null;

  // absolute image + cover
  $menuUrl = abs_url((string)($row['food_image_url'] ?? ''));
  $shopUrl = abs_url((string)($row['restaurant_image_url'] ?? ''));

  $row['menu_image_url']       = $menuUrl;
  $row['restaurant_image_url'] = $shopUrl;
  $row['cover_image_url']      = ($menuUrl !== '') ? $menuUrl : $shopUrl;

  // เพื่อความเข้ากันได้กับแอป (ใช้ food_image_url เป็นรูปปกด้วย)
  $row['food_image_url'] = $row['cover_image_url'];

  $out[] = $row;
}

/* ---------- output ---------- */
if ($debug) {
  echo json_encode([
    'restaurants' => $out,
    'debug' => [
      'hasOwn'=>$hasOwn, 'hasUser'=>$hasUser, 'hasDel'=>$hasDel,
      'hasFood'=>$hasFood, 'hasBP'=>$hasBP,
      'where' => $where,
    ],
  ], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
} else {
  echo json_encode($out, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
}
