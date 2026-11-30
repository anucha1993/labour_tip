<?php

namespace App\Services\Employer;

use App\Mail\EmployerLink;
use App\Mail\EmployerOtp;
use App\Models\company\CompanyModel;
use App\Models\company\CompanyUser;
use App\Models\company\CompanyUserLink;
use App\Models\company\EmployerAccessLog;
use App\Models\company\EmployerToken;
use App\Models\DocumentShare;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Everything about employer accounts: invite (mail a set-password link), password reset, login with a
 * bearer token for the employer portal, lock-out after repeated failures. Accounts belong to the admin
 * system; the portal only calls these through /api/portal/employer.
 */
class EmployerAccounts
{
    public const INVITE_HOURS = 72;
    public const RESET_HOURS = 2;
    public const MAX_FAILED = 5;
    public const LOCK_MINUTES = 15;
    public const OTP_MINUTES = 10;
    public const OTP_MAX_ATTEMPTS = 5;

    /** Hours a portal session token lives (config services.employer.token_hours). */
    public static function tokenHours(): int
    {
        return max(1, (int) config('services.employer.token_hours', 12));
    }

    /** Base URL of the employer portal, used in e-mails. */
    public static function portalUrl(string $path = ''): string
    {
        return rtrim((string) config('services.employer.url', 'https://customer.importer168.com'), '/') . ($path !== '' ? '/' . ltrim($path, '/') : '');
    }

    public static function mailReady(): bool
    {
        return DocumentShare::mailReady();
    }

    // ------------------------------------------------------------------ admin side

    /**
     * Create the account and mail the invite. Returns [user, plainLink|null]: the link is returned so the
     * admin page can show it when mail is not configured.
     */
    public function invite(CompanyModel $company, string $name, string $email, string $role, string $invitedBy): array
    {
        $user = CompanyUser::create([
            'company_id' => $company->company_id,
            'name' => trim($name),
            'email' => strtolower(trim($email)),
            'role' => in_array($role, array_keys(CompanyUser::ROLES), true) ? $role : 'staff',
            'status' => 'enable',
            'invited_by' => $invitedBy,
        ]);

        return [$user, $this->sendLink($user, CompanyUserLink::INVITE)];
    }

    /** New invite (no password yet) or reset link (password already set). Returns the plain link, null when mailed. */
    public function resend(CompanyUser $user): ?string
    {
        return $this->sendLink($user, $user->hasPassword() ? CompanyUserLink::RESET : CompanyUserLink::INVITE);
    }

    /** Disable: also kills every live portal session. */
    public function setStatus(CompanyUser $user, string $status): void
    {
        $user->status = $status === 'disable' ? 'disable' : 'enable';
        $user->save();
        if ($user->status === 'disable') {
            $user->tokens()->delete();
        }
    }

    // ------------------------------------------------------------------ portal side

    /** Set the password from an invite / reset link. Returns the user, or null when the link is bad. */
    public function setPasswordByLink(string $plainToken, string $password): ?CompanyUser
    {
        $link = CompanyUserLink::where('token', EmployerToken::hash($plainToken))->first();
        if (! $link || ! $link->isUsable() || ! $link->user) {
            return null;
        }
        $user = $link->user;
        $user->password = Hash::make($password);
        $user->password_set_at = now();
        $user->failed_logins = 0;
        $user->locked_until = null;
        $user->save();
        $link->used_at = now();
        $link->save();
        // a reset link logs every other session out
        $user->tokens()->delete();
        EmployerAccessLog::record($user, 'password', null, $link->purpose === CompanyUserLink::INVITE ? 'ตั้งรหัสผ่านครั้งแรก' : 'ตั้งรหัสผ่านใหม่จากลิงก์');

        return $user;
    }

    /** "Forgot password": always silent (no account enumeration). */
    public function requestReset(string $email): void
    {
        $user = CompanyUser::where('email', strtolower(trim($email)))->where('status', 'enable')->first();
        if ($user && $user->hasPassword()) {
            $this->sendLink($user, CompanyUserLink::RESET);
        }
    }

    /**
     * Login: returns ['token' => plain, 'user' => CompanyUser, 'expires_at' => Carbon] or throws with a code:
     * invalid_credentials | account_disabled | account_locked | password_not_set
     */
    public function login(string $email, string $password, ?string $ip, ?string $userAgent): array
    {
        $user = CompanyUser::where('email', strtolower(trim($email)))->first();
        if (! $user) {
            throw new EmployerAuthException('invalid_credentials');
        }
        if (! $user->isEnabled()) {
            throw new EmployerAuthException('account_disabled');
        }
        if ($user->isLocked()) {
            throw new EmployerAuthException('account_locked');
        }
        if (! $user->hasPassword()) {
            throw new EmployerAuthException('password_not_set');
        }
        if (! Hash::check($password, $user->password)) {
            $user->failed_logins = (int) $user->failed_logins + 1;
            if ($user->failed_logins >= self::MAX_FAILED) {
                $user->locked_until = now()->addMinutes(self::LOCK_MINUTES);
                $user->failed_logins = 0;
            }
            $user->save();
            throw new EmployerAuthException($user->locked_until && $user->locked_until->isFuture() ? 'account_locked' : 'invalid_credentials');
        }

        $user->failed_logins = 0;
        $user->locked_until = null;
        $user->save();

        if ($user->needsTwoFactor()) {
            return ['two_factor' => true, 'user' => $user] + $this->issueOtp($user);
        }

        return $this->issueToken($user, $ip, $userAgent);
    }

