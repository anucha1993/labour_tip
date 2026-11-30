<?php

namespace App\Models\company;

use Illuminate\Database\Eloquent\Model;

/** One-time link mailed to an employer: invite (set the first password) or password reset. */
class CompanyUserLink extends Model
{
    public const INVITE = 'invite';
    public const RESET = 'reset';
    public const OTP = 'otp';

    protected $table = 'company_user_links';

    public $timestamps = false;

    protected $fillable = ['company_user_id', 'purpose', 'token', 'code', 'attempts', 'expires_at', 'used_at', 'created_at'];

    protected $casts = ['expires_at' => 'datetime', 'used_at' => 'datetime', 'created_at' => 'datetime'];

    public function user()
    {
        return $this->belongsTo(CompanyUser::class, 'company_user_id');
    }

    public function isUsable(): bool
    {
        return $this->used_at === null && $this->expires_at->isFuture();
    }
}
