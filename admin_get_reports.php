<?php
require __DIR__ . '/config.php';
require __DIR__ . '/admin_guard.php';
header('Content-Type: application/json; charset=utf-8');

$in = json_decode(file_get_contents('php://input'), true) ?: [];
if (!empty($_GET)) $in = array_replace($in, $_GET);

$admin_user_id = (int)($in['admin_user_id'] ?? 0);
require_admin($pdo, $admin_user_id);

// filters
$status = trim((string)($in['status'] ?? ''));
$q      = trim((string)($in['q'] ?? ''));
$limit  = max(0, min(200, (int)($in['limit'] ?? 50))); // cap 200
$offset = max(0, (int)($in['offset'] ?? 0));

$allowedStatus = ['Pending','Resolved','Rejected'];
if ($status !== '' && !in_array($status, $allowedStatus, true)) $status = '';

$where = [];
$params = [];

if ($status !== '') { $where[] = 'r.status = ?'; $params[] = $status; }
if ($q !== '') {
  $where[] = '(u.name LIKE ? OR u.email LIKE ? OR COALESCE(rest.name,"") LIKE ? OR r.issue_type LIKE ?)';
  $like = "%$q%";
  array_push($params, $like, $like, $like, $like);
}
$whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

// count
$sqlCount = "
  SELECT COUNT(*) FROM tb_report r
  LEFT JOIN tb_user u ON u.user_id = r.user_id
  LEFT JOIN tb_restaurants rest ON rest.restaurant_id = r.restaurant_id
  $whereSql
";
$stmt = $pdo->prepare($sqlCount);
$stmt->execute($params);
$total = (int)$stmt->fetchColumn();

// list (⚠️ inline limit/offset ที่ cast แล้ว)
$sql = "
  SELECT
    r.report_id, r.user_id, u.name AS user_name, u.email AS user_email,
    r.restaurant_id, rest.name AS restaurant_name,
    r.issue_type, r.status, r.created_at
  FROM tb_report r
  LEFT JOIN tb_user u ON u.user_id = r.user_id
  LEFT JOIN tb_restaurants rest ON rest.restaurant_id = r.restaurant_id
  $whereSql
  ORDER BY r.report_id DESC
  LIMIT $limit OFFSET $offset
";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

echo json_encode(['status'=>'success','total'=>$total,'reports'=>$rows],
  JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
