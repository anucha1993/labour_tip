<!DOCTYPE html>
<html lang="th">
<head><meta charset="utf-8"></head>
<body style="font-family: 'Noto Sans Thai', Arial, sans-serif; color: #1f2937; line-height: 1.6; max-width: 560px;">
    <p>เรียน คุณ{{ $user->name }}</p>
    @if ($purpose === 'invite')
        <p>The Importer 168 ได้สร้างบัญชีสำหรับ <b>{{ $company }}</b> ให้คุณเข้าดูข้อมูลแรงงานต่างด้าวของบริษัท (รายชื่อ สถานะ วันหมดอายุเอกสาร และไฟล์เอกสาร) ที่ระบบนายจ้าง</p>
        <p>กดปุ่มด้านล่างเพื่อตั้งรหัสผ่าน แล้วเข้าใช้งานด้วยอีเมล <b>{{ $user->email }}</b></p>
    @else
        <p>มีการขอตั้งรหัสผ่านใหม่สำหรับบัญชี <b>{{ $user->email }}</b> ({{ $company }}) ที่ระบบนายจ้าง</p>
        <p>กดปุ่มด้านล่างเพื่อตั้งรหัสผ่านใหม่ หากคุณไม่ได้เป็นผู้ขอ ให้ละเว้นอีเมลฉบับนี้ รหัสผ่านเดิมยังใช้ได้ตามปกติ</p>
    @endif
    <p style="margin: 20px 0;">
        <a href="{{ $url }}" style="display: inline-block; background: #2563eb; color: #fff; text-decoration: none; padding: 10px 20px; border-radius: 8px; font-weight: 600;">{{ $purpose === 'invite' ? 'ตั้งรหัสผ่านและเข้าใช้งาน' : 'ตั้งรหัสผ่านใหม่' }}</a>
    </p>
    <p style="font-size: 13px; color: #6b7280; word-break: break-all;">หรือเปิดลิงก์นี้: <a href="{{ $url }}" style="color: #2563eb;">{{ $url }}</a></p>
    <ul style="padding-left: 18px; font-size: 14px;">
        <li>ลิงก์นี้ใช้ได้ครั้งเดียวและหมดอายุใน {{ $hours }} ชั่วโมง</li>
        <li>หลังตั้งรหัสผ่านแล้ว เข้าใช้งานได้ที่ <a href="{{ $portal }}" style="color: #2563eb;">{{ $portal }}</a></li>
        <li>กรุณาอย่าส่งต่ออีเมลฉบับนี้ ข้อมูลแรงงานเป็นข้อมูลส่วนบุคคล</li>
    </ul>
    <p style="color: #6b7280; font-size: 13px;">The Importer 168 Co., Ltd.</p>
</body>
</html>