    /** Second step: the e-mailed code. Returns the same shape as a normal login, or throws otp_invalid | otp_expired | account_locked. */
    public function verifyOtp(string $challenge, string $code, ?string $ip, ?string $userAgent): array
    {
        $link = CompanyUserLink::where('purpose', CompanyUserLink::OTP)->where('token', EmployerToken::hash($challenge))->first();
        if (! $link || $link->used_at !== null || ! $link->user || ! $link->user->isEnabled()) {
            throw new EmployerAuthException('otp_expired');
        }
        if ($link->expires_at->isPast()) {
            $link->delete();
            throw new EmployerAuthException('otp_expired');
        }
        $code = preg_replace('/\D+/', '', $code);
        if ($code === '' || ! hash_equals((string) $link->code, EmployerToken::hash($code))) {
            $link->attempts = (int) $link->attempts + 1;
            if ($link->attempts >= self::OTP_MAX_ATTEMPTS) {
                $link->delete();
                throw new EmployerAuthException('otp_expired');
            }
            $link->save();
            throw new EmployerAuthException('otp_invalid');
        }
        $link->used_at = now();
        $link->save();

        return $this->issueToken($link->user, $ip, $userAgent);
    }

    /** Send a fresh code for an open challenge (same challenge id). */
    public function resendOtp(string $challenge): bool
    {
        $link = CompanyUserLink::where('purpose', CompanyUserLink::OTP)->where('token', EmployerToken::hash($challenge))->whereNull('used_at')->first();
        if (! $link || ! $link->user || $link->created_at && $link->created_at->gt(now()->subSeconds(45))) {
            return false; // unknown, or asked again within 45 s
        }
        $code = (string) random_int(100000, 999999);
        $link->code = EmployerToken::hash($code);
        $link->attempts = 0;
        $link->expires_at = now()->addMinutes(self::OTP_MINUTES);
        $link->created_at = now();
        $link->save();
        $this->mailOtp($link->user, $code);

        return true;
    }

    /** Employer switches 2-step login on / off (admin-forced stays on). */
    public function setTwoFactor(CompanyUser $user, bool $on, string $password): bool
    {
        if (! $user->hasPassword() || ! Hash::check($password, $user->password)) {
            return false;
        }
        $user->two_factor = $on;
        $user->save();
        EmployerAccessLog::record($user, 'two_factor', null, $on ? 'เปิดยืนยัน 2 ขั้น' : 'ปิดยืนยัน 2 ขั้น');

        return true;
    }

    private function issueOtp(CompanyUser $user): array
    {
        $user->links()->where('purpose', CompanyUserLink::OTP)->delete();
        $challenge = Str::random(48);
        $code = (string) random_int(100000, 999999);
        $expires = now()->addMinutes(self::OTP_MINUTES);
        CompanyUserLink::create([
            'company_user_id' => $user->id,
            'purpose' => CompanyUserLink::OTP,
            'token' => EmployerToken::hash($challenge),
            'code' => EmployerToken::hash($code),
            'attempts' => 0,
            'expires_at' => $expires,
            'created_at' => now(),
        ]);
        $this->mailOtp($user, $code);

        return ['challenge' => $challenge, 'expires_at' => $expires, 'email_hint' => self::maskEmail($user->email)];
    }

    private function mailOtp(CompanyUser $user, string $code): void
    {
        if (self::mailReady()) {
            Mail::to($user->email)->send(new EmployerOtp($user, $code, self::OTP_MINUTES));
        } else {
            \Illuminate\Support\Facades\Log::warning('Employer OTP (mail not configured)', ['email' => $user->email, 'code' => $code]);
        }
    }

    public static function maskEmail(string $email): string
    {
        [$u, $d] = array_pad(explode('@', $email, 2), 2, '');

        return mb_substr($u, 0, 2) . str_repeat('*', max(1, mb_strlen($u) - 2)) . '@' . $d;
    }

    private function issueToken(CompanyUser $user, ?string $ip, ?string $userAgent): array
    {
        $user->last_login_at = now();
        $user->last_login_ip = $ip;
        $user->save();

        $plain = Str::random(64);
        $expires = now()->addHours(self::tokenHours());
        EmployerToken::create([
            'company_user_id' => $user->id,
            'token' => EmployerToken::hash($plain),
            'ip' => $ip,
            'user_agent' => $userAgent !== null ? mb_substr($userAgent, 0, 255) : null,
            'expires_at' => $expires,
            'last_used_at' => now(),
            'created_at' => now(),
        ]);
        // house-keeping: drop expired tokens of this user
        $user->tokens()->where('expires_at', '<', now())->delete();
        EmployerAccessLog::record($user, 'login', null, null, $ip);

        return ['token' => $plain, 'user' => $user, 'expires_at' => $expires];
    }

