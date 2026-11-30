<?php

namespace App\Services\Employer;

use App\Mail\EmployerLink;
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

    /** Hours a portal session token lives (config services.employer.token_hours). */
    public static function tokenHours(): int
    {
        return max(1, (int) config('services.employer.token_hours', 12));
    }

    /** Base URL of the employer portal, used in e-mails. */
    public static function portalUrl(string $path = ''): string
    {
        return rtrim((string) config('services.employer.url', 'https://employer.importer168.com'), '/') . ($path !== '' ? '/' . ltrim($path, '/') : '');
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
