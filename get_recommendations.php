<?php
// get_recommendations.php — Hybrid v2.12 (CBF + CF + Sentiment + Instant Exploration)
// + new_only: แสดงเฉพาะ “ร้านใหม่คุณภาพ” (อายุไม่เกิน 30 วัน และ avg(review) >= 4.0 หรือไม่มีรีวิว)
// + คะแนนร้านต้องมาจาก tb_review เท่านั้น (ถ้าไม่มีรีวิว = NULL), ไม่อิง r.rating

declare(strict_types=1);
if (ob_get_level()) { ob_end_clean(); }
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/config.php';
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

/* ======================= Helpers ======================= */
function json_in(): array { $raw = file_get_contents('php://input'); $j = $raw ? json_decode($raw, true) : []; return is_array($j) ? $j : []; }
function read_input(): array { return array_merge($_GET, json_in()); }
function clamp01(float $x): float { return max(0.0, min(1.0, $x)); }
function log1p_norm(int $x, int $max): float { if ($max <= 0) return 0.0; return log(1 + $x) / log(1 + $max); }
function haversine_km(float $lat1, float $lng1, float $lat2, float $lng2): float {
  $R = 6371.0; $dLat = deg2rad($lat2 - $lat1); $dLng = deg2rad($lng2 - $lng1);
  $a = sin($dLat/2)**2 + cos(deg2rad($lat1))*cos(deg2rad($lat2))*sin($dLng/2)**2;
  return 2*$R*asin(min(1.0, sqrt($a)));
}
function exp_decay(float $d, float $scale): float { return exp(-$d / max($scale, 1e-6)); }
function boolish(mixed $v): int {
  if (is_bool($v)) return $v ? 1 : 0;
  if (is_numeric($v)) return ((int)$v) !== 0 ? 1 : 0;
  $s = strtolower(trim((string)$v));
  return in_array($s, ['1','true','yes','y','on'], true) ? 1 : 0;
}
function rand01_from_key(string $key): float { $h = crc32($key); return ($h & 0xffff) / 65535.0; }

/* --- แปลงราคาในช่องเมนูให้เป็นตัวเลข (รองรับมีคำ/สัญลักษณ์ปน) --- */
function parse_price_num(mixed $raw): ?float {
  if ($raw === null) return null;
  if (is_numeric($raw)) { $v = (float)$raw; return $v > 0 ? $v : null; }
  $s = trim((string)$raw);
  if ($s === '' || strtolower($s) === 'null') return null;
  if (preg_match('/(\d+(?:\.\d+)?)/', str_replace(',', '', $s), $m)) {
    $v = (float)$m[1];
    return $v > 0 ? $v : null;
  }
  return null;
}

/* ---------- Thai-aware tokenization + small synonym normalization ---------- */
function has_thai(string $s): bool { return preg_match('/\p{Thai}/u', $s) === 1; }
function tokenize_thai(string $text): array {
  $text = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text) ?? '';
  if (class_exists('IntlBreakIterator')) {
    $bi = IntlBreakIterator::createWordInstance('th_TH');
    $bi->setText($text);
    $tokens = [];
    for ($start = $bi->first(), $end = $bi->next(); $end !== false; $start = $end, $end = $bi->next()) {
      $w = trim(mb_strtolower(mb_substr($text, $start, $end - $start, 'UTF-8'), 'UTF-8'));
      if ($w !== '' && mb_strlen($w, 'UTF-8') >= 2) $tokens[] = $w;
    }
    return $tokens;
  }
  $s = mb_strtolower(preg_replace('/\s+/u', '', $text) ?? '', 'UTF-8');
  $len = mb_strlen($s, 'UTF-8'); $out = [];
  for ($i=0; $i<$len; $i++) {
    $g2 = mb_substr($s, $i, 2, 'UTF-8'); if (mb_strlen($g2,'UTF-8')===2) $out[] = $g2;
    $g3 = mb_substr($s, $i, 3, 'UTF-8'); if (mb_strlen($g3,'UTF-8')===3) $out[] = $g3;
  }
  return $out;
}
function normalize_token(string $t): string {
  static $map = [
    'ก๋วยเตี๋ยว' => 'บะหมี่', 'ราเมง' => 'บะหมี่', 'บะหมี่' => 'บะหมี่',
    'ซูชิ' => 'ซูชิ', 'ชูชิ' => 'ซูชิ', 'ชูช' => 'ซูชิ',
    'ก๋วยเตี๋ยวหมู' => 'บะหมี่หมู', 'บะหมี่หมู' => 'บะหมี่หมู',
  ];
  return $map[$t] ?? $t;
}
function normalize_tokens(array $ts): array { $out=[]; foreach ($ts as $t) { $t=normalize_token($t); if ($t!=='') $out[]=$t; } return $out; }
function tokenize(string $text): array {
  if ($text === '') return [];
  $text = mb_strtolower($text, 'UTF-8');
  if (has_thai($text)) return normalize_tokens(tokenize_thai($text));
  $text = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $text) ?? '';
  $parts = preg_split('/\s+/u', trim($text)) ?: [];
  $out = [];
  foreach ($parts as $w) if (mb_strlen($w, 'UTF-8') >= 2) $out[] = normalize_token($w);
  return $out;
}

/* ---------- Opening hours: default unknown=0 ---------- */
function is_open_now(?string $openingHour, DateTime $now): int {
  if (!$openingHour) return 0;
  if (!preg_match('/^(\d{1,2}):(\d{2})-(\d{1,2}):(\d{2})$/', $openingHour, $m)) return 0;
  [$all,$h1,$m1,$h2,$m2]=$m; $h1=(int)$h1; $m1=(int)$m1; $h2=(int)$h2; $m2=(int)$m2;
  $start=(clone $now)->setTime($h1,$m1); $end=(clone $now)->setTime($h2,$m2);
  if ($end <= $start) return ($now >= $start || $now <= $end) ? 1 : 0; // overnight
  return ($now >= $start && $now <= $end) ? 1 : 0;
}

function is_placeholder_img(?string $u): bool {
  if (!$u) return true;
  $s = strtolower(trim($u));
  if ($s === '') return true;
  $needles = ['picsum.photos', 'via.placeholder.com', 'placeholder.com', '/noimage', 'example.com/placeholder'];
  foreach ($needles as $n) if (str_contains($s, $n)) return true;
  return false;
}

