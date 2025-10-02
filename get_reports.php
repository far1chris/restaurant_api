<?php
ob_clean();
header('Content-Type: application/json; charset=utf-8');
require 'config.php';

$status = isset($_GET['status']) ? trim($_GET['status']) : '';
$limit  = isset($_GET['limit'])  ? max(1, (int)$_GET['limit'])  : 50;
$offset = isset($_GET['offset']) ? max(0, (int)$_GET['offset']) : 0;

$sql = "
SELECT r.report_id, r.user_id, r.restaurant_id, r.review_id,
       r.issue_type, r.details, r.status, r.created_at,
       u.name  AS user_name, u.email,
       s.name  AS restaurant_name
FROM tb_report r
JOIN tb_user u        ON u.user_id = r.user_id
JOIN tb_restaurants s ON s.restaurant_id = r.restaurant_id
".($status!=='' ? "WHERE r.status = :status" : "")."
ORDER BY r.created_at DESC
LIMIT :limit OFFSET :offset
";

$stmt = $pdo->prepare($sql);
if ($status!=='') $stmt->bindValue(':status', $status, PDO::PARAM_STR);
$stmt->bindValue(':limit',  $limit,  PDO::PARAM_INT);
$stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
$stmt->execute();

$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
echo json_encode($rows, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
