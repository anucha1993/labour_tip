<?php

namespace App\Models\company;

use App\Models\labour\LabourModel;
use Illuminate\Database\Eloquent\Model;

/** What an employer looked at or downloaded on the employer portal (PDPA trail). */
class EmployerAccessLog extends Model
{
    public const ACTIONS = [
        'login' => 'เข้าสู่ระบบ',
        'view_worker' => 'ดูข้อมูลแรงงาน',
        'list_workers' => 'ดูรายชื่อแรงงาน',
        'download' => 'ดาวน์โหลดเอกสาร',
        'report' => 'ออกรายงาน',
        'password' => 'เปลี่ยนรหัสผ่าน',
        'select_company' => 'เลือกบริษัท (มุมมองเจ้าหน้าที่)',
        'two_factor' => 'ตั้งค่ายืนยัน 2 ขั้น',
        'profile' => 'แก้ไขโปรไฟล์',
        'ticket' => 'แจ้งเรื่อง / ตอบเรื่อง',
    ];

    protected $table = 'employer_access_logs';

    public $timestamps = false;

    protected $fillable = ['company_user_id', 'user_id', 'company_id', 'labour_id', 'action', 'detail', 'ip', 'created_at'];

    protected $casts = ['created_at' => 'datetime'];

    public function user()
    {
        return $this->belongsTo(CompanyUser::class, 'company_user_id');
    }

    public function labour()
    {
        return $this->belongsTo(LabourModel::class, 'labour_id', 'labour_id');
    }

    /** Admin user, when the row was written by the staff view. */
    public function staffUser()
    {
        return $this->belongsTo(\App\Models\User::class, 'user_id');
    }

    public function isStaff(): bool
    {
        return $this->user_id !== null;
    }

    public function actorName(): string
    {
        if ($this->isStaff()) {
            return optional($this->staffUser)->name ?: 'เจ้าหน้าที่ (บัญชีถูกลบ)';
        }

        return optional($this->user)->name ?: 'บัญชีที่ถูกลบ';
    }

    public static function record(CompanyUser $user, string $action, ?int $labourId = null, ?string $detail = null, ?string $ip = null): void
    {
        try {
            self::create([
                'company_user_id' => $user->isStaff() ? null : $user->id,
                'user_id' => $user->isStaff() ? $user->staff_user_id : null,
                'company_id' => $user->company_id,
                'labour_id' => $labourId,
                'action' => $action,
                'detail' => $detail !== null ? mb_substr($detail, 0, 190) : null,
                'ip' => $ip,
                'created_at' => now(),
            ]);
        } catch (\Throwable $e) {
            // never block the employer because the log table is missing
        }
    }

    public function actionLabel(): string
    {
        return self::ACTIONS[$this->action] ?? $this->action;
    }
}
