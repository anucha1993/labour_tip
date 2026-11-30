<!DOCTYPE html>
<html lang="th">
<head><meta charset="utf-8"></head>
<body style="font-family: 'Noto Sans Thai', Arial, sans-serif; color: #1f2937; line-height: 1.6; max-width: 560px;">
    <p>เรียน คุณ{{ $user->name }}</p>
    <p>รหัสยืนยันสำหรับเข้าสู่ระบบนายจ้าง The Importer 168 คือ</p>
    <p style="font-size: 30px; font-weight: 700; letter-spacing: 8px; margin: 12px 0; color: #0b6f65;">{{ $code }}</p>
    <p>รหัสนี้ใช้ได้ {{ $minutes }} นาที และใช้ได้ครั้งเดียว หากคุณไม่ได้พยายามเข้าสู่ระบบ ให้ละเว้นอีเมลฉบับนี้และเปลี่ยนรหัสผ่านโดยเร็ว</p>
    <p style="color: #6b7280; font-size: 13px;">The Importer 168 Co., Ltd. · อย่าบอกรหัสนี้กับผู้อื่น เจ้าหน้าที่จะไม่ถามรหัสนี้จากคุณ</p>
</body>
</html>
