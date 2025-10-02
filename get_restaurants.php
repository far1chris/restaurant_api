<?php
// get_restaurants.php
if (ob_get_level()) { ob_clean(); }
header('Content-Type: application/json; charset=utf-8');

error_reporting(0);
ini_set('display_errors', '0');
ini_set('html_errors', '0');

$BASE = rtrim('http://10.0.2.2/restaurant_api', '/');

/* ---------- DB ---------- */
$conn = new mysqli('localhost', 'root', '', 'restaurant_db');
if ($conn->connect_error) {
    http_response_code(500);
    echo json_encode(["status"=>"error","message"=>"DB connection failed"], JSON_UNESCAPED_UNICODE);
    exit;
}
$conn->set_charset('utf8mb4');

/* มีคอลัมน์ is_featured ไหม เพื่อใช้เรียงเมนูเด่น */
$hasFeatured = false;
$chk = $conn->query("SHOW COLUMNS FROM tb_fooditem LIKE 'is_featured'");
if ($chk && $chk->num_rows > 0) { $hasFeatured = true; }
if ($chk) { $chk->free(); }

$orderMenu = $hasFeatured
  ? "ORDER BY COALESCE(fi.is_featured,0) DESC, fi.food_id ASC"
  : "ORDER BY fi.food_id ASC";

/* รวบรวมสถิติราคาเมนูต่อร้าน */
$menuStatsSql = "
  SELECT
    restaurant_id,
    MIN(NULLIF(price,0))          AS menu_min_price,
    MAX(NULLIF(price,0))          AS menu_max_price,
    AVG(NULLIF(price,0))          AS menu_avg_price,
    MAX(CASE WHEN COALESCE(is_featured,0)=1 THEN NULLIF(price,0) END) AS featured_price
  FROM tb_fooditem
  GROUP BY restaurant_id
";

/* ดึงร้าน + เมนูเด่น (f) + เมนูที่มีคำอธิบายสักรายการ (fd) */
$sql = "
  SELECT
    r.restaurant_id,
    r.name,
    r.rating,
    COALESCE(r.latitude, coord.lat_any)  AS latitude,
    COALESCE(r.longitude,coord.lng_any)  AS longitude,
    r.address,
    r.opening_hour,
    r.phone,
    r.category_id,
    r.created_at,
    r.image_url AS image_url,

    r.description,                                    -- รายละเอียดร้าน (หลักจาก SQL)

    ms.menu_min_price,
    ms.menu_max_price,
    ms.menu_avg_price,
    COALESCE(ms.featured_price, f.price) AS food_price,

    f.name        AS food_name,
    f.description AS food_description,
    f.image_url   AS food_image_url,

    COALESCE(NULLIF(TRIM(f.description),''), NULLIF(TRIM(fd.description),'')) AS any_food_description
  FROM tb_restaurants r

  LEFT JOIN (
    SELECT name, MAX(latitude) AS lat_any, MAX(longitude) AS lng_any
    FROM tb_restaurants
    WHERE deleted_at IS NULL
    GROUP BY name
  ) coord ON coord.name = r.name

  LEFT JOIN ($menuStatsSql) ms
    ON ms.restaurant_id = r.restaurant_id

  /* เมนูเด่น (เรียงตาม is_featured ถ้ามี) */
  LEFT JOIN tb_fooditem f
    ON f.restaurant_id = r.restaurant_id
   AND f.food_id = (
      SELECT fi.food_id
      FROM tb_fooditem fi
      WHERE fi.restaurant_id = r.restaurant_id
      $orderMenu
      LIMIT 1
   )

  /* เมนูที่มีคำอธิบาย (ใช้เป็น fallback สำรอง แต่อย่าไปทับ description หลัก) */
  LEFT JOIN tb_fooditem fd
    ON fd.restaurant_id = r.restaurant_id
   AND fd.food_id = (
      SELECT fi.food_id
      FROM tb_fooditem fi
      WHERE fi.restaurant_id = r.restaurant_id
        AND NULLIF(TRIM(fi.description),'') IS NOT NULL
      $orderMenu
      LIMIT 1
   )

  WHERE r.deleted_at IS NULL
  ORDER BY (r.latitude IS NULL) ASC,
           (r.longitude IS NULL) ASC,
           r.restaurant_id DESC
";

$res = $conn->query($sql);
if ($res === false) {
    http_response_code(500);
    echo json_encode([
        "status"=>"error",
        "message"=>"SQL failed",
        "error"=>$conn->error
    ], JSON_UNESCAPED_UNICODE);
    $conn->close();
    exit;
}

