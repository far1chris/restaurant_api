<?php
ob_clean();
header('Content-Type: application/json; charset=utf-8');
require 'config.php';

$BASE = rtrim('http://10.0.2.2/restaurant_api', '/');

$rid = isset($_GET['restaurant_id']) ? (int)$_GET['restaurant_id'] : 0;
if ($rid <= 0) { echo '[]'; exit; }

$sql = "SELECT
          r.review_id, r.restaurant_id, r.user_id, r.rating, r.comment, r.created_at,
          u.name AS user_name, u.profile_picture
        FROM tb_review r                 -- << ใช้ tb_review (เอกพจน์)
        JOIN tb_user u ON u.user_id = r.user_id
        WHERE r.restaurant_id = ?
        ORDER BY r.created_at DESC";
$stmt = $pdo->prepare($sql);
$stmt->execute([$rid]);
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

// ทำรูปโปรไฟล์ให้เป็น absolute และ type-safe เบื้องต้น
foreach ($rows as &$row) {
  $pic = trim((string)($row['profile_picture'] ?? ''));
  $row['profile_picture'] = $pic === ''
    ? null
    : (preg_match('#^https?://#i', $pic) ? $pic : $BASE.'/'.ltrim($pic, '/'));
  $row['rating'] = (int)$row['rating'];
}
echo json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
