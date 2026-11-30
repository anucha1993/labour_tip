<?php

namespace App\Models\company;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/** One entry of a ticket thread: an employer message, a staff reply, a staff-only note or a status change. */
class EmployerTicketMessage extends Model
{
    public const KINDS = ['message' => 'ข้อความ', 'note' => 'บันทึกภายใน', 'status' => 'เปลี่ยนสถานะ'];

    protected $table = 'employer_ticket_messages';

    public $timestamps = false;

    protected $fillable = ['ticket_id', 'company_user_id', 'user_id', 'kind', 'body', 'created_at'];

    protected $casts = ['created_at' => 'datetime'];

    public function ticket()
    {
        return $this->belongsTo(EmployerTicket::class, 'ticket_id');
    }

    public function employer()
    {
        return $this->belongsTo(CompanyUser::class, 'company_user_id');
    }

    public function staff()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function files()
    {
        return $this->hasMany(EmployerTicketFile::class, 'message_id');
    }

    public function isStaff(): bool
    {
        return $this->user_id !== null;
    }

    public function isInternal(): bool
    {
        return $this->kind === 'note';
    }

    public function authorName(): string
    {
        if ($this->isStaff()) {
            return optional($this->staff)->name ?: 'เจ้าหน้าที่';
        }
        if ($this->company_user_id === null) {
            return 'ระบบ';
        }

        return optional($this->employer)->name ?: 'บัญชีที่ถูกลบ';
    }
}