/* ---------- Popular fallback (respect new_only & rating-from-review) ---------- */
function output_popular_fallback(PDO $pdo, int $limit, ?float $lat=null, ?float $lng=null, int $newOnly=0): void {
  $conds = [];
  if ($newOnly) { $conds[] = "r.created_at >= NOW() - INTERVAL 30 DAY"; }
  $whereSql = $conds ? ("WHERE ".implode(" AND ", $conds)) : "";

  $sql = "
    SELECT r.restaurant_id, r.name, r.category_id, r.address,
           r.avg_price, r.opening_hour, r.phone,
           r.latitude, r.longitude, r.image_url, r.created_at,
           COALESCE(b.bm,0) AS bm,
           COALESCE(v.rv_cnt,0) AS rv_cnt,
           v.rv_avg
    FROM tb_restaurants r
    LEFT JOIN (SELECT restaurant_id, COUNT(*) bm FROM tb_bookmark GROUP BY restaurant_id) b
      ON b.restaurant_id=r.restaurant_id
    LEFT JOIN (SELECT restaurant_id, COUNT(*) rv_cnt, AVG(rating) rv_avg FROM tb_review GROUP BY restaurant_id) v
      ON v.restaurant_id=r.restaurant_id
    $whereSql
    ".($newOnly ? "AND (v.rv_avg >= 4.0 OR v.rv_avg IS NULL)" : "")."
    ORDER BY COALESCE(b.bm,0) DESC, COALESCE(v.rv_cnt,0) DESC, r.created_at DESC
    LIMIT ".(int)$limit;

  // แก้กรณีไม่มี WHERE แต่มี AND
  $sql = preg_replace('/\sAND\s/i', ' WHERE ', $sql, 1);

  $rows = $pdo->query($sql)->fetchAll();
  if (!$rows) { echo json_encode([], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES); exit; }

  $ids = array_map(fn($r)=>(int)$r['restaurant_id'], $rows);
  $in  = implode(',', array_fill(0, count($ids), '?'));
  $st  = $pdo->prepare("
    SELECT restaurant_id,name,description,image_url,price,is_featured,food_id
    FROM tb_fooditem
    WHERE restaurant_id IN ($in)
    ORDER BY is_featured DESC, food_id ASC
  ");
  $st->execute($ids);

  $menuOne = [];
  $minPriceByRid = [];
  $minItemByRid  = [];
  foreach ($st->fetchAll() as $m) {
    $rid=(int)$m['restaurant_id'];
    if (!isset($menuOne[$rid])) $menuOne[$rid]=$m;

    $p = parse_price_num($m['price'] ?? null);
    if ($p !== null && (!isset($minPriceByRid[$rid]) || $p < $minPriceByRid[$rid])) {
      $minPriceByRid[$rid] = $p;
      $minItemByRid[$rid]  = (string)($m['name'] ?? '');
    }
  }

  $maxBm = 1; $maxRv = 1;
  foreach ($rows as $r) { $maxBm = max($maxBm, (int)$r['bm']); $maxRv = max($maxRv, (int)$r['rv_cnt']); }

  $now = new DateTime('now', new DateTimeZone('Asia/Bangkok'));
  $out = [];
  foreach ($rows as $r) {
    $rid = (int)$r['restaurant_id'];
    $bm  = (int)$r['bm'];
    $rv  = (int)$r['rv_cnt'];
    $rvAvg = isset($r['rv_avg']) ? (float)$r['rv_avg'] : null;
    $ratingNorm = $rvAvg !== null ? clamp01($rvAvg/5.0) : 0.5; // เป็นกลางถ้าไม่มีรีวิว

    $pop = clamp01(0.6*log1p_norm($bm,$maxBm) + 0.4*log1p_norm($rv,$maxRv));

    $dist=null; $prox=0.0;
    if ($lat!==null && $lng!==null && $r['latitude']!==null && $r['longitude']!==null) {
      $dist = haversine_km($lat,$lng,(float)$r['latitude'],(float)$r['longitude']);
      $prox = exp_decay($dist, 8.0/(2.0*log(2.0)));
    }

    $m = $menuOne[$rid] ?? null;
    $foodName = (string)($m['name'] ?? '');
    $foodDesc = (string)($m['description'] ?? '');
    $foodImg  = (string)($m['image_url'] ?? '');
    if (is_placeholder_img($foodImg)) $foodImg='';

    $reasons=[];
    if ($dist!==null) $reasons[]="ใกล้คุณ ~".round($dist,1)." กม.";
    if ($rvAvg !== null && $rvAvg>=4.25) $reasons[]="เรตติ้งดี (≈".round($rvAvg,1)."/5)";
    if ($pop>=0.75) $reasons[]="ยอดนิยม";
    if (is_open_now($r['opening_hour'] ?? null, $now)) $reasons[]="เปิดอยู่ตอนนี้";

    $score = 0.5*$pop + 0.3*$ratingNorm + 0.2*$prox;

    $out[] = [
      'restaurant_id'=>$rid, 'id'=>$rid,
      'name'=>(string)($r['name'] ?? ''),
      'display_name'=>(string)($r['name'] ?? ($foodName ?: 'ไม่ระบุชื่อร้าน')),
      'category_id'=>(int)($r['category_id'] ?? 0),
      'address'=>(string)($r['address'] ?? ''), 'avg_price'=>isset($r['avg_price'])?(float)$r['avg_price']:null,
      'rating'=>($rvAvg !== null ? round($rvAvg,2) : null), // ★ มาจากรีวิวเท่านั้น
      'opening_hour'=>(string)($r['opening_hour'] ?? ''), 'phone'=>(string)($r['phone'] ?? ''),
      'latitude'=>$r['latitude']!==null?(float)$r['latitude']:null, 'longitude'=>$r['longitude']!==null?(float)$r['longitude']:null,
      'image_url'=>(string)($r['image_url'] ?? ''),
      'bookmark_count'=>$bm, 'review_count'=>$rv, 'popularity'=>round($pop,4),
      'created_at'=>(string)($r['created_at'] ?? ''),
      'food_name'=>$foodName, 'food_description'=>$foodDesc, 'food_image_url'=>$foodImg,
      'min_price'=>$minPriceByRid[$rid] ?? null, 'min_price_item'=>$minItemByRid[$rid] ?? '',
      'distance_km'=>$dist!==null?round($dist,3):null,
      'score'=>round($score,6), 'reason'=>implode(' · ',$reasons),
    ];
  }
  echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit;
}

/* ======================= Inputs ======================= */
$in = read_input();

/* รองรับชื่อตัวแปรหลายรูปแบบ */
$lat    = isset($in['lat']) ? (float)$in['lat'] :
          (isset($in['latitude']) ? (float)$in['latitude'] :
          (isset($in['user_lat']) ? (float)$in['user_lat'] : null));
$lng    = isset($in['lng']) ? (float)$in['lng'] :
          (isset($in['longitude']) ? (float)$in['longitude'] :
          (isset($in['user_lng']) ? (float)$in['user_lng'] : null));

$userId = isset($in['user_id']) ? max(0,(int)$in['user_id']) :
          (isset($in['uid']) ? max(0,(int)$in['uid']) : 0);

$limit  = isset($in['limit']) ? max(1,(int)$in['limit']) :
          (isset($in['topK']) ? max(1,(int)$in['topK']) : 50);

/* NEW: nonce สำหรับสุ่มผล “ต่อคำขอ” */
$nonce = isset($in['nonce']) ? (string)$in['nonce'] :
         (isset($in['rand']) ? (string)$in['rand'] : '');

/* NEW: เฉพาะร้านใหม่คุณภาพ */
$newOnly = isset($in['new_only']) ? boolish($in['new_only'])
         : (isset($in['new']) ? boolish($in['new']) : 0);

/* weights */
$wContent = isset($in['w_content']) ? (float)$in['w_content'] : (isset($in['w_cos']) ? (float)$in['w_cos'] : 0.30);
$wRating  = isset($in['w_rating'])  ? (float)$in['w_rating']  : 0.25;
$wSent    = isset($in['w_sent'])    ? (float)$in['w_sent']    : 0.10;
$wProx    = isset($in['w_prox'])    ? (float)$in['w_prox']    : 0.20;
$wPop     = isset($in['w_pop'])     ? (float)$in['w_pop']     : 0.10;
$wOpen    = isset($in['w_open'])    ? (float)$in['w_open']    : 0.00;
$wCuisine = isset($in['w_cuisine']) ? (float)$in['w_cuisine'] : 0.18;
$wIBCF    = isset($in['w_cf_item']) ? (float)$in['w_cf_item'] : (isset($in['w_ibcf']) ? (float)$in['w_ibcf'] : 0.12);
$wUBCF    = isset($in['w_cf_user']) ? (float)$in['w_cf_user'] : (isset($in['w_ubcf']) ? (float)$in['w_ubcf'] : 0.10);
/* NEW: น้ำหนัก exploration */
$wExplore = isset($in['w_explore']) ? (float)$in['w_explore'] : 0.06;

if (isset($in['weights']) && is_array($in['weights'])) {
  $w = $in['weights'];
  if (isset($w['w_content']) || isset($w['w_cos'])) $wContent = isset($w['w_content'])?(float)$w['w_content']:(isset($w['w_cos'])?(float)$w['w_cos']:$wContent);
  if (isset($w['w_rating']))  $wRating  = (float)$w['w_rating'];
  if (isset($w['w_sent']))    $wSent    = (float)$w['w_sent'];
  if (isset($w['w_prox']))    $wProx    = (float)$w['w_prox'];
  if (isset($w['w_pop']))     $wPop     = (float)$w['w_pop'];
  if (isset($w['w_open']))    $wOpen    = (float)$w['w_open'];
  if (isset($w['w_cuisine'])) $wCuisine = (float)$w['w_cuisine'];
  if (isset($w['w_cf_item']) || isset($w['w_ibcf'])) $wIBCF = isset($w['w_cf_item'])?(float)$w['w_cf_item']:(float)$w['w_ibcf'];
  if (isset($w['w_cf_user']) || isset($w['w_ubcf'])) $wUBCF = isset($w['w_cf_user'])?(float)$w['w_cf_user']:(float)$w['w_ubcf'];
  if (isset($w['w_explore'])) $wExplore = (float)$w['w_explore'];
}

/* seed + sameCategoryOnly */
$seedRid = isset($in['seed_restaurant_id']) ? max(0,(int)$in['seed_restaurant_id']) :
           (isset($in['seedRestaurantId'])  ? max(0,(int)$in['seedRestaurantId'])  :
           (isset($in['seed_rid'])          ? max(0,(int)$in['seed_rid'])          : 0));

$sameCatOnly = isset($in['same_category_only']) ? boolish($in['same_category_only']) :
               (isset($in['sameCategoryOnly'])  ? boolish($in['sameCategoryOnly'])  : 0);

/* -------- Auto pick seed -------- */
if ($seedRid <= 0 && $userId > 0) {
  try {
    $st = $pdo->prepare("SELECT restaurant_id FROM tb_bookmark WHERE user_id=? ORDER BY created_at DESC LIMIT 1");
    $st->execute([$userId]);
    $seedRid = (int)($st->fetchColumn() ?: 0);
    if ($seedRid <= 0) {
      $st = $pdo->prepare("SELECT restaurant_id FROM tb_review WHERE user_id=? ORDER BY created_at DESC LIMIT 1");
      $st->execute([$userId]); $seedRid = (int)($st->fetchColumn() ?: 0);
    }
    if ($seedRid <= 0) {
      $st = $pdo->prepare("SELECT restaurant_id FROM tb_post WHERE user_id=? AND restaurant_id IS NOT NULL ORDER BY created_at DESC LIMIT 1");
      $st->execute([$userId]); $seedRid = (int)($st->fetchColumn() ?: 0);
    }
    if ($seedRid <= 0) {
      $st = $pdo->prepare("SELECT restaurant_id FROM tb_recommendation WHERE user_id=? ORDER BY created_at DESC LIMIT 1");
      $st->execute([$userId]); $seedRid = (int)($st->fetchColumn() ?: 0);
    }
  } catch (Throwable $e) { /* noop */ }
}

/* ======================= Preferences ======================= */
$prefs = ['categories'=>[], 'diet'=>[], 'spice'=>null, 'budget'=>['min'=>null,'max'=>null], 'max_distance_km'=>null];
if ($userId > 0) {
  $st = $pdo->prepare("SELECT preferences FROM tb_user WHERE user_id=?");
  $st->execute([$userId]);
  $raw = (string)($st->fetchColumn() ?: '');
  $j = json_decode($raw, true);
  if (is_array($j)) {
    foreach (['categories','diet'] as $k) if (!empty($j[$k]) && is_array($j[$k])) $prefs[$k] = $j[$k];
    if (isset($j['spice'])) $prefs['spice'] = $j['spice'];
    if (isset($j['budget']) && is_array($j['budget'])) {
      $prefs['budget']['min'] = isset($j['budget']['min']) ? (float)$j['budget']['min'] : null;
      $prefs['budget']['max'] = isset($j['budget']['max']) ? (float)$j['budget']['max'] : null;
    }
    if (isset($j['max_distance_km']) && is_numeric($j['max_distance_km']))
      $prefs['max_distance_km'] = max(0.5, (float)$j['max_distance_km']);
  }
}

$catNames=[];
if (!empty($prefs['categories'])) {
  $catIds = array_values(array_unique(array_filter($prefs['categories'], fn($v)=>is_numeric($v))));
  if ($catIds) {
    $inCat = implode(',', array_fill(0, count($catIds), '?'));
    $st = $pdo->prepare("SELECT category_name FROM tb_category WHERE category_id IN ($inCat)");
    $st->execute($catIds);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $nm) if (is_string($nm) && $nm!=='') $catNames[]=$nm;
  }
}
$distCap   = $prefs['max_distance_km'] ?? 8.0;
$proxScale = $distCap / (2.0 * log(2.0));

