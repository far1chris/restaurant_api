<?php
// add_owned_restaurant.php (PDO)
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

require_once __DIR__ . '/config.php';

function done($ok, $extra = []) {
  echo json_encode(array_merge(['status'=>$ok?'success':'error'],$extra),
                   JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  exit;
}

// --- รับจาก form หรือ JSON ---
$raw = $_POST;
if (!$raw || empty($raw)) {
  $j = json_decode(file_get_contents('php://input'), true);
  if (is_array($j)) $raw = $j;
}

// ฟิลด์หลัก
$owner_id    = isset($raw['user_id']) ? (int)$raw['user_id'] : 0;
$name        = trim($raw['name'] ?? '');
$category_id = (int)($raw['category_id'] ?? 0);
$address     = trim($raw['address'] ?? '');
$opening     = trim($raw['opening_hour'] ?? '');
$phone       = trim($raw['phone'] ?? '');
$latitude    = isset($raw['latitude'])  ? (float)$raw['latitude']  : null;
$longitude   = isset($raw['longitude']) ? (float)$raw['longitude'] : null;
$image_url   = trim($raw['image_url'] ?? '');

// บางสคีมากำหนด avg_price/rating NOT NULL → ใส่ค่าเริ่มต้น 0 ถ้าไม่ได้ส่งมา
$avg_price   = (isset($raw['avg_price']) && is_numeric($raw['avg_price'])) ? (float)$raw['avg_price'] : 0;
$rating      = (isset($raw['rating'])    && is_numeric($raw['rating']))    ? (float)$raw['rating']    : 0;

// details (ยืดหยุ่น)
$details = $raw['details'] ?? ($raw['details_json'] ?? null);
if (is_string($details) && $details !== '') {
  $tmp = json_decode($details, true);
  if (json_last_error() === JSON_ERROR_NONE) $details = $tmp;
}
if (!is_array($details)) $details = [];

$desc      = trim($details['about'] ?? ($raw['description'] ?? ''));
$links     = is_array($details['links'] ?? null)   ? $details['links']   : [];
$contact   = is_array($details['contact'] ?? null) ? $details['contact'] : [];
$amenities = is_array($details['amenities'] ?? null) ? $details['amenities'] : [];

$facebook  = trim($links['facebook']  ?? '');
$website   = trim($links['website']   ?? '');
$instagram = trim($links['instagram'] ?? '');
$line_id   = trim($contact['line']    ?? ($raw['line_id'] ?? ''));

// ธงจาก amenities
$has_wifi = $has_parking = $vegan_friendly = $halal = 0;
foreach ($amenities as $a) {
  $a = mb_strtolower(trim((string)$a), 'UTF-8');
  if ($a === '') continue;
  if (preg_match('/wifi|wi[-\s_]?fi|ไว-?ไฟ|ไวไฟ/u', $a)) $has_wifi = 1;
  if (preg_match('/parking|ที่จอด|รถ/u', $a))            $has_parking = 1;
  if (preg_match('/vegan|มังสวิรัติ|วีแกน/u', $a))       $vegan_friendly = 1;
  if (preg_match('/halal|ฮาลาล/u', $a))                  $halal = 1;
}

// ตรวจฟิลด์จำเป็น
if ($owner_id<=0 || $name==='' || $category_id<=0 || $latitude===null || $longitude===null) {
  done(false, ['message'=>'ข้อมูลไม่ครบ (user_id, name, category_id, latitude, longitude)']);
}

// ตรวจสิทธิ์ (ถ้ามีคอลัมน์ใน tb_user)
$okBiz = true;
try {
  $c1 = $pdo->query("SHOW COLUMNS FROM tb_user LIKE 'business_status'")->rowCount();
  $c2 = $pdo->query("SHOW COLUMNS FROM tb_user LIKE 'is_business'")->rowCount();
  if ($c1 || $c2) {
    $st = $pdo->prepare("SELECT LOWER(COALESCE(business_status,'none')) bs, COALESCE(is_business,0) ib FROM tb_user WHERE user_id=?");
    $st->execute([$owner_id]);
    $u = $st->fetch();
    $okBiz = $u && ($u['bs']==='approved' || (int)$u['ib']===1);
  }
} catch (Throwable $e) { /* ignore */ }

if (!$okBiz) done(false, ['message'=>'สิทธิ์ไม่เพียงพอ: ต้องเป็นผู้ประกอบการที่ได้รับอนุมัติ']);

// INSERT ให้ตรง schema (คอลัมน์ตามภาพสคีมาของคุณ)
$sql = "
INSERT INTO tb_restaurants
  (name, category_id, address, opening_hour, phone, latitude, longitude,
   image_url, owner_user_id,
   description, facebook, website, instagram, line_id,
   has_wifi, has_parking, vegan_friendly, halal,
   avg_price, rating, created_at)
VALUES
  (:name, :category_id, :address, :opening_hour, :phone, :latitude, :longitude,
   NULLIF(:image_url,''), :owner_user_id,
   NULLIF(:description,''), NULLIF(:facebook,''), NULLIF(:website,''), NULLIF(:instagram,''), NULLIF(:line_id,'' ),
   :has_wifi, :has_parking, :vegan_friendly, :halal,
   :avg_price, :rating, NOW())
";

try {
  $stmt = $pdo->prepare($sql);
  $stmt->execute([
    ':name'           => $name,
    ':category_id'    => $category_id,
    ':address'        => $address,
    ':opening_hour'   => $opening,
    ':phone'          => $phone,
    ':latitude'       => $latitude,
    ':longitude'      => $longitude,
    ':image_url'      => $image_url,
    ':owner_user_id'  => $owner_id,
    ':description'    => $desc,
    ':facebook'       => $facebook,
    ':website'        => $website,
    ':instagram'      => $instagram,
    ':line_id'        => $line_id,
    ':has_wifi'       => $has_wifi,
    ':has_parking'    => $has_parking,
    ':vegan_friendly' => $vegan_friendly,
    ':halal'          => $halal,
    ':avg_price'      => (string)$avg_price,  // บังคับส่งค่า (0 ถ้าไม่ระบุ)
    ':rating'         => (string)$rating
  ]);

  done(true, ['restaurant_id' => (int)$pdo->lastInsertId()]);
} catch (Throwable $e) {
  done(false, ['message' => $e->getMessage()]);
}