/* ---------- Build output ---------- */
$out = [];
while ($row = $res->fetch_assoc()) {
    /* รูปเป็น absolute URL และกัน placeholder */
    $shopImg = isset($row['image_url']) ? trim((string)$row['image_url']) : '';
    if ($shopImg === '' || stripos($shopImg,'via.placeholder.com')!==false || stripos($shopImg,'picsum.photos')!==false) {
        $row['image_url'] = '';
    } else {
        $row['image_url'] = preg_match('#^https?://#i', $shopImg) ? $shopImg : ($BASE.'/'.ltrim($shopImg,'/'));
    }

    $foodImg = isset($row['food_image_url']) ? trim((string)$row['food_image_url']) : '';
    if ($foodImg === '' || stripos($foodImg,'via.placeholder.com')!==false || stripos($foodImg,'picsum.photos')!==false) {
        $row['food_image_url'] = '';
    } else {
        $row['food_image_url'] = preg_match('#^https?://#i', $foodImg) ? $foodImg : ($BASE.'/'.ltrim($foodImg,'/'));
    }

    /* normalize types */
    $row['restaurant_id'] = (int)$row['restaurant_id'];
    $row['id']            = (int)$row['restaurant_id']; // alias สำหรับฝั่งแอป
    $row['rating']        = isset($row['rating'])    ? (float)$row['rating']    : null;
    $row['latitude']      = isset($row['latitude'])  ? (float)$row['latitude']  : null;
    $row['longitude']     = isset($row['longitude']) ? (float)$row['longitude'] : null;
    $row['category_id']   = isset($row['category_id']) ? (int)$row['category_id'] : null;

    $row['menu_min_price'] = isset($row['menu_min_price']) ? (float)$row['menu_min_price'] : null;
    $row['menu_max_price'] = isset($row['menu_max_price']) ? (float)$row['menu_max_price'] : null;
    $row['menu_avg_price'] = isset($row['menu_avg_price']) ? (float)$row['menu_avg_price'] : null; // ไม่ใช้แสดง “เฉลี่ย”
    $row['food_price']     = isset($row['food_price'])     ? (float)$row['food_price']     : null;

    // synonyms เผื่อโค้ดเก่ายังอ้าง
    $row['menu_price_min'] = $row['menu_min_price'];
    $row['menu_price_max'] = $row['menu_max_price'];

    /* แปลงราคาเป็นข้อความ */
    $priceText = '';
    if (!empty($row['menu_min_price']) && !empty($row['menu_max_price'])) {
        $min = (int)round($row['menu_min_price']);
        $max = (int)round($row['menu_max_price']);
        $priceText = ($min === $max) ? "฿$min" : "฿$min - ฿$max";
    } elseif (!empty($row['food_price'])) {
        $priceText = '฿'.(int)round($row['food_price']);
    }
    $row['price_text'] = $priceText;

    /* ---------- details ---------- */
    $details = [];

    // ✅ about/description: ใช้ค่า SQL ล้วน ๆ
    $sqlDesc = isset($row['description']) ? trim((string)$row['description']) : '';
    if (strcasecmp($sqlDesc, 'null') === 0) { $sqlDesc = ''; }

    $row['description'] = $sqlDesc;        // top-level = SQL เท่านั้น
    if ($sqlDesc !== '') {
        $details['about'] = $sqlDesc;      // ซ้ำใน details.about เพื่อรองรับโค้ดอ่านแบบใหม่
    }

    // (ตัวเลือก) เก็บ fallback แยกไว้ต่างหาก เผื่ออนาคตอยากใช้
    if ($sqlDesc === '' && !empty($row['any_food_description'])) {
        $fallback = trim((string)$row['any_food_description']);
        if ($fallback !== '' && strcasecmp($fallback,'null') !== 0) {
            $details['about_fallback'] = $fallback; // ❗ ไม่ทับ description/ about
        }
    }

    // เวลาเปิดทำการ
    if (!empty($row['opening_hour'])) {
        $details['openingHours'] = (string)$row['opening_hour'];
    }

    // ช่องทางติดต่อ
    if (!empty($row['phone'])) {
        $details['contact'] = ['phone' => (string)$row['phone']];
    }

    // ช่วงราคา (ตัวเลข + ข้อความ)
    if (!empty($row['menu_min_price']) || !empty($row['menu_max_price'])) {
        $range = [];
        if (!is_null($row['menu_min_price'])) $range['min'] = (float)$row['menu_min_price'];
        if (!is_null($row['menu_max_price'])) $range['max'] = (float)$row['menu_max_price'];
        if ($range)              $details['price_range']      = $range;
        if ($priceText !== '')   $details['price_range_text'] = $priceText;
    } elseif ($priceText !== '') {
        $details['price_range_text'] = $priceText;
    }

    // แนบเมนูเด่น (ถ้ามี)
    if (!empty($row['food_name']) || !empty($row['food_image_url'])) {
        $details['featured_menu'] = [
            'name'        => isset($row['food_name']) ? (string)$row['food_name'] : null,
            'description' => isset($row['food_description']) ? (string)$row['food_description'] : null,
            'image_url'   => $row['food_image_url'],
            'price'       => isset($row['food_price']) ? (float)$row['food_price'] : null,
        ];
    }

    $row['details'] = $details;

    $out[] = $row;
}
$res->free();

echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$conn->close();