/* =================== Likes → category summary =================== */
$likedRidSet = [];
$likedCatCount = [];
$catNameById = [];
$seedCatId = 0; $seedCatName = '';

try {
  if ($userId > 0) {
    $st = $pdo->prepare("SELECT restaurant_id FROM tb_bookmark WHERE user_id=?");
    $st->execute([$userId]);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $rid) $likedRidSet[(int)$rid] = true;

    $st = $pdo->prepare("SELECT restaurant_id FROM tb_review WHERE user_id=? AND rating>=4");
    $st->execute([$userId]);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $rid) $likedRidSet[(int)$rid] = true;
  }
  if ($seedRid > 0) $likedRidSet[$seedRid] = true;

  if (!empty($likedRidSet)) {
    $ids = array_keys($likedRidSet);
    $in  = implode(',', array_fill(0, count($ids), '?'));
    $sql = "SELECT r.restaurant_id, r.category_id, c.category_name
            FROM tb_restaurants r
            LEFT JOIN tb_category c ON c.category_id=r.category_id
            WHERE r.restaurant_id IN ($in)";
    $st = $pdo->prepare($sql); $st->execute($ids);
    foreach ($st->fetchAll() as $row) {
      $cid = (int)($row['category_id'] ?? 0);
      if ($cid > 0) {
        $likedCatCount[$cid] = ($likedCatCount[$cid] ?? 0) + 1;
        $catNameById[$cid] = (string)($row['category_name'] ?? '');
      }
      if ($seedRid > 0 && (int)$row['restaurant_id'] === $seedRid) {
        $seedCatId   = $cid;
        $seedCatName = (string)($row['category_name'] ?? '');
      }
    }
  }
} catch (Throwable $e) { /* silent */ }

