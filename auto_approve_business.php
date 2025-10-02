<?php
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');

$DB_HOST='localhost'; $DB_USER='root'; $DB_PASS=''; $DB_NAME='restaurant_db';

function read_json(){ $raw=file_get_contents('php://input'); $j=json_decode($raw,true); return is_array($j)?$j:[]; }
function out($a){ echo json_encode($a, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES); exit; }
function fail($m,$c=400){ http_response_code($c); out(['status'=>'error','message'=>$m]); }

$body = read_json();
$adminId = intval($_GET['admin_user_id'] ?? $_POST['admin_user_id'] ?? ($body['admin_user_id'] ?? 0));
$userId  = intval($_GET['user_id']       ?? $_POST['user_id']       ?? ($body['user_id']       ?? 0));
if ($adminId<=0 || $userId<=0) fail('admin_user_id and user_id required');

$mysqli = new mysqli($DB_HOST,$DB_USER,$DB_PASS,$DB_NAME);
if ($mysqli->connect_error) fail('DB connect error: '.$mysqli->connect_error,500);

// (แล้วแต่ระบบของคุณว่าต้องเช็ค role แอดมินไหม)
// ตัวอย่าง: ถ้าต้องการเช็คว่า adminId เป็น admin จริง
/*
$chk = $mysqli->prepare("SELECT role FROM tb_user WHERE user_id=?");
$chk->bind_param("i", $adminId);
$chk->execute(); $r = $chk->get_result()->fetch_assoc(); $chk->close();
if (!$r || strtolower($r['role'])!=='admin') fail('forbidden',403);
*/

// อนุมัติที่ tb_business_profile
$sql = "
  UPDATE tb_business_profile bp
  JOIN (
    SELECT business_id FROM tb_business_profile WHERE user_id = ?
  ) b ON bp.business_id = b.business_id
  SET bp.status='approved'
";
$stm = $mysqli->prepare($sql);
$stm->bind_param("i",$userId);
$ok = $stm->execute();
$stm->close();
if(!$ok) fail('Update business_profile failed: '.$mysqli->error,500);

// อัปเดตสถานะที่ tb_user ให้ตรงกัน
$stm2 = $mysqli->prepare("UPDATE tb_user SET business_status='approved' WHERE user_id=?");
$stm2->bind_param("i",$userId);
$ok2 = $stm2->execute();
$stm2->close();
if(!$ok2) fail('Update tb_user failed: '.$mysqli->error,500);

$mysqli->close();
out(['status'=>'success','message'=>'approved']);
