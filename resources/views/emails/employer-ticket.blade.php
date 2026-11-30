<!DOCTYPE html>
<html lang="th">
<head><meta charset="utf-8"></head>
<body style="font-family: 'Noto Sans Thai', Arial, sans-serif; color: #1f2937; line-height: 1.6; max-width: 600px;">
    <p style="color: #6b7280; font-size: 13px; margin-bottom: 4px;">{{ $ticket->number }} · {{ $ticket->categoryLabel() }} · {{ optional($ticket->company)->company_name }}</p>
    <h2 style="margin: 0 0 12px; font-size: 20px; color: #0b6f65;">{{ $event }}</h2>
    <p style="margin: 0 0 6px;"><b>เรื่อง:</b> {{ $ticket->subject }}</p>
    @if ($ticket->labourList())
        <p style="margin: 0 0 6px;"><b>แรงงาน:</b> {{ collect($ticket->labourList())->map(fn ($l) => $l['full_name'] . ' (' . $l['passport_number'] . ')')->implode(', ') }}</p>
    @endif
    <p style="margin: 0 0 14px;"><b>สถานะ:</b> {{ $toEmployer ? (\App\Models\company\EmployerTicket::STATUSES[$ticket->status]['employer'] ?? $ticket->status) : $ticket->statusLabel() }}</p>
    @if ($message)
        <div style="border-left: 4px solid #0b6f65; background: #f3f7f6; padding: 10px 14px; margin: 0 0 16px; white-space: pre-wrap;">{{ $message->body }}</div>
        @if ($message->files->isNotEmpty())
            <p style="font-size: 13px; color: #6b7280;">ไฟล์แนบ: {{ $message->files->pluck('original_name')->implode(', ') }}</p>
        @endif
        <p style="font-size: 13px; color: #6b7280;">โดย {{ $message->authorName() }} · {{ $message->created_at->format('d/m/Y H:i') }}</p>
    @endif
    @if ($toEmployer && in_array($ticket->status, ['waiting', 'resolved'], true) && \App\Services\Employer\EmployerTickets::autoCloseHours() > 0)
        <p style="color: #b45309; font-size: 14px;">หากไม่มีการตอบกลับภายใน {{ \App\Services\Employer\EmployerTickets::autoCloseHours() }} ชั่วโมง ระบบจะปิดเรื่องนี้อัตโนมัติ (แจ้งเรื่องใหม่ได้ทุกเมื่อ)</p>
    @endif
    <p><a href="{{ $url }}" style="display: inline-block; background: #0b6f65; color: #fff; padding: 10px 18px; border-radius: 8px; text-decoration: none;">เปิดเรื่องนี้</a></p>
    <p style="color: #6b7280; font-size: 13px;">The Importer 168 Co., Ltd. · อีเมลนี้ส่งอัตโนมัติ กรุณาตอบกลับในระบบแทนการตอบอีเมล</p>
</body>
</html>
