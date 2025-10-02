<?php
// admin_delete_review.php
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');

require_once __DIR__ . '/config.php'; // ต้องมี $conn = new mysqli(...)

function jerr($msg, $code = 400) {
  http_response_code($code);
  echo json_encode(['status'=>'error','message'=>$msg], JSON_UNESCAPED_UNICODE);
  exit;
}

function jok($arr = []) {
  echo json_encode(array_merge(['status'=>'success','success'=>true], $arr), JSON_UNESCAPED_UNICODE);
  exit;
}

// อ่าน JSON + รองรับ form
$raw = file_get_contents('php://input');
$js  = $raw ? json_decode($raw, true) : null;
$admin_user_id = intval($js['admin_user_id'] ?? $_POST['admin_user_id'] ?? $_GET['admin_user_id'] ?? 0);
$review_id     = intval($js['review_id']     ?? $_POST['review_id']     ?? $_GET['review_id']     ?? 0);

if ($review_id <= 0) jerr('missing review_id');
if ($admin_user_id <= 0) jerr('missing admin_user_id');

// ตรวจ role แอดมิน
$stm = $conn->prepare("SELECT role, status FROM tb_user WHERE user_id = ?");
$stm->bind_param('i', $admin_user_id);
$stm->execute();
$stm->bind_result($role, $ustatus);
if (!$stm->fetch()) jerr('admin user not found', 403);
$stm->close();
if (strtolower($role) !== 'admin' || strtolower($ustatus) !== 'active') jerr('forbidden', 403);

$conn->begin_transaction();
try {
  // ล้างความสัมพันธ์ที่ชี้มาหารีวิวนี้ก่อน (กัน FK error)
  // - tb_report.review_id เป็น FK → set NULL
  $stm = $conn->prepare("UPDATE tb_report SET review_id = NULL WHERE review_id = ?");
  $stm->bind_param('i', $review_id);
  $stm->execute();
  $stm->close();

  // - tb_fake_review.review_id เป็น FK → ลบแถวที่อ้างอิง
  $stm = $conn->prepare("DELETE FROM tb_fake_review WHERE review_id = ?");
  $stm->bind_param('i', $review_id);
  $stm->execute();
  $stm->close();

  // ลบรีวิว
  $stm = $conn->prepare("DELETE FROM tb_review WHERE review_id = ?");
  $stm->bind_param('i', $review_id);
  $stm->execute();
  $affected = $stm->affected_rows;
  $stm->close();

  if ($affected <= 0) {
    $conn->rollback();
    jerr('review not found', 404);
  }

  $conn->commit();
  jok(['deleted'=>true,'affected_rows'=>$affected]);

} catch (Throwable $e) {
  $conn->rollback();
  jerr('delete failed: '.$e->getMessage(), 500);
}
