<?php

namespace App\Models\company;

use Illuminate\Database\Eloquent\Model;

/** Bearer token of one employer-portal session (hash stored, plain value only ever sent once). */
class EmployerToken extends Model
{
    protected $table = 'employer_tokens';

    public $timestamps = false;

    protected $fillable = ['company_user_id', 'user_id', 'company_id', 'token', 'ip', 'user_agent', 'expires_at', 'last_used_at', 'created_at'];

    protected $casts = ['expires_at' => 'datetime', 'last_used_at' => 'datetime', 'created_at' => 'datetime'];

    public function user()
    {
        return $this->belongsTo(CompanyUser::class, 'company_user_id');
    }

    /** Admin user behind a staff-view token. */
    public function staffUser()
    {
        return $this->belongsTo(\App\Models\User::class, 'user_id');
    }

    public function isStaff(): bool
    {
        return $this->user_id !== null;
    }

    public static function hash(string $plain): string
    {
        return hash('sha256', $plain);
    }

    public function isExpired(): bool
    {
        return $this->expires_at->isPast();
    }
}
