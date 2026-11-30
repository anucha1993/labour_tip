<?php

namespace App\Models\company;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

/**
 * An employer's login for the employer portal. Belongs to exactly one company (phase 1).
 * Created and managed only from the admin system; the portal can merely log in and change its own password.
 */
class CompanyUser extends Model
{
    public const ROLES = ['owner' => 'เจ้าของ / ผู้จัดการ', 'staff' => 'เจ้าหน้าที่'];

    protected $table = 'company_users';

    protected $fillable = ['company_id', 'name', 'email', 'password', 'role', 'status', 'locale', 'invited_by', 'two_factor', 'two_factor_required'];

    protected $hidden = ['password'];

    protected $casts = [
        'two_factor' => 'boolean',
        'two_factor_required' => 'boolean',
        'locked_until' => 'datetime',
        'last_login_at' => 'datetime',
        'password_set_at' => 'datetime',
    ];

    private static ?bool $ready = null;

    public static function tableReady(): bool
    {
        if (self::$ready === null) {
            try {
                self::$ready = Schema::hasTable('company_users') && Schema::hasTable('employer_tokens');
            } catch (\Throwable $e) {
                self::$ready = false;
            }
        }

        return self::$ready;
    }

    public static function forgetTableReady(): void
    {
        self::$ready = null;
    }

    public function company()
    {
        return $this->belongsTo(CompanyModel::class, 'company_id', 'company_id');
    }

    public function tokens()
    {
        return $this->hasMany(EmployerToken::class, 'company_user_id');
    }

    public function links()
    {
        return $this->hasMany(CompanyUserLink::class, 'company_user_id');
    }

    public function accessLogs()
    {
        return $this->hasMany(EmployerAccessLog::class, 'company_user_id');
    }

    /**
     * Transient principal for the staff view: an admin user looking at $companyId. Never saved.
     * staff_user_id / staff_type ride along as plain attributes.
     */
    public static function staffView(\App\Models\User $admin, ?int $companyId): self
    {
        $cu = new self;
        $cu->forceFill([
            'company_id' => $companyId,
            'name' => (string) $admin->name,
            'email' => (string) $admin->email,
            'role' => 'staff_view',
            'status' => 'enable',
            'locale' => 'th',
            'staff_user_id' => (int) $admin->id,
            'staff_type' => (string) $admin->type,
        ]);
        $cu->exists = false;

        return $cu;
    }

    public function isStaff(): bool
    {
        return ! empty($this->attributes['staff_user_id']);
    }

    public function isEnabled(): bool
    {
        return $this->status === 'enable';
    }

    /** 2-step login (e-mail OTP) is on when the employer chose it or the admin forces it. */
    public function needsTwoFactor(): bool
    {
        return ! $this->isStaff() && ((bool) $this->two_factor || (bool) $this->two_factor_required);
    }

    public function hasPassword(): bool
    {
        return ! empty($this->password);
    }

    public function isLocked(): bool
    {
        return $this->locked_until !== null && $this->locked_until->isFuture();
    }

    public function roleLabel(): string
    {
        if ($this->isStaff()) {
            return 'เจ้าหน้าที่ The Importer 168 (' . role_label($this->staff_type) . ')';
        }

        return self::ROLES[$this->role] ?? $this->role;
    }

    /** Public shape sent to the employer portal. */
    public function toPortal(): array
    {
        return [
            'id' => (int) $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'role' => $this->role,
            'role_label' => $this->roleLabel(),
            'is_staff' => $this->isStaff(),
            'two_factor' => (bool) $this->two_factor,
            'two_factor_required' => (bool) $this->two_factor_required,
            'locale' => $this->locale ?: 'th',
            'last_login_at' => optional($this->last_login_at)->toIso8601String(),
        ];
    }
}
