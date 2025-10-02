<?php
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');

$DB_HOST='localhost'; $DB_USER='root'; $DB_PASS=''; $DB_NAME='restaurant_db';
$BASE_URL = 'http://10.0.2.2/restaurant_api';

function read_json(){ $j=json_decode(file_get_contents('php://input'),true); return is_array($j)?$j:[]; }
function abs_url($b,$p){ if(!$p) return null; if(preg_match('#^https?://#',$p)) return $p; return rtrim($b,'/').'/'.ltrim($p,'/'); }
function fail($m,$c=400){ http_response_code($c); echo json_encode(['status'=>'error','message'=>$m],JSON_UNESCAPED_UNICODE); exit; }
function ok($d){ echo json_encode($d,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES); exit; }

$body = read_json();
$adminId = intval($_GET['admin_user_id'] ?? $_POST['admin_user_id'] ?? ($body['admin_user_id'] ?? 0));
if ($adminId<=0) fail('admin_user_id is required');

$mysqli = new mysqli($DB_HOST,$DB_USER,$DB_PASS,$DB_NAME);
if ($mysqli->connect_error) fail('DB connect error: '.$mysqli->connect_error,500);
$mysqli->set_charset('utf8mb4');

// verify admin
$stm=$mysqli->prepare("SELECT role FROM tb_user WHERE user_id=? LIMIT 1");
$stm->bind_param("i",$adminId); $stm->execute(); $stm->bind_result($role); $stm->fetch(); $stm->close();
if (strtolower($role)!=='admin') fail('Forbidden',403);

// มีคอลัมน์ status ใน tb_business_profile ไหม
$hasStatus=false; $chk=$mysqli->query("SHOW COLUMNS FROM tb_business_profile LIKE 'status'");
if($chk && $chk->num_rows>0) $hasStatus=true; if($chk) $chk->free();

// ดึง users + แถวล่าสุดของโปรไฟล์ธุรกิจต่อ user
$sql = "
SELECT u.user_id,u.name,u.email,u.phone,u.role,u.status,u.profile_picture,u.created_at,
       bp.business_id,".($hasStatus?"bp.status":"NULL")." AS bp_status
FROM tb_user u
LEFT JOIN (
  SELECT b1.*
  FROM tb_business_profile b1
  INNER JOIN (
    SELECT user_id, MAX(business_id) max_id
    FROM tb_business_profile GROUP BY user_id
  ) t ON t.user_id=b1.user_id AND t.max_id=b1.business_id
) bp ON bp.user_id=u.user_id
ORDER BY u.user_id DESC";

$res=$mysqli->query($sql); if(!$res) fail('SQL error: '.$mysqli->error,500);

$out=[];
while($r=$res->fetch_assoc()){
  $r['profile_picture']=abs_url($BASE_URL,$r['profile_picture']);

  $biz=null; $requested=0;
  if(!empty($r['business_id'])){
    if($hasStatus && !empty($r['bp_status'])){
      $biz=strtolower($r['bp_status']);
      $requested = in_array($biz,['pending','requested'])?1:0;
    }else{
      $biz='requested'; // ไม่มีคอลัมน์ status → แค่มีแถวถือว่าขอสิทธิ์
      $requested=1;
    }
  }

  $r['business_status']=$biz;
  $r['biz_status']=$biz;
  $r['businessStatus']=$biz;
  $r['requested_business']=$requested;
  $r['is_business_request']=$requested;

  unset($r['business_id'],$r['bp_status']);
  $out[]=$r;
}
$res->free(); $mysqli->close();
ok($out);
