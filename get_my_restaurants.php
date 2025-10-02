<?php
// get_owned_restaurants.php (PDO, flexible schema)
// ดึงร้านของ user และแนบรูป cover: เอารูป "เมนูแรก" ก่อน ถ้าไม่มีค่อยใช้ "รูปร้าน"

if (ob_get_level()) { ob_clean(); }
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

require_once __DIR__ . '/config.php'; // ให้ $pdo พร้อมใช้งาน (charset=utf8mb4)

// ---------- BASE URL สำหรับทำ absolute image ----------
$scheme   = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$host     = $_SERVER['HTTP_HOST'] ?? '10.0.2.2';
$basePath = rtrim(dirname($_SERVER['SCRIPT_NAME']), '/\\');
$BASE     = "{$scheme}://{$host}{$basePath}";
// ถ้าโฮสต์ไว้ใต้ path ตายตัวให้ใช้แบบนี้แทน
// $BASE  = rtrim('http://10.0.2.2/restaurant_api', '/');

// ---------- helpers ----------
function tableExists(PDO $pdo, string $table): bool {
  try {
    $st = $pdo->prepare("SHOW TABLES LIKE ?");
    $st->execute([$table]);
    return (bool)$st->fetchColumn();
  } catch (Throwable $e) { return false; }
}
function colExists(PDO $pdo, string $table, string $col): bool {
  try {
    $st = $pdo->prepare("SHOW COLUMNS FROM `$table` LIKE ?");
    $st->execute([$col]);
    return (bool)$st->fetchColumn();
  } catch (Throwable $e) { return false; }
}
function absImage(string $BASE, ?string $u): string {
  $u = trim((string)$u);
  if ($u === '' || stripos($u, 'via.placeholder.com') !== false || stripos($u, 'picsum.photos') !== false) {
    return '';
  }
  if (preg_match('#^https?://#i', $u)) return $u;
  return $BASE . '/' . ltrim($u, '/');
}

// ---------- params ----------
$uid = isset($_GET['user_id']) ? (int)$_GET['user_id'] : 0;
if ($uid <= 0) { http_response_code(400); echo json_encode(['status'=>'error','message'=>'user_id required']); exit; }

// ---------- schema detection ----------
$useBP    = tableExists($pdo, 'tb_business_profile');
$hasOwn   = colExists($pdo, 'tb_restaurants', 'owner_user_id');
$hasUser  = colExists($pdo, 'tb_restaurants', 'user_id');
$hasDel   = colExists($pdo, 'tb_restaurants', 'deleted_at');
$hasRImg  = colExists($pdo, 'tb_restaurants', 'image_url');
$hasFood  = tableExists($pdo, 'tb_fooditem');

// ---------- FROM / WHERE ----------
$where = [];
$params = [];

if ($useBP) {
  $from = "FROM tb_business_profile bp
           JOIN tb_restaurants r ON r.restaurant_id = bp.restaurant_id";
  $where[] = "bp.user_id = ?";
  $params[] = $uid;
} else {
  $from = "FROM tb_restaurants r";
  if ($hasOwn && $hasUser) {
    $where[] = "(r.owner_user_id = ? OR r.user_id = ?)";
    $params[] = $uid; $params[] = $uid;
  } elseif ($hasOwn) {
    $where[] = "r.owner_user_id = ?";
    $params[] = $uid;
  } elseif ($hasUser) {
    $where[] = "r.user_id = ?";
    $params[] = $uid;
  } else {
    // ไม่มีวิธี map เจ้าของร้าน
    echo json_encode([], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
  }
}
if ($hasDel) { $where[] = "r.deleted_at IS NULL"; }

// ---------- SELECT / JOIN ----------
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

$joinFood = $hasFood ? "
LEFT JOIN tb_fooditem f
  ON f.restaurant_id = r.restaurant_id
 AND f.food_id = (
   SELECT MIN(fi.food_id)
   FROM tb_fooditem fi
   WHERE fi.restaurant_id = r.restaurant_id
 )
" : " ";

$sql = "$select
$from
$joinFood
" . (count($where) ? "WHERE " . implode(" AND ", $where) : "") . "
ORDER BY r.restaurant_id DESC";

// ---------- run ----------
try {
  $st = $pdo->prepare($sql);
  $st->execute($params);
  $rows = $st->fetchAll(PDO::FETCH_ASSOC);

  $out = [];
  foreach ($rows as $row) {
    // type-safe
    $row['restaurant_id'] = (int)$row['restaurant_id'];
    $row['rating']        = isset($row['rating']) ? (float)$row['rating'] : null;
    $row['latitude']      = isset($row['latitude']) ? (float)$row['latitude'] : null;
    $row['longitude']     = isset($row['longitude']) ? (float)$row['longitude'] : null;

    // เลือกรูป cover: เมนูก่อน ถ้าไม่มีใช้รูปร้าน
    $menuUrl = absImage($BASE, $row['food_image_url'] ?? '');
    $shopUrl = absImage($BASE, $row['restaurant_image_url'] ?? '');

    $row['menu_image_url']       = $menuUrl;
    $row['restaurant_image_url'] = $shopUrl;
    $row['cover_image_url']      = ($menuUrl !== '') ? $menuUrl : $shopUrl;

    // เพื่อความเข้ากันได้กับโค้ดเดิม
    $row['food_image_url'] = $row['cover_image_url'];

    $out[] = $row;
  }

  echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (Throwable $e) {
  http_response_code(500);
  echo json_encode(['status'=>'error','message'=>$e->getMessage()], JSON_UNESCAPED_UNICODE);
}
