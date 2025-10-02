<?php
$conn = new mysqli('localhost','root','', 'restaurant_db');
if ($conn->connect_error) { http_response_code(500); echo json_encode(['status'=>'error','message'=>$conn->connect_error]); exit; }
mysqli_set_charset($conn,'utf8mb4');