/* =================== Candidate selection =================== */
$K = min(1200, max(300, $limit * 12));
$params=[]; $where=[]; $bbox=false;

if ($lat !== null && $lng !== null) {
  $bbox=true;
  $d=$distCap>0?$distCap:8.0;
  $dLat=$d/111.0; $dLng=$d/(111.0*max(0.1, cos(deg2rad($lat))));
  $where[]="latitude IS NOT NULL AND longitude IS NOT NULL";
  $where[]="latitude BETWEEN :minLat AND :maxLat";
  $where[]="longitude BETWEEN :minLng AND :maxLng";
  $params[':minLat']=$lat-$dLat; $params[':maxLat']=$lat+$dLat;
  $params[':minLng']=$lng-$dLng; $params[':maxLng']=$lng+$dLng;
}

/* เงื่อนไขร้านใหม่คุณภาพในขั้น SQL (created_at) */
if ($newOnly) { $where[] = "created_at >= NOW() - INTERVAL 30 DAY"; }

if ($sameCatOnly) {
  $targetCatId = 0;
  if ($seedCatId > 0) { $targetCatId = $seedCatId; }
  elseif (!empty($likedCatCount)) { arsort($likedCatCount); $targetCatId = (int)array_key_first($likedCatCount); }
  if ($targetCatId > 0) { $where[] = "category_id = :seedCatId"; $params[':seedCatId'] = $targetCatId; }
}

$prefTerms=[]; foreach((array)$prefs['categories'] as $c) $prefTerms[]=(string)$c;
foreach($catNames as $nm) $prefTerms[]=(string)$nm;
foreach((array)$prefs['diet'] as $d)$prefTerms[]=(string)$d;
if (is_string($prefs['spice']) && $prefs['spice']!=='') $prefTerms[]=(string)$prefs['spice'];
$fulltextQuery = trim(implode(' ', array_unique(array_filter($prefTerms))));

$baseFields         = "restaurant_id,name,category_id,address,avg_price,opening_hour,phone,latitude,longitude,image_url,created_at";
$baseFieldsFallback = "restaurant_id,name,category_id,address,avg_price,opening_hour,phone,latitude,longitude,created_at";
$cand=[];

$buildSql = function(string $fields, array $where, bool $useFT){
  $sql="SELECT $fields FROM tb_restaurants";
  if ($where) $sql.=" WHERE ".implode(" AND ", $where);
  if ($useFT) {
    $sql.=($where?" AND ":" WHERE ")." MATCH(name,address) AGAINST(:q IN NATURAL LANGUAGE MODE)";
    $sql.=" ORDER BY MATCH(name,address) AGAINST(:q IN NATURAL LANGUAGE MODE) DESC, created_at DESC";
  } else {
    $sql.=" ORDER BY created_at DESC";
  }
  $sql.=" LIMIT %K%";
  return $sql;
};

