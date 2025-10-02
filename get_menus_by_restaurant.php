<?php
// get_menus_by_restaurant.php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

/* ---------- DB connect (auto-discover) ---------- */
$cfgCandidates = [
  __DIR__ . '/config.php',
  __DIR__ . '/config/config.php',
  __DIR__ . '/vendor/config.php',
];
$pdo = null;
foreach ($cfgCandidates as $cfg) {
  if (file_exists($cfg)) { require_once $cfg; }
  if (isset($pdo) && $pdo instanceof PDO) break;
}
if (!isset($pdo) || !($pdo instanceof PDO)) {
  http_response_code(500);
  echo json_encode(['status' => 'error', 'message' => 'DB not initialized']);
  exit;
}

/* ---------- read restaurant_id (GET/POST/JSON) ---------- */
$rid = 0;
if (isset($_GET['restaurant_id'])) {
  $rid = (int)$_GET['restaurant_id'];
} elseif (isset($_POST['restaurant_id'])) {
  $rid = (int)$_POST['restaurant_id'];
} else {
  $raw = file_get_contents('php://input');
  if ($raw) {
    $j = json_decode($raw, true);
    if (is_array($j) && isset($j['restaurant_id'])) {
      $rid = (int)$j['restaurant_id'];
    }
  }
}
if ($rid <= 0) {
  http_response_code(400);
  echo json_encode(['status' => 'error', 'message' => 'restaurant_id is required']);
  exit;
}

/* ---------- SQLs (main + fallbacks) ---------- */
$sqlMainWithTypes = "
  SELECT
    food_id         AS menu_id,
    restaurant_id,
    name            AS name,
    description     AS description,
    price           AS price,
    image_url       AS image_url,
    types_json      AS types_json
  FROM tb_fooditem
  WHERE restaurant_id = :rid
  ORDER BY food_id ASC
";
$sqlMainNoTypes = "
  SELECT
    food_id         AS menu_id,
    restaurant_id,
    name            AS name,
    description     AS description,
    price           AS price,
    image_url       AS image_url
  FROM tb_fooditem
  WHERE restaurant_id = :rid
  ORDER BY food_id ASC
";
$sqlLegacyWithTypes = "
  SELECT
    food_id             AS menu_id,
    restaurant_id,
    food_name           AS name,
    food_description    AS description,
    price               AS price,
    image_url           AS image_url,
    types_json          AS types_json
  FROM tb_fooditem
  WHERE restaurant_id = :rid
  ORDER BY food_id ASC
";
$sqlLegacyNoTypes = "
  SELECT
    food_id             AS menu_id,
    restaurant_id,
    food_name           AS name,
    food_description    AS description,
    price               AS price,
    image_url           AS image_url
  FROM tb_fooditem
  WHERE restaurant_id = :rid
  ORDER BY food_id ASC
";

function runQuery(PDO $pdo, string $sql, int $rid): array {
  $st = $pdo->prepare($sql);
  $st->bindValue(':rid', $rid, PDO::PARAM_INT);
  $st->execute();
  return $st->fetchAll(PDO::FETCH_ASSOC);
}

try {
  $rows = [];
  $hasTypes = true;

  // ลองแบบมี types_json ก่อน → ถ้า error ค่อยถอย
  try {
    $rows = runQuery($pdo, $sqlMainWithTypes, $rid);
  } catch (Throwable $e1) {
    try {
      $rows = runQuery($pdo, $sqlLegacyWithTypes, $rid);
    } catch (Throwable $e2) {
      // ไม่มีคอลัมน์ types_json → ถอยไปแบบ no types
      $hasTypes = false;
      try {
        $rows = runQuery($pdo, $sqlMainNoTypes, $rid);
      } catch (Throwable $e3) {
        $rows = runQuery($pdo, $sqlLegacyNoTypes, $rid);
      }
    }
  }

  /* ---------- normalize ---------- */
  $out = [];
  foreach ($rows as $r) {
    $menuId = isset($r['menu_id']) ? (int)$r['menu_id'] : (int)($r['food_id'] ?? 0);
    $restId = isset($r['restaurant_id']) ? (int)$r['restaurant_id'] : (int)($r['rid'] ?? 0);
    $name   = (string)($r['name'] ?? '');
    $desc   = (string)($r['description'] ?? $r['food_description'] ?? '');

    // price as float
    $priceRaw = $r['price'] ?? 0;
    if (is_string($priceRaw)) { $priceRaw = preg_replace('/[^\d\.]/', '', $priceRaw); }
    $price = (float)$priceRaw;

    $image = (string)($r['image_url'] ?? $r['image'] ?? $r['img'] ?? $r['photo'] ?? '');

    // ✅ decode multiple types (if present)
    $types = [];
    if ($hasTypes) {
      $tj = $r['types_json'] ?? null;
      if (is_string($tj) && $tj !== '') {
        $arr = json_decode($tj, true);
        if (is_array($arr)) {
          foreach ($arr as $t) {
            $t = trim((string)$t);
            if ($t !== '') $types[] = $t;
          }
          $types = array_values(array_unique($types));
        }
      }
    }

    $out[] = [
      'menu_id'       => $menuId,
      'restaurant_id' => $restId,
      'name'          => $name,
      'description'   => $desc,
      'price'         => $price,
      'image_url'     => $image,  // ฝั่งแอปจะทำ absolute/กัน placeholder เอง
      'types'         => $types,  // ← ใหม่: รายการประเภทเมนู (array)
    ];
  }

  echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (Throwable $e) {
  http_response_code(500);
  echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
}
