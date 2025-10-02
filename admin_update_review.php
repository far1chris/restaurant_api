<?php
// admin_update_review.php
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');

require_once __DIR__ . '/config.php';

function jerr($msg, $code = 400) {
  http_response_code($code);
  echo json_encode(['status'=>'error','message'=>$msg], JSON_UNESCAPED_UNICODE);
  exit;
}
function jok($arr = []) {
  echo json_encode(array_merge(['status'=>'success','success'=>true], $arr), JSON_UNESCAPED_UNICODE);
  exit;
}

// อ่าน JSON + รองรับ form/synonym
$raw = file_get_contents('php://input');
$js  = $raw ? json_decode($raw, true) : null;
$admin_user_id = intval($js['admin_user_id'] ?? $_POST['admin_user_id'] ?? $_GET['admin_user_id'] ?? 0);
$review_id     = intval($js['review_id']     ?? $_POST['review_id']     ?? $_GET['review_id']     ?? 0);

$rating  = $js['rating']  ?? $_POST['rating']  ?? null;
$comment = $js['comment'] ?? $_POST['comment'] ?? ($js['text'] ?? $_POST['text'] ?? ($js['review'] ?? $_POST['review'] ?? null));
$status  = $js['status']  ?? $_POST['status']  ?? null;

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

// เตรียมฟิลด์ที่จะอัปเดต
$sets = [];
$params = [];
$types = '';

if ($rating !== null && $rating !== '') {
  $r = intval($rating);
  if ($r < 1) $r = 1;
  if ($r > 5) $r = 5;
  $sets[] = "rating = ?";
  $types .= 'i';
  $params[] = $r;
}
if ($comment !== null) {
  $c = trim((string)$comment);
  $sets[] = "comment = ?";
  $types .= 's';
  $params[] = $c;
}

$conn->begin_transaction();
try {
  $affected = 0;

  if (!empty($sets)) {
    $sql = "UPDATE tb_review SET ".implode(', ', $sets)." WHERE review_id = ?";
    $types2 = $types . 'i';
    $stm = $conn->prepare($sql);
    $params2 = $params;
    $params2[] = $review_id;

    $stm->bind_param($types2, ...$params2);
    $stm->execute();
    $affected += $stm->affected_rows;
    $stm->close();
  }

  // ตัวเลือกเสริม: จัดการสถานะด้วย tb_fake_review
  // - ถ้า status เป็น 'hidden'/'fake' → ใส่ flag
  // - ถ้า 'visible'/'ok' → เอา flag ออก
  $note = null;
  if ($status !== null && $status !== '') {
    $s = strtolower(trim((string)$status));
    // เคลียร์ flag เดิม
    $stm = $conn->prepare("DELETE FROM tb_fake_review WHERE review_id = ?");
    $stm->bind_param('i', $review_id);
    $stm->execute();
    $stm->close();

    if (in_array($s, ['hidden','fake','blocked','removed'], true)) {
      $stm = $conn->prepare("INSERT INTO tb_fake_review (review_id, is_fake) VALUES (?, 1)");
      $stm->bind_param('i', $review_id);
      $stm->execute();
      $stm->close();
      $note = 'marked_as_fake';
    } elseif (in_array($s, ['visible','ok','approved','show'], true)) {
      $note = 'unmarked_fake';
    } else {
      $note = 'status_ignored';
    }
  }

  $conn->commit();
  jok([
    'updated' => ($affected > 0),
    'affected_rows' => $affected,
    'note' => $note
  ]);

} catch (Throwable $e) {
  $conn->rollback();
  jerr('update failed: '.$e->getMessage(), 500);
}
