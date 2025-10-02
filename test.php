<?php
// รหัสผ่านที่ผู้ใช้ป้อน
$password = '1234';  // ใส่รหัสผ่านที่ผู้ใช้ป้อน

// รหัสผ่านที่แฮชแล้วจากฐานข้อมูล
$hashed_password = '$2y$10$Rr7uuNthugcP40wWToUIcOiQwiWQmR13IDsMNYXUCs4VrDnEqLaZe';

// ทดสอบการตรวจสอบรหัสผ่าน
if (password_verify($password, $hashed_password)) {
    echo "Login successful";  // ถ้ารหัสผ่านถูกต้อง
} else {
    echo "Invalid credentials";  // ถ้ารหัสผ่านไม่ตรง
}
?>