try {
  $sql = str_replace('%K%', (string)$K, $buildSql($baseFields, $where, $fulltextQuery!==''));
  $st = $pdo->prepare($sql);
  foreach($params as $k=>$v) $st->bindValue($k,$v);
  if ($fulltextQuery!=='') $st->bindValue(':q',$fulltextQuery,PDO::PARAM_STR);
  $st->execute(); $cand=$st->fetchAll();
} catch(Throwable $e) {
  try {
    $sql = str_replace('%K%', (string)$K, $buildSql($baseFieldsFallback, $where, $fulltextQuery!==''));
    $st = $pdo->prepare($sql);
    foreach($params as $k=>$v) $st->bindValue($k,$v);
    if ($fulltextQuery!=='') $st->bindValue(':q',$fulltextQuery,PDO::PARAM_STR);
    $st->execute(); $cand=$st->fetchAll();
  } catch(Throwable $e2) {
    $sql = str_replace('%K%', (string)$K, $buildSql($baseFieldsFallback, $where, false));
    $st = $pdo->prepare($sql); $st->execute($params); $cand=$st->fetchAll();
  }
}

if ($bbox && count($cand) < $limit) {
  try {
    $sql = "SELECT $baseFields FROM tb_restaurants
            WHERE (latitude IS NULL OR longitude IS NULL)"
           .($newOnly ? " AND created_at >= NOW() - INTERVAL 30 DAY" : "")
           ." ORDER BY created_at DESC
            LIMIT ".max(10,$limit*2);
    $extra=$pdo->query($sql)->fetchAll();
  } catch(Throwable $e) {
    $sql = "SELECT $baseFieldsFallback FROM tb_restaurants
            WHERE (latitude IS NULL OR longitude IS NULL)"
           .($newOnly ? " AND created_at >= NOW() - INTERVAL 30 DAY" : "")
           ." ORDER BY created_at DESC
            LIMIT ".max(10,$limit*2);
    $extra=$pdo->query($sql)->fetchAll();
  }
  $cand=array_merge($cand,$extra);
}

/* =================== Early fallback =================== */
$rsById=[]; $candIds=[];
foreach($cand as $row){ $rid=(int)$row['restaurant_id']; $rsById[$rid]=$row; $candIds[]=$rid; }
if(!$candIds){ output_popular_fallback($pdo, $limit, $lat, $lng, $newOnly); }
$inClause=implode(',', array_fill(0,count($candIds),'?'));