    /**
     * Staff view: an admin user logs in with the admin account. Allowed for MasterAdmin and any profile
     * holding company.portal_view. No company chosen yet (token.company_id null).
     */
    public function staffLogin(string $email, string $password, ?string $ip, ?string $userAgent): array
    {
        $admin = User::where('email', strtolower(trim($email)))->first();
        if (! $admin || ! Hash::check($password, (string) $admin->password)) {
            throw new EmployerAuthException('invalid_credentials');
        }
        if (($admin->status ?? 'enable') !== 'enable') {
            throw new EmployerAuthException('account_disabled');
        }
        if (! self::canStaffView($admin)) {
            throw new EmployerAuthException('not_allowed');
        }
        $plain = Str::random(64);
        $expires = now()->addHours(self::tokenHours());
        EmployerToken::create([
            'company_user_id' => null,
            'user_id' => $admin->id,
            'company_id' => null,
            'token' => EmployerToken::hash($plain),
            'ip' => $ip,
            'user_agent' => $userAgent !== null ? mb_substr($userAgent, 0, 255) : null,
            'expires_at' => $expires,
            'last_used_at' => now(),
            'created_at' => now(),
        ]);
        EmployerToken::where('user_id', $admin->id)->where('expires_at', '<', now())->delete();

        return ['token' => $plain, 'user' => CompanyUser::staffView($admin, null), 'expires_at' => $expires];
    }

    public static function canStaffView(User $admin): bool
    {
        return $admin->type === 'MasterAdmin' || Gate::forUser($admin)->allows('company.portal_view');
    }

    /** Staff view: switch the company behind this token. */
    public function selectCompany(string $plainToken, int $companyId): ?CompanyUser
    {
        $token = EmployerToken::where('token', EmployerToken::hash($plainToken))->first();
        if (! $token || ! $token->isStaff() || ! CompanyModel::where('company_id', $companyId)->exists()) {
            return null;
        }
        $token->company_id = $companyId;
        $token->save();
        $principal = $this->authenticate($plainToken);
        if ($principal) {
            EmployerAccessLog::record($principal, 'select_company', null, (string) CompanyModel::where('company_id', $companyId)->value('company_name'), $token->ip);
        }

        return $principal;
    }

    /** Resolve a bearer token to its principal (employer account, or an admin in the staff view). */
    public function authenticate(?string $plainToken): ?CompanyUser
    {
        if (! $plainToken) {
            return null;
        }
        $token = EmployerToken::with(['user', 'staffUser'])->where('token', EmployerToken::hash($plainToken))->first();
        if (! $token || $token->isExpired()) {
            return null;
        }
        if ($token->isStaff()) {
            $admin = $token->staffUser;
            if (! $admin || ($admin->status ?? 'enable') !== 'enable' || ! self::canStaffView($admin)) {
                return null;
            }
            $principal = CompanyUser::staffView($admin, $token->company_id !== null ? (int) $token->company_id : null);
        } else {
            if (! $token->user || ! $token->user->isEnabled()) {
                return null;
            }
            $principal = $token->user;
        }
        if (! $token->last_used_at || $token->last_used_at->lt(now()->subMinutes(5))) {
            $token->last_used_at = now();
            $token->save();
        }

        return $principal;
    }

    public function logout(?string $plainToken): void
    {
        if ($plainToken) {
            EmployerToken::where('token', EmployerToken::hash($plainToken))->delete();
        }
    }

    public function changePassword(CompanyUser $user, string $current, string $new, ?string $keepToken = null): bool
    {
        if (! $user->hasPassword() || ! Hash::check($current, $user->password)) {
            return false;
        }
        $user->password = Hash::make($new);
        $user->password_set_at = now();
        $user->save();
        $q = $user->tokens();
        if ($keepToken) {
            $q->where('token', '<>', EmployerToken::hash($keepToken));
        }
        $q->delete();
        EmployerAccessLog::record($user, 'password', null, 'เปลี่ยนรหัสผ่านเอง');

        return true;
    }

    // ------------------------------------------------------------------ helpers

    /** Make a one-time link and mail it. Returns the plain URL when mail is not configured (admin shows it), else null. */
    private function sendLink(CompanyUser $user, string $purpose): ?string
    {
        // only one live link per purpose
        $user->links()->where('purpose', $purpose)->whereNull('used_at')->delete();
        $plain = Str::random(48);
        CompanyUserLink::create([
            'company_user_id' => $user->id,
            'purpose' => $purpose,
            'token' => EmployerToken::hash($plain),
            'expires_at' => now()->addHours($purpose === CompanyUserLink::INVITE ? self::INVITE_HOURS : self::RESET_HOURS),
            'created_at' => now(),
        ]);
        $url = self::portalUrl('password/set/' . $plain);

        if (! self::mailReady()) {
            return $url;
        }
        Mail::to($user->email)->send(new EmployerLink($user, $purpose, $url));

        return null;
    }
}
