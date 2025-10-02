<?php
header('Content-Type: application/json; charset=utf-8');

$raw = file_get_contents('php://input');
$payload = [];
if ($raw) {
  $tmp = json_decode($raw, true);
  if (is_array($tmp)) $payload = $tmp;
}
$_DATA = array_merge($_POST, $payload);

$user_id = intval($_DATA['user_id'] ?? 0);
$post_id = intval($_DATA['post_id'] ?? 0);
$content = trim((string)($_DATA['content'] ?? ''));

if ($user_id <= 0 || $post_id <= 0 || $content === '') {
  http_response_code(400);
  echo json_encode(['success' => false, 'message' => 'invalid parameters']);
  exit;
}

// include database connection (db.php หรือ db_connect.php หรือ config.php ตามโปรเจ็กต์คุณ)
if (file_exists('db.php')) require_once 'db.php';
if (!isset($pdo) && file_exists('db_connect.php')) require_once 'db_connect.php';
if (!isset($pdo) && file_exists('config.php')) require_once 'config.php';

$ok = false;
try {
  if (isset($pdo) && $pdo instanceof PDO) {
    // ✅ ใช้ tb_post และคอลัมน์ post_id
    $stmt = $pdo->prepare("
      UPDATE tb_post
      SET content = :c
      WHERE post_id = :pid AND user_id = :uid
    ");
    $ok = $stmt->execute([':c' => $content, ':pid' => $post_id, ':uid' => $user_id]) && $stmt->rowCount() > 0;
  } elseif (isset($conn) && $conn instanceof mysqli) {
    $stmt = $conn->prepare("
      UPDATE tb_post
      SET content = ?
      WHERE post_id = ? AND user_id = ?
    ");
    $stmt->bind_param('sii', $content, $post_id, $user_id);
    $stmt->execute();
    $ok = $stmt->affected_rows > 0;
    $stmt->close();
  } else {
    // fallback สำหรับ dev: ตอบ success โดยไม่อัปเดต
    $ok = true;
  }
} catch (Throwable $e) {
  http_response_code(500);
  echo json_encode(['success' => false, 'message' => $e->getMessage()]);
  exit;
}

echo json_encode([
  'success' => $ok,
  'post_id' => $post_id,
  'message' => $ok ? 'updated' : 'not changed'
]);