/* =================== Load menus / reviews / bookmarks =================== */
$st=$pdo->prepare("
  SELECT restaurant_id,name,description,image_url,price,is_featured,food_id
  FROM tb_fooditem
  WHERE restaurant_id IN ($inClause)
  ORDER BY is_featured DESC, food_id ASC
");
$st->execute($candIds); $menus=$st->fetchAll();

try {
  $st=$pdo->prepare("
    SELECT restaurant_id, user_id, rating, comment, created_at
    FROM tb_review
    WHERE restaurant_id IN ($inClause) AND (1=1)
  ");
  $st->execute($candIds); $reviews=$st->fetchAll();
} catch(Throwable $e) {
  $st=$pdo->prepare("
    SELECT restaurant_id, user_id, rating, comment, created_at
    FROM tb_review
    WHERE restaurant_id IN ($inClause)
  ");
  $st->execute($candIds); $reviews=$st->fetchAll();
}

/* (ยังคงคำนวณค่าเฉลี่ยรวมระบบเพื่อใช้ที่อื่นได้หากจำเป็น แต่จะไม่ใช้เป็นคะแนนร้านที่แสดงผล) */
$g=$pdo->query("SELECT AVG(rating) AS gmean FROM tb_review")->fetch();
$globalMean=isset($g['gmean'])?(float)$g['gmean']:3.8;

$st=$pdo->prepare("SELECT restaurant_id,COUNT(*) AS cnt FROM tb_bookmark WHERE restaurant_id IN ($inClause) GROUP BY restaurant_id");
$st->execute($candIds); $bm=$st->fetchAll(PDO::FETCH_KEY_PAIR) ?: [];

/* group & compute min price per restaurant */
$menuByRid=[]; $minPriceByRid=[]; $minItemByRid=[];
foreach($menus as $m){
  $rid=(int)$m['restaurant_id'];
  $menuByRid[$rid][]=$m;
  $p = parse_price_num($m['price'] ?? null);
  if ($p !== null && (!isset($minPriceByRid[$rid]) || $p < $minPriceByRid[$rid])) {
    $minPriceByRid[$rid] = $p;
    $minItemByRid[$rid]  = (string)($m['name'] ?? '');
  }
}

$reviewByRid=[]; $reviewCount=[]; $reviewSum=[]; $ratingByRidUser=[];
foreach($reviews as $rv){
  $rid=(int)$rv['restaurant_id']; $uid=isset($rv['user_id'])?(int)$rv['user_id']:0;
  $reviewByRid[$rid][]=$rv;
  $reviewCount[$rid]=($reviewCount[$rid]??0)+1;
  $reviewSum[$rid]=($reviewSum[$rid]??0)+(float)$rv['rating'];
  if ($uid>0) { $ratingByRidUser[$rid][$uid]=(float)$rv['rating']; }
}
$maxBm = $bm ? max($bm) : 1;
$maxRevCnt = $reviewCount ? max($reviewCount) : 1;

/* ---- sets for penalty/rotation ---- */
$bookmarkSet = [];
$recentSeen  = [];
if ($userId > 0) {
  try {
    $st = $pdo->prepare("SELECT restaurant_id FROM tb_bookmark WHERE user_id=?");
    $st->execute([$userId]);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $rid) { $bookmarkSet[(int)$rid] = true; }
  } catch (Throwable $e) {}
  try {
    $st = $pdo->prepare("
      SELECT restaurant_id FROM tb_navigation WHERE user_id=? AND restaurant_id IS NOT NULL AND created_at > NOW() - INTERVAL 30 MINUTE
      UNION
      SELECT restaurant_id FROM tb_post WHERE user_id=? AND restaurant_id IS NOT NULL AND created_at > NOW() - INTERVAL 30 MINUTE
    ");
    $st->execute([$userId, $userId]);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $rid) { $recentSeen[(int)$rid] = true; }
  } catch (Throwable $e) {}
}

/* =================== TF-IDF (CBF) =================== */
$docs=[]; $docTxt=[];
foreach($rsById as $rid=>$row){
  $name=(string)($row['name']??'');
  $doc =$name.' '.(string)($row['address']??'');
  if(!empty($menuByRid[$rid])) foreach($menuByRid[$rid] as $m){ $doc.=' '.(string)$m['name'].' '.(string)$m['description']; }
  $tokens=tokenize($doc); $docs[$rid]=$tokens?:tokenize($name); $docTxt[$rid]=$doc;
}
$N=count($docs); if($N===0){ output_popular_fallback($pdo, $limit, $lat, $lng, $newOnly); }
$df=[]; foreach($docs as $rid=>$tks) foreach(array_unique($tks) as $t){ $df[$t]=($df[$t]??0)+1; }
$idf=[]; foreach($df as $t=>$c){ $idf[$t]=log((($N+1.0)/($c+1.0)))+1.0; }

$docVec=[]; $norms=[];
foreach($docs as $rid=>$tks){
  $tf=[]; $len=count($tks) ?: 1; foreach($tks as $t) $tf[$t]=($tf[$t]??0)+1;
  $vec=[]; $sum=0.0; foreach($tf as $t=>$cnt){ if(!isset($idf[$t])) continue; $w=($cnt/$len)*$idf[$t]; $vec[$t]=$w; $sum+=$w*$w; }
  $docVec[$rid]=$vec; $norms[$rid]=sqrt($sum);
}

/* user vector (CBF) */
$prefTermsTok=[]; foreach($prefTerms as $t) $prefTermsTok=array_merge($prefTermsTok, tokenize($t));
if($userId>0){
  $st=$pdo->prepare("SELECT restaurant_id FROM tb_review WHERE user_id=? AND rating>=4");
  $st->execute([$userId]);
  foreach($st->fetchAll(PDO::FETCH_COLUMN) as $rid){ $rid=(int)$rid; if(isset($docTxt[$rid])) $prefTermsTok=array_merge($prefTermsTok, tokenize($docTxt[$rid])); }
}
if(!$prefTermsTok){ arsort($df); $prefTermsTok=array_slice(array_keys($df),0,25); }
$tfU=[]; $lenU=count($prefTermsTok) ?: 1; foreach($prefTermsTok as $t) $tfU[$t]=($tfU[$t]??0)+1;
$uVec=[]; $uSum=0.0; foreach($tfU as $t=>$cnt){ if(!isset($idf[$t])) continue; $w=($cnt/$lenU)*$idf[$t]; $uVec[$t]=$w; $uSum+=$w*$w; }
$uNorm=sqrt($uSum) ?: 1.0;

$cosine=function(array $a,float $an,array $b,float $bn): float{
  if($an==0.0||$bn==0.0) return 0.0; $small=(count($a)<count($b))?$a:$b; $big=(count($a)<count($b))?$b:$a; $sum=0.0;
  foreach($small as $t=>$wa) if(isset($big[$t])) $sum+=$wa*$big[$t]; return clamp01($sum/($an*$bn));
};

/* =================== Sentiment with time decay =================== */
function months_diff(DateTime $now, string $ts): float {
  $t = DateTime::createFromFormat('Y-m-d H:i:s', $ts, new DateTimeZone('Asia/Bangkok'));
  if (!$t) $t = new DateTime($ts ?: 'now', new DateTimeZone('Asia/Bangkok'));
  $diff = max(0.0, ($now->getTimestamp() - $t->getTimestamp()) / (30*24*3600));
  return $diff;
}
$posList = ['ดี','อร่อย','เยี่ยม','ประทับใจ','ยอดเยี่ยม','สุดยอด','ฟิน','เริ่ด','สด','สะอาด','เข้มข้น','กลมกล่อม',
            'amazing','awesome','excellent','fantastic','great','good','love','tasty','delicious','perfect','wonderful','nice','best'];
$negList = ['แย่','ไม่อร่อย','แย่มาก','ผิดหวัง','ห่วย','เหม็น','ไหม้','ดิบ','แฉะ','เค็ม','จืด','เย็น','ช้า','แพง',
            'awful','bad','terrible','horrible','disgusting','hate','worst','slow','cold','overpriced','stale','dirty'];
$POS = array_fill_keys($posList, true);
$NEG = array_fill_keys($negList, true);

$sentimentScore=function(array $reviewRows, DateTime $now) use ($POS,$NEG): float{
  if (empty($reviewRows)) return 0.5;
  $lambda = log(2)/6.0; // per month half-life
  $pos=0.0; $neg=0.0;
  foreach($reviewRows as $rv){
    $txt = (string)($rv['comment'] ?? '');
    if ($txt==='') continue;
    $w = exp(-$lambda * months_diff($now, (string)($rv['created_at'] ?? 'now')));
    foreach (tokenize($txt) as $t) {
      if (isset($POS[$t])) $pos += $w;
      elseif (isset($NEG[$t])) $neg += $w;
    }
  }
  if ($pos+$neg<=0.0) return 0.5;
  $raw = ($pos - $neg) / ($pos + $neg);
  return clamp01(0.5 + 0.5*$raw);
};

/* =================== Collaborative Filtering (IB-CF & UB-CF) =================== */
$ibcfByRid = array_fill_keys($candIds, 0.0);
$ubcfByRid = array_fill_keys($candIds, 0.0);

$myLikedRids = array_keys($likedRidSet);
if ($userId>0 && $myLikedRids) {
  $needIds = array_values(array_unique(array_merge($candIds, $myLikedRids)));
  $inNeed = implode(',', array_fill(0, count($needIds), '?'));

  $usersByRid = [];
  $ridsByUser = [];
  $bookByRidUser = [];

  try {
    $st = $pdo->prepare("SELECT restaurant_id, user_id FROM tb_bookmark WHERE restaurant_id IN ($inNeed)");
    $st->execute($needIds);
    foreach ($st->fetchAll() as $row) {
      $rid=(int)$row['restaurant_id']; $uid=(int)$row['user_id'];
      $usersByRid[$rid][$uid]=true; $ridsByUser[$uid][$rid]=true; $bookByRidUser[$rid][$uid]=true;
    }
    $st = $pdo->prepare("SELECT restaurant_id, user_id FROM tb_review WHERE rating>=4 AND restaurant_id IN ($inNeed)");
    $st->execute($needIds);
    foreach ($st->fetchAll() as $row) {
      $rid=(int)$row['restaurant_id']; $uid=(int)$row['user_id'];
      $usersByRid[$rid][$uid]=true; $ridsByUser[$uid][$rid]=true;
    }
  } catch (Throwable $e) { /* noop */ }

  foreach ($candIds as $rid) {
    $Uc = isset($usersByRid[$rid]) ? array_keys($usersByRid[$rid]) : [];
    $nc = count($Uc);
    if ($nc===0) { $ibcfByRid[$rid]=0.0; continue; }
    $best = 0.0;
    foreach ($myLikedRids as $lrid) {
      if ($lrid===$rid) { $best = max($best, 1.0); continue; }
      $Ul = isset($usersByRid[$lrid]) ? array_keys($usersByRid[$lrid]) : [];
      $nl = count($Ul);
      if ($nl===0) continue;
      $inter = array_intersect($Uc, $Ul);
      $sim = (count($inter) > 0) ? (count($inter) / sqrt($nc*$nl)) : 0.0;
      if ($sim > $best) $best = $sim;
    }
    $ibcfByRid[$rid] = clamp01($best);
  }

  $mySet = array_fill_keys($myLikedRids, true);
  $candUsers = [];
  foreach ($myLikedRids as $lrid) {
    if (!empty($usersByRid[$lrid])) foreach (array_keys($usersByRid[$lrid]) as $uid) {
      if ($uid !== $userId) $candUsers[$uid]=true;
    }
  }
  $simUsers = [];
  foreach (array_keys($candUsers) as $uid) {
    $their = isset($ridsByUser[$uid]) ? array_keys($ridsByUser[$uid]) : [];
    if (!$their) continue;
    $inter = 0;
    foreach ($their as $rid) if (isset($mySet[$rid])) $inter++;
    $uni = count($mySet) + count($their) - $inter;
    if ($uni<=0) continue;
    $sim = $inter / $uni;
    if ($sim > 0.05) $simUsers[$uid] = $sim;
  }
  if ($simUsers) {
    arsort($simUsers);
    $simUsers = array_slice($simUsers, 0, 50, true);

    foreach ($candIds as $rid) {
      $num=0.0; $den=0.0;
      foreach ($simUsers as $uid=>$sim) {
        $rNorm = null;
        if (isset($ratingByRidUser[$rid][$uid])) {
          $rNorm = clamp01(((float)$ratingByRidUser[$rid][$uid]) / 5.0);
        } elseif (isset($bookByRidUser[$rid][$uid])) {
          $rNorm = 0.72;
        }
        if ($rNorm!==null) { $num += $sim*$rNorm; $den += $sim; }
      }
      $ubcfByRid[$rid] = ($den>0.0) ? clamp01($num/$den) : 0.0;
    }
  }
}

/* =================== Scoring =================== */
$totalLikedCats = array_sum($likedCatCount) ?: 0;
$now=new DateTime('now', new DateTimeZone('Asia/Bangkok'));
$out=[];

foreach($rsById as $rid=>$row){
  /* ----- ร้านใหม่คุณภาพ: check อีกชั้น (วันที่ + avg รีวิว) ----- */
  $n=(int)($reviewCount[$rid]??0);
  $s=(float)($reviewSum[$rid]??0.0);
  $avgRaw = $n>0 ? ($s / $n) : null; // ★ เฉลี่ยจากรีวิวเท่านั้น

  if ($newOnly) {
    $createdStr = (string)($row['created_at'] ?? '');
    $createdAt = $createdStr ? new DateTime($createdStr, new DateTimeZone('Asia/Bangkok')) : null;
    $days = $createdAt ? (($now->getTimestamp() - $createdAt->getTimestamp()) / 86400.0) : INF;

    $passes = ($days <= 30.0) && ( $avgRaw === null || $avgRaw >= 4.0 );
    if (!$passes) { continue; }
  }

  $name  = (string)($row['name'] ?? '');
  $catId = (int)   ($row['category_id'] ?? 0);

  $cos=$cosine($docVec[$rid]??[], $norms[$rid]??1.0, $uVec, $uNorm);

  // ★ ratingNorm ใช้เฉพาะค่าเฉลี่ยจากรีวิว; ถ้าไม่มีรีวิวให้เป็นกลาง (0.5) และไม่แสดงคะแนน
  $ratingNorm = $avgRaw !== null ? clamp01($avgRaw/5.0) : 0.5;

  $sent=$sentimentScore($reviewByRid[$rid] ?? [], $now);

  $bmCnt=(int)($bm[$rid]??0); $revCnt=(int)($reviewCount[$rid]??0);
  $maxBmLocal = max(1, $maxBm); $maxRevCntLocal = max(1, $maxRevCnt);
  $popNorm=clamp01(0.6*log1p_norm($bmCnt, $maxBmLocal) + 0.4*log1p_norm($revCnt, $maxRevCntLocal));

  $dist=null; $prox=0.0;
  if($lat!==null && $lng!==null && $row['latitude']!==null && $row['longitude']!==null){
    $dist=haversine_km($lat,$lng,(float)$row['latitude'],(float)$row['longitude']);
    $prox=exp_decay($dist, $proxScale);
  }

  // budget
  $priceFit=1.0;
  $avgPrice = isset($row['avg_price']) ? (float)$row['avg_price'] : null;
  $bMin=$prefs['budget']['min']; $bMax=$prefs['budget']['max'];
  if ($avgPrice !== null && ($bMin !== null || $bMax !== null)) {
    if ($bMin !== null && $avgPrice < $bMin) {
      $diff=$bMin-$avgPrice; $span=max(10.0, ($bMax??$bMin)-($bMin??$bMax??0)); $priceFit=clamp01(1.0 - $diff/(2*$span));
    } elseif ($bMax !== null && $avgPrice > $bMax) {
      $diff=$avgPrice-$bMax; $span=max(10.0, ($bMax??$bMin)-($bMin??0)); $priceFit=clamp01(1.0 - $diff/(2*$span));
    }
  }

  $openNow = is_open_now($row['opening_hour'] ?? null, $now) ? 1.0 : 0.0;

  // cuisine/category similarity
  $cuisineSim = 0.0;
  $seedCatIdLoc = $seedCatId;
  if ($seedRid > 0 && $seedCatIdLoc > 0) {
    if ($catId === $seedCatIdLoc) $cuisineSim = 1.0;
  } elseif ($totalLikedCats > 0 && $catId > 0) {
    $cuisineSim = clamp01( ($likedCatCount[$catId] ?? 0) / $totalLikedCats );
    if ($cuisineSim > 0.0) {
      $maxFreq = max($likedCatCount);
      if (($likedCatCount[$catId] ?? 0) === $maxFreq) { $cuisineSim = clamp01($cuisineSim + 0.15); }
    }
  }

  $proxW = ($lat!==null && $lng!==null) ? $wProx : 0.0;
  $ibcfW = ($userId>0 && $myLikedRids) ? $wIBCF : 0.0;
  $ubcfW = ($userId>0 && $myLikedRids) ? $wUBCF : 0.0;

  $sumW  = $wContent + $wRating + $wSent + $proxW + $wPop + $wOpen + $wCuisine + $ibcfW + $ubcfW + $wExplore;
  if ($sumW <= 0.0) { $sumW = 1.0; }
  $cW=$wContent/$sumW; $rW=$wRating/$sumW; $sW=$wSent/$sumW; $pW=$proxW/$sumW; $popW=$wPop/$sumW; $oW=$wOpen/$sumW; $cuW=$wCuisine/$sumW; $iW=$ibcfW/$sumW; $uW=$ubcfW/$sumW; $eW=$wExplore/$sumW;

  // exploration
  $explore = ($nonce !== '') ? rand01_from_key($userId.'|'.$rid.'|'.$nonce)
                             : rand01_from_key($userId.'|'.$rid.'|'.(int)floor($now->getTimestamp()/600));

  $penalty = 0.0;
  if (isset($bookmarkSet[$rid])) $penalty += 0.05;
  if (isset($recentSeen[$rid]))  $penalty += 0.08;

  $ibcf = $ibcfByRid[$rid] ?? 0.0;
  $ubcf = $ubcfByRid[$rid] ?? 0.0;

  $score = (
            $cW*$cos + $rW*$ratingNorm + $sW*$sent + $pW*$prox +
            $popW*$popNorm + $oW*$openNow + $cuW*$cuisineSim +
            $iW*$ibcf + $uW*$ubcf + $eW*$explore
           ) * $priceFit - $penalty;

  // menu highlight
  $foodName='';$foodDesc='';$foodImg='';
  if(!empty($menuByRid[$rid])){
    $m0=$menuByRid[$rid][0];
    $foodName=(string)($m0['name']??'');
    $foodDesc=(string)($m0['description']??'');
    $foodImg=(string)($m0['image_url']??'');
    if (is_placeholder_img($foodImg)) $foodImg='';
  }

  $reasons=[];
  if($dist!==null)$reasons[]="ใกล้คุณ ~".round($dist,1)." กม.";
  if($avgRaw !== null && $avgRaw>=4.25)$reasons[]="เรตติ้งดี (≈".round($avgRaw,1)."/5)";
  if($cos>=0.25)$reasons[]="ตรงกับรสนิยม/คีย์เวิร์ดของคุณ";
  if($ibcf>=0.25)$reasons[]="ลูกค้าที่ชอบร้านเดียวกับคุณ มักชอบร้านนี้";
  if($ubcf>=0.25)$reasons[]="ผู้ใช้ที่รสนิยมคล้ายคุณให้คะแนนดี";
  if($priceFit>=0.95 && ($bMin!==null || $bMax!==null))$reasons[]="อยู่ในงบของคุณ";
  if($openNow>=0.5)$reasons[]="เปิดอยู่ตอนนี้";
  if($cuisineSim>=0.20){
    $cNm = $catNameById[$catId] ?? '';
    if ($seedRid>0 && $seedCatName!=='') $reasons[] = $cNm!=='' ? "สไตล์เดียวกับร้านที่คุณเลือก ($cNm)" : "สไตล์เดียวกับร้านที่คุณเลือก";
    else $reasons[] = $cNm!=='' ? "ใกล้เคียงประเภทอาหารที่คุณชอบ ($cNm)" : "ใกล้เคียงประเภทอาหารที่คุณชอบ";
  }

  $out[]=[
    'restaurant_id'=>$rid, 'id'=>$rid,
    'name'=>$name, 'display_name'=>$name ?: ($foodName ?: 'ไม่ระบุชื่อร้าน'),
    'category_id'=>$catId,
    'address'=>(string)($row['address']??''), 'avg_price'=>isset($row['avg_price'])?(float)$row['avg_price']:null,
    'rating'=>($avgRaw !== null ? round($avgRaw,2) : null), // ★ แสดงเฉพาะค่าจากรีวิว
    'opening_hour'=>(string)($row['opening_hour']??''), 'phone'=>(string)$row['phone']??'',
    'latitude'=>$row['latitude']!==null?(float)$row['latitude']:null, 'longitude'=>$row['longitude']!==null?(float)$row['longitude']:null,
    'image_url'=>(string)($row['image_url']??''),
    'bookmark_count'=>$bmCnt, 'review_count'=>$revCnt, 'popularity'=>round($popNorm,4),
    'created_at'=>(string)($row['created_at']??''),
    'food_name'=>$foodName, 'food_description'=>$foodDesc, 'food_image_url'=>$foodImg,
    'min_price'=>$minPriceByRid[$rid] ?? null, 'min_price_item'=>$minItemByRid[$rid] ?? '',
    'distance_km'=>$dist!==null?round($dist,3):null,
    'cf_item'=>round($ibcf,4), 'cf_user'=>round($ubcf,4),
    'score'=>round($score,6),
    'reason'=>implode(' · ', $reasons),
  ];
}

/* =================== Sort + Diversity =================== */
usort($out, function($a,$b){
  if ($a['score']===$b['score']) {
    $ra = $a['rating'] ?? -1; $rb = $b['rating'] ?? -1; // จัดลำดับรองตามเรตติ้งจากรีวิว (ไม่มีรีวิว = -1)
    $dr=($rb <=> $ra); if($dr!==0) return $dr;
    return ($b['restaurant_id'] <=> $a['restaurant_id']);
  }
  return ($b['score'] <=> $a['score']);
});

$maxPerCat = max(1, (int)ceil($limit/3));
$catUsed = [];
$final = [];
foreach ($out as $row) {
  $cid = (int)($row['category_id'] ?? 0);
  if (($catUsed[$cid] ?? 0) < $maxPerCat) {
    $final[] = $row; $catUsed[$cid] = ($catUsed[$cid] ?? 0) + 1;
    if (count($final) >= $limit) break;
  }
}
if (count($final) < $limit) {
  foreach ($out as $row) { if (count($final) >= $limit) break; $final[] = $row; }
}

/* =================== Fallback if empty =================== */
if (empty($final)) { output_popular_fallback($pdo, $limit, $lat, $lng, $newOnly); }

/* =================== Output =================== */
echo json_encode($final, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
exit;
/* =================== End of main flow =================== */
