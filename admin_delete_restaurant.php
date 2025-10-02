<?php
// admin_delete_restaurant.php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/admin_guard.php';

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') exit;
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
  http_response_code(405);
  echo json_encode(['success' => false, 'message' => 'Method not allowed']);
  exit;
}

/* ----------------- helpers ----------------- */
function table_exists(PDO $pdo, string $table): bool {
  $stmt = $pdo->prepare('SHOW TABLES LIKE ?');
  $stmt->execute([$table]);
  return (bool)$stmt->fetchColumn();
}
function col_exists(PDO $pdo, string $table, string $col): bool {
  $stmt = $pdo->prepare('SHOW COLUMNS FROM `'.$table.'` LIKE ?');
  $stmt->execute([$col]);
  return (bool)$stmt->fetchColumn();
}
/** ลบแถวใน $table ที่มีคอลัมน์ใด ๆ ใน $cols = $rid (ใช้คอลัมน์แรกที่มีจริง) */
function try_delete_by_restaurant(PDO $pdo, string $table, array $cols, int $rid): void {
  if (!table_exists($pdo, $table)) return;
  foreach ($cols as $c) {
    if (col_exists($pdo, $table, $c)) {
      $sql = "DELETE FROM `{$table}` WHERE `{$c}` = :rid";
      $stmt = $pdo->prepare($sql);
      $stmt->execute([':rid' => $rid]);
      return; // ลบเสร็จ ออกจากฟังก์ชัน (คอลัมน์แรกที่พบพอแล้ว)
    }
  }
}

/* ----------------- read input ----------------- */
$raw = file_get_contents('php://input');
$in  = json_decode($raw, true);
if (!is_array($in)) $in = [];
if (!empty($_POST)) $in = array_merge($in, $_POST);

$admin_user_id = (int)($in['admin_user_id'] ?? 0);
$restaurantId  = (int)($in['restaurant_id'] ?? $in['id'] ?? $in['rest_id'] ?? 0);

if ($admin_user_id <= 0 || $restaurantId <= 0) {
  http_response_code(400);
  echo json_encode(['success' => false, 'message' => 'Missing parameters']);
  exit;
}

try {
  // ตรวจสิทธิ์แอดมิน
  require_admin($pdo, $admin_user_id);

  // หา column id ของตารางร้าน
  $restaurantsTable = 'tb_restaurants';
  $idCol = null;
  foreach (['restaurant_id','id','rest_id'] as $c) {
    if (col_exists($pdo, $restaurantsTable, $c)) { $idCol = $c; break; }
  }
  if ($idCol === null) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Restaurants id column not found']);
    exit;
  }

  $pdo->beginTransaction();

  /** 
   * ลำดับการลบ: ตารางลูกทั้งหมดที่มี FK/อ้างถึง restaurant_id
   * (จัดชุดตาม schema จริงใน DB ของคุณ)
   */
  try_delete_by_restaurant($pdo, 'tb_bookmark',                    ['restaurant_id','rest_id'], $restaurantId);
  try_delete_by_restaurant($pdo, 'tb_business_profile',            ['restaurant_id','rest_id'], $restaurantId);
  try_delete_by_restaurant($pdo, 'tb_fooditem',                    ['restaurant_id','rest_id'], $restaurantId); // ✅ ตัวที่ฟ้อง FK
  try_delete_by_restaurant($pdo, 'tb_group_recommendation_item',   ['restaurant_id','rest_id'], $restaurantId);
  try_delete_by_restaurant($pdo, 'tb_navigation',                  ['restaurant_id','rest_id'], $restaurantId);
  try_delete_by_restaurant($pdo, 'tb_post',                        ['restaurant_id','rest_id'], $restaurantId);
  try_delete_by_restaurant($pdo, 'tb_recommendation',              ['restaurant_id','rest_id'], $restaurantId);
  try_delete_by_restaurant($pdo, 'tb_report',                      ['restaurant_id','rest_id'], $restaurantId);
  try_delete_by_restaurant($pdo, 'tb_review',                      ['restaurant_id','rest_id'], $restaurantId);

  // เผื่อมีชื่อแปลกที่เคยใช้
  try_delete_by_restaurant($pdo, 'tb_bookmarks',                   ['restaurant_id','rest_id'], $restaurantId);
  try_delete_by_restaurant($pdo, 'tb_menus',                       ['restaurant_id','rest_id'], $restaurantId);
  try_delete_by_restaurant($pdo, 'tb_menu',                        ['restaurant_id','rest_id'], $restaurantId);
  try_delete_by_restaurant($pdo, 'tb_posts',                       ['restaurant_id','rest_id'], $restaurantId);
  try_delete_by_restaurant($pdo, 'tb_reviews',                     ['restaurant_id','rest_id'], $restaurantId);
  try_delete_by_restaurant($pdo, 'tb_reports',                     ['restaurant_id','rest_id'], $restaurantId);

  // ลบร้าน
  $stmt = $pdo->prepare("DELETE FROM `{$restaurantsTable}` WHERE `{$idCol}` = :rid LIMIT 1");
  $stmt->execute([':rid' => $restaurantId]);

  $pdo->commit();
  echo json_encode([
    'success' => true,
    'message' => 'Deleted',
    'restaurant_id' => $restaurantId
  ]);
} catch (Throwable $e) {
  if ($pdo->inTransaction()) $pdo->rollBack();
  // คืนเป็น JSON เสมอ
  http_response_code(200);
  echo json_encode([
    'success' => false,
    'message' => 'Delete failed',
    'error'   => $e->getMessage()
  ]);
}
