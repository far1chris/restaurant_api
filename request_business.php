<?php
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');

$DB_HOST='localhost'; $DB_USER='root'; $DB_PASS=''; $DB_NAME='restaurant_db';

function read_json(){ $raw=file_get_contents('php://input'); $j=json_decode($raw,true); return is_array($j)?$j:[]; }
function out($arr){ echo json_encode($arr, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES); exit; }
function fail($m,$c=400){ http_response_code($c); out(['status'=>'error','message'=>$m]); }

$body = read_json();
$userId = intval($body['user_id'] ?? $_POST['user_id'] ?? 0);
$bizName = trim($body['business_name'] ?? '');
$contact = trim($body['contact'] ?? $body['contact_info'] ?? '');

if ($userId<=0) fail('user_id required');

$mysqli = new mysqli($DB_HOST,$DB_USER,$DB_PASS,$DB_NAME);
if ($mysqli->connect_error) fail('DB connect error: '.$mysqli->connect_error,500);
$mysqli->set_charset('utf8mb4');

$hasStatus = false;
$chk = $mysqli->query("SHOW COLUMNS FROM tb_business_profile LIKE 'status'");
if ($chk && $chk->num_rows>0) $hasStatus = true;
if ($chk) $chk->free();

if ($hasStatus) {
  $stm = $mysqli->prepare("INSERT INTO tb_business_profile(user_id,business_name,contact_info,status) VALUES(?,?,?,'requested')");
  $stm->bind_param("iss",$userId,$bizName,$contact);
} else {
  $stm = $mysqli->prepare("INSERT INTO tb_business_profile(user_id,business_name,contact_info) VALUES(?,?,?)");
  $stm->bind_param("iss",$userId,$bizName,$contact);
}
$ok = $stm->execute();
if(!$ok) fail('insert failed: '.$mysqli->error,500);
$stm->close();

$mysqli->close();
out(['status'=>'success','message'=>'requested']);
