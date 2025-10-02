<?php
// get_nearby_restaurants.php — JSON only (UTF-8 w/o BOM)
declare(strict_types=1);

// เคลียร์ output buffer กันเศษตัวอักษรที่ทำให้ JSON พัง
while (ob_get_level() > 0) { ob_end_clean(); }

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
ini_set('display_errors', '0');
ini_set('html_errors', '0');

$BASE = rtrim('http://10.0.2.2/restaurant_api','/');

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

try {
  $conn = new mysqli('localhost','root','','restaurant_db');
  $conn->set_charset('utf8mb4');

  // ---- inputs ----
  $lat    = isset($_GET['lat'])        ? (float)$_GET['lat']        : (isset($_GET['latitude'])  ? (float)$_GET['latitude']  : null);
  $lng    = isset($_GET['lng'])        ? (float)$_GET['lng']        : (isset($_GET['longitude']) ? (float)$_GET['longitude'] : null);
  $radius = isset($_GET['radius_km'])  ? (float)$_GET['radius_km']  : (isset($_GET['radiusKm'])  ? (float)$_GET['radiusKm']  : 3.0);
  $limit  = isset($_GET['limit'])      ? max(1,(int)$_GET['limit']) : 100;

  if ($lat === null || $lng === null) {
    http_response_code(400);
    echo json_encode(['status'=>'error','message'=>'lat/lng required'], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    exit;
  }

  // ---- query (Haversine) ----
  $sql = "
    SELECT
      r.restaurant_id,
      r.name,
      r.rating,
      r.latitude, r.longitude,
      r.address, r.opening_hour, r.phone,
      r.image_url,
      COALESCE(f.name, r.name) AS display_name,
      f.name        AS food_name,
      f.description AS food_description,
      f.image_url   AS food_image_url,
      2*6371*ASIN(
        SQRT(
          POWER(SIN(RADIANS(r.latitude - ?)/2),2) +
          COS(RADIANS(?)) * COS(RADIANS(r.latitude)) *
          POWER(SIN(RADIANS(r.longitude - ?)/2),2)
        )
      ) AS distance_km
    FROM tb_restaurants r
    LEFT JOIN tb_fooditem f
      ON f.restaurant_id = r.restaurant_id
     AND f.food_id = (
        SELECT MIN(fi.food_id) FROM tb_fooditem fi
        WHERE fi.restaurant_id = r.restaurant_id
     )
    WHERE r.deleted_at IS NULL
      AND r.latitude  IS NOT NULL
      AND r.longitude IS NOT NULL
    HAVING distance_km <= ?
    ORDER BY distance_km ASC, r.rating DESC
    LIMIT ?
  ";

  $stmt = $conn->prepare($sql);
  // ❗ต้องเขียน type string ติดกัน ไม่มีช่องว่าง
  $stmt->bind_param('ddddi', $lat, $lat, $lng, $radius, $limit);
  $stmt->execute();
  $res = $stmt->get_result();

  // ---- helpers ----
  $isPlaceholder = static function (?string $u): bool {
    if (!$u) return true;
    $s = strtolower(trim($u));
    if ($s === '') return true;
    foreach (['via.placeholder.com','picsum.photos','placeholder.com','/noimage','example.com/placeholder'] as $p) {
      if (strpos($s,$p)!==false) return true;
    }
    return false;
  };
  $absUrl = static function (?string $u) use ($BASE, $isPlaceholder): string {
    $u = trim((string)$u);
    if ($u === '' || $isPlaceholder($u)) return '';
    if (preg_match('#^https?://#i', $u)) return $u;
    return $BASE.'/'.ltrim($u,'/');
  };

  // ---- build output ----
  $out = [];
  while ($row = $res->fetch_assoc()) {
    $row['restaurant_id'] = (int)$row['restaurant_id'];
    $row['id']            = $row['restaurant_id'];
    $row['rating']        = isset($row['rating'])      ? (float)$row['rating']      : null;
    $row['latitude']      = isset($row['latitude'])    ? (float)$row['latitude']    : null;
    $row['longitude']     = isset($row['longitude'])   ? (float)$row['longitude']   : null;
    $row['distance_km']   = isset($row['distance_km']) ? (float)$row['distance_km'] : null;

    $row['image_url']      = $absUrl($row['image_url']      ?? '');
    $row['food_image_url'] = $absUrl($row['food_image_url'] ?? '');

    $out[] = $row;
  }
  $res->free();
  $stmt->close();
  $conn->close();

  echo json_encode($out, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
  exit;

} catch (Throwable $e) {
  http_response_code(500);
  echo json_encode(['status'=>'error','message'=>'Server error','error'=>$e->getMessage()], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
  exit;
}
