<?php

namespace App\Models\company;

use App\Models\labour\LabourModel;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

/** A ticket an employer raised on the employer portal (one thread of messages + attachments). */
class EmployerTicket extends Model
{
    public const CATEGORIES = [
        'data_fix' => ['label' => 'ขอแก้ไขข้อมูลแรงงาน', 'icon' => 'mdi-account-edit', 'hint' => 'เช่น ชื่อ วันเกิด วันเริ่มงาน เลขพาสปอร์ต ใบอนุญาตทำงาน'],
        'data_wrong' => ['label' => 'แจ้งข้อมูลผิด / ไม่ตรง', 'icon' => 'mdi-alert-circle', 'hint' => 'ข้อมูลหรือวันหมดอายุในระบบไม่ตรงกับเอกสารจริง'],
        'document' => ['label' => 'เอกสาร / ไฟล์', 'icon' => 'mdi-file-document', 'hint' => 'ไฟล์หาย เปิดไม่ได้ ขอเพิ่มเอกสาร ขอสำเนา'],
        'usage' => ['label' => 'ปัญหาการใช้งานระบบ', 'icon' => 'mdi-laptop', 'hint' => 'เข้าใช้ไม่ได้ หน้าแสดงผิด ออกรายงานไม่ได้'],
        'other' => ['label' => 'อื่น ๆ', 'icon' => 'mdi-comment-text', 'hint' => 'สอบถาม ขอคำแนะนำ หรือเรื่องอื่น'],
    ];

    public const PRIORITIES = ['low' => 'ต่ำ', 'normal' => 'ปกติ', 'high' => 'ด่วน'];

    public const STATUSES = [
        'open' => ['label' => 'ใหม่', 'color' => 'danger', 'employer' => 'รอเจ้าหน้าที่'],
        'in_progress' => ['label' => 'กำลังดำเนินการ', 'color' => 'primary', 'employer' => 'กำลังดำเนินการ'],
        'waiting' => ['label' => 'รอนายจ้างตอบ', 'color' => 'warning', 'employer' => 'รอคุณตอบ'],
        'resolved' => ['label' => 'แก้ไขแล้ว', 'color' => 'success', 'employer' => 'แก้ไขแล้ว'],
        'closed' => ['label' => 'ปิดเรื่อง', 'color' => 'secondary', 'employer' => 'ปิดเรื่องแล้ว'],
    ];

    /** Statuses still needing work from staff. */
    public const ACTIVE = ['open', 'in_progress', 'waiting'];

    protected $table = 'employer_tickets';

    protected $fillable = ['number', 'company_id', 'company_user_id', 'user_id', 'labour_id', 'category', 'priority', 'subject', 'status', 'assigned_to', 'last_reply_by', 'last_message_at', 'staff_unread', 'employer_unread', 'resolved_at', 'closed_at'];

    protected $casts = ['staff_unread' => 'bool', 'employer_unread' => 'bool', 'last_message_at' => 'datetime', 'resolved_at' => 'datetime', 'closed_at' => 'datetime'];

    private static ?bool $tableReady = null;

    public static function tableReady(): bool
    {
        if (self::$tableReady === null) {
            try {
                self::$tableReady = Schema::hasTable('employer_tickets');
            } catch (\Throwable $e) {
                self::$tableReady = false;
            }
        }

        return self::$tableReady;
    }

    public static function forgetTableReady(): void
    {
        self::$tableReady = null;
    }

    public function company()
    {
        return $this->belongsTo(CompanyModel::class, 'company_id', 'company_id');
    }

    public function employer()
    {
        return $this->belongsTo(CompanyUser::class, 'company_user_id');
    }

    public function staffOpener()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function assignee()
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function labour()
    {
        return $this->belongsTo(LabourModel::class, 'labour_id', 'labour_id');
    }

    /** All workers the ticket is about (labour_id = the first of them). */
    public function labours()
    {
        return $this->belongsToMany(LabourModel::class, 'employer_ticket_labours', 'ticket_id', 'labour_id', 'id', 'labour_id')->orderBy('labour_fullname');
    }

    /** @return array<int, array{id:int, full_name:string, passport_number:string}> */
    public function labourList(): array
    {
        $rows = $this->relationLoaded('labours') || $this->exists ? $this->labours : collect();
        if ($rows->isEmpty() && $this->labour) {
            $rows = collect([$this->labour]);
        }

        return $rows->map(fn ($l) => ['id' => (int) $l->labour_id, 'full_name' => trim((string) $l->labour_fullname), 'passport_number' => (string) $l->labour_passport_number])->values()->all();
    }

    public function messages()
    {
        return $this->hasMany(EmployerTicketMessage::class, 'ticket_id')->orderBy('id');
    }

    public function files()
    {
        return $this->hasMany(EmployerTicketFile::class, 'ticket_id');
    }

    public function categoryLabel(): string
    {
        return self::CATEGORIES[$this->category]['label'] ?? $this->category;
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status]['label'] ?? $this->status;
    }

    public function statusColor(): string
    {
        return self::STATUSES[$this->status]['color'] ?? 'secondary';
    }

    public function priorityLabel(): string
    {
        return self::PRIORITIES[$this->priority] ?? $this->priority;
    }

    public function isActive(): bool
    {
        return in_array($this->status, self::ACTIVE, true);
    }

    /** Who opened it, for lists. */
    public function openerName(): string
    {
        if ($this->user_id) {
            return (optional($this->staffOpener)->name ?: 'เจ้าหน้าที่') . ' (เจ้าหน้าที่)';
        }

        return optional($this->employer)->name ?: 'บัญชีที่ถูกลบ';
    }

    /** Ticket number T<yy><mm>-<id padded>, assigned right after insert. */
    public static function makeNumber(int $id): string
    {
        return 'T' . now()->format('ym') . '-' . str_pad((string) $id, 4, '0', STR_PAD_LEFT);
    }
}
