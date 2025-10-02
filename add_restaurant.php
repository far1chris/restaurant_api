<?php
require 'config.php';
header('Content-Type: application/json; charset=utf-8');

function toFloatOrNull($v) {
  if ($v === null) return null;
  if (is_numeric($v)) return (float)$v;
  if (is_string($v)) {
    $s = trim($v);
    if ($s === '') return null;
    $s = preg_replace('/[^\d\.\-]/', '', str_replace(',', '', $s));
    if ($s === '' || !is_numeric($s)) return null;
    return (float)$s;
  }
  return null;
}

$raw = file_get_contents('php://input');
$input = json_decode($raw, true);
if (!is_array($input)) {
  http_response_code(400);
  echo json_encode(['status'=>'error','message'=>'Invalid JSON body'], JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE);
  exit;
}

/* image_url แบบยืดหยุ่น */
$imageUrl = $input['image_url'] ?? $input['imageUrl'] ?? null;
$imageUrl = is_string($imageUrl) ? trim($imageUrl) : null;
if ($imageUrl === '') $imageUrl = null;

/* ฟิลด์บังคับ */
$required = ['name','category_id','address','opening_hour','phone','latitude','longitude'];
foreach ($required as $k) {
  if (!isset($input[$k]) || trim((string)$input[$k]) === '') {
    http_response_code(400);
    echo json_encode(['status'=>'error','message'=>"Missing $k"], JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
  }
}

/* แปลงชนิด */
$name        = trim((string)$input['name']);
$categoryId  = (int)$input['category_id'];
$address     = trim((string)$input['address']);
$openingHour = trim((string)$input['opening_hour']);
$phone       = trim((string)$input['phone']);

$lat = filter_var($input['latitude'],  FILTER_VALIDATE_FLOAT);
$lng = filter_var($input['longitude'], FILTER_VALIDATE_FLOAT);
if ($lat === false || $lng === false) {
  http_response_code(400);
  echo json_encode(['status'=>'error','message'=>'Invalid latitude/longitude'], JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE);
  exit;
}

/* ตรวจว่ามีคอลัมน์ details_json ไหม */
$hasDetails = false;
try { $pdo->query("SELECT details_json FROM tb_restaurants LIMIT 0"); $hasDetails = true; } catch (Throwable $e) {}

/* เตรียม details_json: เก็บ about/amenities/links/contact แต่ “ไม่เก็บ/ไม่คำนวณ avg_price” */
$detailsJson = null;
$normalizedDetails = null;
if ($hasDetails && array_key_exists('details', $input)) {
  $details = $input['details'];
  if (is_array($details)) {
    $normalizedDetails = $details;
  } elseif (is_string($details) && trim($details) !== '') {
    $maybe = json_decode($details, true);
    $normalizedDetails = is_array($maybe) ? $maybe : ['about' => trim($details)];
  }

  if (is_array($normalizedDetails)) {
    // ไม่เก็บพวกช่วงราคา/avg ใน details ที่ backend ควรคำนวณเอง
    unset(
      $normalizedDetails['avg_price'],
      $normalizedDetails['avgPrice'],
      $normalizedDetails['price_range'],
      $normalizedDetails['priceRange']
    );

    if (isset($normalizedDetails['amenities']) && is_array($normalizedDetails['amenities'])) {
      $normalizedDetails['amenities'] = array_values(array_unique(
        array_filter(array_map(fn($x)=>trim((string)$x), $normalizedDetails['amenities']))
      ));
    }
    $detailsJson = json_encode($normalizedDetails, JSON_UNESCAPED_UNICODE);
  }
}

/* rating (optional) */
$rating = null;
if (isset($input['rating'])) {
  $r = toFloatOrNull($input['rating']);
  if ($r !== null && $r >= 0 && $r <= 5) $rating = $r;
}

/* หมายเหตุ: avg_price — ไม่ใช้แล้ว → ใส่ NULL เสมอ */
try {
  if ($hasDetails) {
    $sql = "INSERT INTO tb_restaurants
              (name, category_id, address, avg_price, rating, opening_hour, phone, latitude, longitude, image_url, details_json)
            VALUES
              (:name, :category_id, :address, NULL, :rating, :opening_hour, :phone, :latitude, :longitude, :image_url, :details_json)";
  } else {
    $sql = "INSERT INTO tb_restaurants
              (name, category_id, address, avg_price, rating, opening_hour, phone, latitude, longitude, image_url)
            VALUES
              (:name, :category_id, :address, NULL, :rating, :opening_hour, :phone, :latitude, :longitude, :image_url)";
  }

  $stmt = $pdo->prepare($sql);
  $stmt->bindValue(':name',        $name,       PDO::PARAM_STR);
  $stmt->bindValue(':category_id', $categoryId, PDO::PARAM_INT);
  $stmt->bindValue(':address',     $address,    PDO::PARAM_STR);
  if ($rating === null) $stmt->bindValue(':rating', null, PDO::PARAM_NULL);
  else                  $stmt->bindValue(':rating', (float)$rating);
  $stmt->bindValue(':opening_hour', $openingHour, PDO::PARAM_STR);
  $stmt->bindValue(':phone',        $phone,       PDO::PARAM_STR);
  $stmt->bindValue(':latitude',     (float)$lat);
  $stmt->bindValue(':longitude',    (float)$lng);
  if ($imageUrl === null) $stmt->bindValue(':image_url', null, PDO::PARAM_NULL);
  else                    $stmt->bindValue(':image_url', $imageUrl, PDO::PARAM_STR);
  if ($hasDetails) {
    if ($detailsJson === null) $stmt->bindValue(':details_json', null, PDO::PARAM_NULL);
    else                       $stmt->bindValue(':details_json', $detailsJson, PDO::PARAM_STR);
  }

  $stmt->execute();
  $id = (int)$pdo->lastInsertId();

  echo json_encode([
    'status'        => 'success',
    'message'       => 'สร้างร้านสำเร็จ',
    'restaurant_id' => $id,
    'restaurant'    => [
      'id'           => $id,
      'name'         => $name,
      'category_id'  => $categoryId,
      'address'      => $address,
      'opening_hour' => $openingHour,
      'phone'        => $phone,
      'latitude'     => (float)$lat,
      'longitude'    => (float)$lng,
      'image_url'    => $imageUrl,
      'rating'       => $rating,
      'avg_price'    => null,   // ระบุชัดว่าไม่ใช้แล้ว
      'details'      => ($detailsJson ? json_decode($detailsJson, true) : null),
    ],
  ], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE);

} catch (Exception $e) {
  http_response_code(500);
  echo json_encode(['status'=>'error','message'=>$e->getMessage()], JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE);
}
