<?php
// add_menu_items.php
require __DIR__ . '/config.php';

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

try {
  // ให้ error เป็น exception และใช้ native prepares
  $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
  $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
  if (defined('PDO::ATTR_EMULATE_PREPARES')) {
    $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
  }

  // ---------- รับอินพุต ----------
  $input = json_decode(file_get_contents('php://input'), true);
  if (!is_array($input) || empty($input['restaurant_id']) || !isset($input['menus']) || !is_array($input['menus'])) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => 'รูปแบบข้อมูลไม่ถูกต้อง'], JSON_UNESCAPED_UNICODE);
    exit;
  }

  $restaurantId = (int)$input['restaurant_id'];
  $menus        = $input['menus'];

  // ---------- ตรวจว่าร้านมีอยู่จริง ----------
  $chk = $pdo->prepare('SELECT 1 FROM tb_restaurants WHERE restaurant_id = ?');
  $chk->execute([$restaurantId]);
  if (!$chk->fetchColumn()) {
    http_response_code(404);
    echo json_encode(['status' => 'error', 'message' => 'ไม่พบร้านค้า'], JSON_UNESCAPED_UNICODE);
    exit;
  }

  // ---------- ตรวจคอลัมน์แบบยืดหยุ่น ----------
  $hasTypesJson  = false;
  $hasIsFeatured = false;
  try { $pdo->query('SELECT `types_json` FROM `tb_fooditem` LIMIT 0');  $hasTypesJson  = true; } catch (Throwable $e) {}
  try { $pdo->query('SELECT `is_featured` FROM `tb_fooditem` LIMIT 0'); $hasIsFeatured = true; } catch (Throwable $e) {}

  // ---------- เตรียม SQL ตามสคีมา ----------
  if ($hasTypesJson && $hasIsFeatured) {
    $sql = 'INSERT INTO tb_fooditem (restaurant_id, name, price, description, image_url, types_json, is_featured)
            VALUES (:restaurant_id, :name, :price, :description, :image_url, :types_json, :is_featured)';
  } elseif ($hasTypesJson) {
    $sql = 'INSERT INTO tb_fooditem (restaurant_id, name, price, description, image_url, types_json)
            VALUES (:restaurant_id, :name, :price, :description, :image_url, :types_json)';
  } elseif ($hasIsFeatured) {
    $sql = 'INSERT INTO tb_fooditem (restaurant_id, name, price, description, image_url, is_featured)
            VALUES (:restaurant_id, :name, :price, :description, :image_url, :is_featured)';
  } else {
    $sql = 'INSERT INTO tb_fooditem (restaurant_id, name, price, description, image_url)
            VALUES (:restaurant_id, :name, :price, :description, :image_url)';
  }
  $stmt = $pdo->prepare($sql);

  // ---------- บันทึกเป็นทรานแซกชัน ----------
  $pdo->beginTransaction();

  $inserted = 0;
  $skipped  = []; // สำหรับดีบัก (จะลบออกก็ได้)

  foreach ($menus as $m) {
    // --- ชื่อเมนู ---
    $name = trim((string)($m['name'] ?? ''));
    if ($name === '') { $skipped[] = ['reason'=>'empty name','item'=>$m]; continue; }

    // --- ราคา (รองรับ string/number) ---
    $priceRaw = $m['price'] ?? null;
    if (is_string($priceRaw)) $priceRaw = trim($priceRaw);
    if (!is_numeric($priceRaw)) { $skipped[] = ['reason'=>'bad price','item'=>$m]; continue; }
    $price = (float)$priceRaw;
    if ($price < 0) { $skipped[] = ['reason'=>'negative price','item'=>$m]; continue; }

    // --- คำอธิบาย/รูป ---
    $desc = trim((string)($m['description'] ?? ''));
    $img  = trim((string)($m['image_url']   ?? ''));

    // --- is_featured (ถ้ามีคอลัมน์) — แก้การพาร์สให้ถูกต้อง ---
    $isFeatured = 0;
    if ($hasIsFeatured) {
      $raw  = $m['is_featured'] ?? 0;
      $bool = filter_var($raw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
      if ($bool === null) {
        $isFeatured = (is_numeric($raw) && (int)$raw === 1) ? 1 : 0;
      } else {
        $isFeatured = $bool ? 1 : 0;
      }
    }

    // --- แปลงชนิดเมนูเป็น JSON (ถ้ามีคอลัมน์) ---
    $typesJson = null;
    if ($hasTypesJson) {
      $types = $m['types'] ?? $m['menu_types'] ?? null;
      $norm  = [];

      if (is_array($types)) {
        foreach ($types as $t) {
          $t = trim((string)$t);
          if ($t !== '') $norm[] = $t;
        }
      } elseif (is_string($types)) {
        $ts = trim($types);
        if ($ts !== '') {
          if (isset($ts[0]) && $ts[0] === '[') {
            $arr = json_decode($ts, true);
            if (is_array($arr)) {
              foreach ($arr as $t) { $t = trim((string)$t); if ($t !== '') $norm[] = $t; }
            } else {
              foreach (preg_split('/[,\|\n]+/u', $ts, -1, PREG_SPLIT_NO_EMPTY) as $t) {
                $t = trim($t); if ($t !== '') $norm[] = $t;
              }
            }
          } else {
            foreach (preg_split('/[,\|\n]+/u', $ts, -1, PREG_SPLIT_NO_EMPTY) as $t) {
              $t = trim($t); if ($t !== '') $norm[] = $t;
            }
          }
        }
      }

      if ($norm) {
        // จำกัดความยาว/จำนวนเล็กน้อยเพื่อความปลอดภัย
        $norm = array_values(array_unique(array_map(function($s){
          return mb_substr($s, 0, 40, 'UTF-8');
        }, $norm)));
        if (count($norm) > 12) $norm = array_slice($norm, 0, 12);
        $typesJson = json_encode($norm, JSON_UNESCAPED_UNICODE);
      }
    }

    // --- bind & execute ---
    $params = [
      ':restaurant_id' => $restaurantId,
      ':name'          => $name,
      // ส่งเป็นสตริง กัน locale/DECIMAL
      ':price'         => (string)$price,
      ':description'   => ($desc === '' ? null : $desc),
      ':image_url'     => ($img  === '' ? null : $img),
    ];
    if ($hasTypesJson)  { $params[':types_json']  = $typesJson; }
    if ($hasIsFeatured) { $params[':is_featured'] = $isFeatured; }

    $stmt->execute($params);
    $inserted++;
  }

  if ($inserted === 0) {
    $pdo->rollBack();
    echo json_encode(['status'=>'error','message'=>'ไม่มีเมนูที่ถูกต้องสำหรับบันทึก','skipped'=>$skipped], JSON_UNESCAPED_UNICODE);
    exit;
  }

  $pdo->commit();

  echo json_encode([
    'status'   => 'success',
    'message'  => 'เพิ่มเมนูสำเร็จ',
    'inserted' => $inserted,
    'skipped'  => $skipped, // เอาออกได้ถ้าไม่ต้องการข้อมูลดีบัก
  ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

} catch (Throwable $e) {
  if ($pdo->inTransaction()) $pdo->rollBack();
  http_response_code(500);
  echo json_encode(['status'=>'error','message'=>$e->getMessage()], JSON_UNESCAPED_UNICODE);
}
