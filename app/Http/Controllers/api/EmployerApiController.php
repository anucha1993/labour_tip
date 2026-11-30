<?php

namespace App\Http\Controllers\api;

use App\Http\Controllers\Controller;
use App\Models\company\CompanyUser;
use App\Models\company\EmployerAccessLog;
use App\Services\Employer\EmployerAccounts;
use App\Services\Employer\EmployerAuthException;
use App\Services\Employer\EmployerData;
use Illuminate\Http\Request;

/**
 * JSON API consumed by the employer portal (employer.importer168.com).
 * Every route needs X-Portal-Key (shared secret); the session routes also need X-Employer-Token
 * (bearer token issued by login, see VerifyEmployerToken).
 */
class EmployerApiController extends Controller
{
    public function __construct(private EmployerAccounts $accounts, private EmployerData $data)
    {
    }

    /** POST /api/portal/employer/login {email, password} */
    public function login(Request $request)
    {
        $in = $request->validate(['email' => ['required', 'email', 'max:190'], 'password' => ['required', 'string', 'max:200']]);
        if (! CompanyUser::tableReady()) {
            return response()->json(['message' => 'employer_portal_not_ready'], 503);
        }
        try {
            $r = $this->accounts->login($in['email'], $in['password'], $this->ip($request), $request->header('X-Client-Agent') ?: $request->userAgent());
        } catch (EmployerAuthException $e) {
            return response()->json(['message' => $e->getMessage()], $e->status());
        }

        return response()->json([
            'ok' => true,
            'token' => $r['token'],
            'expires_at' => $r['expires_at']->toIso8601String(),
            'user' => $r['user']->toPortal(),
            'company' => $this->data->company($r['user']),
        ]);
    }

    /** POST /api/portal/employer/staff-login {email, password} — admin users (MasterAdmin / company.portal_view) */
    public function staffLogin(Request $request)
    {
        $in = $request->validate(['email' => ['required', 'email', 'max:190'], 'password' => ['required', 'string', 'max:200']]);
        if (! CompanyUser::tableReady() || ! \Illuminate\Support\Facades\Schema::hasColumn('employer_tokens', 'user_id')) {
            return response()->json(['message' => 'employer_portal_not_ready'], 503);
        }
        try {
            $r = $this->accounts->staffLogin($in['email'], $in['password'], $this->ip($request), $request->header('X-Client-Agent') ?: $request->userAgent());
        } catch (EmployerAuthException $e) {
            return response()->json(['message' => $e->getMessage()], $e->status());
        }

        return response()->json(['ok' => true, 'token' => $r['token'], 'expires_at' => $r['expires_at']->toIso8601String(), 'user' => $r['user']->toPortal(), 'company' => null]);
    }

    /** GET /api/portal/employer/companies?q= — staff only */
    public function companies(Request $request)
    {
        $user = $this->employer($request);
        if (! $user->isStaff()) {
            return response()->json(['message' => 'not_allowed'], 403);
        }

        return response()->json(['ok' => true, 'companies' => $this->data->companies(trim((string) $request->query('q', '')) ?: null, (int) $request->query('limit', 50))]);
    }

    /** POST /api/portal/employer/company {company_id} — staff picks the company to view */
    public function selectCompany(Request $request)
    {
        $user = $this->employer($request);
        if (! $user->isStaff()) {
            return response()->json(['message' => 'not_allowed'], 403);
        }
        $in = $request->validate(['company_id' => ['required', 'integer']]);
        $principal = $this->accounts->selectCompany($request->attributes->get('employer_token'), (int) $in['company_id']);
        if (! $principal) {
            return response()->json(['message' => 'company_not_found'], 404);
        }

        return response()->json(['ok' => true, 'user' => $principal->toPortal(), 'company' => $this->data->company($principal)]);
    }

    /** POST /api/portal/employer/password/set {token, password} — invite or reset link */
    public function setPassword(Request $request)
    {
        $in = $request->validate(['token' => ['required', 'string', 'max:100'], 'password' => ['required', 'string', 'min:8', 'max:200']]);
        $user = $this->accounts->setPasswordByLink($in['token'], $in['password']);
        if (! $user) {
            return response()->json(['message' => 'link_invalid'], 422);
        }

        return response()->json(['ok' => true, 'email' => $user->email, 'company' => $this->data->company($user)]);
    }

    /** POST /api/portal/employer/password/forgot {email} — always 200 */
    public function forgot(Request $request)
    {
        $in = $request->validate(['email' => ['required', 'email', 'max:190']]);
        $this->accounts->requestReset($in['email']);

        return response()->json(['ok' => true]);
    }

    /** POST /api/portal/employer/logout */
    public function logout(Request $request)
    {
        $this->accounts->logout($request->attributes->get('employer_token'));

        return response()->json(['ok' => true]);
    }

    /** GET /api/portal/employer/me */
    public function me(Request $request)
    {
        $user = $this->employer($request);

        return response()->json(['ok' => true, 'user' => $user->toPortal(), 'company' => $this->data->company($user) ?: null]);
    }

    /** PATCH /api/portal/employer/me/password {current_password, password} */
    public function changePassword(Request $request)
    {
        $in = $request->validate(['current_password' => ['required', 'string'], 'password' => ['required', 'string', 'min:8', 'max:200']]);
        if ($this->employer($request)->isStaff()) {
            return response()->json(['message' => 'not_allowed'], 403);
        }
        $ok = $this->accounts->changePassword($this->employer($request), $in['current_password'], $in['password'], $request->attributes->get('employer_token'));
        if (! $ok) {
            return response()->json(['message' => 'current_password_wrong'], 422);
        }

        return response()->json(['ok' => true]);
    }

    /** GET /api/portal/employer/dashboard */
    public function dashboard(Request $request)
    {
        return response()->json(['ok' => true] + $this->data->dashboard($this->scoped($request)));
    }

    /** GET /api/portal/employer/workers?q=&status=&expiring=&within=&expired=&sort=&dir=&page=&per_page= */
    public function workers(Request $request)
    {
        $user = $this->scoped($request);
        $out = $this->data->workers($user, $request->query());
        if ((int) $request->query('page', 1) === 1) {
            EmployerAccessLog::record($user, 'list_workers', null, http_build_query(array_filter($request->only(['q', 'status', 'expiring', 'within', 'expired']))) ?: null, $this->ip($request));
        }

        return response()->json(['ok' => true] + $out);
    }

    /** GET /api/portal/employer/workers/{id} */
    public function worker(Request $request, int $id)
    {
        $user = $this->scoped($request);
        $profile = $this->data->worker($user, $id);
        if (! $profile) {
            return response()->json(['message' => 'worker_not_found'], 404);
        }
        EmployerAccessLog::record($user, 'view_worker', $id, $profile['full_name'], $this->ip($request));

        return response()->json(['ok' => true, 'profile' => $profile]);
    }

    /** GET /api/portal/employer/workers/{id}/documents/{key}/link */
    public function documentLink(Request $request, int $id, string $key)
    {
        $user = $this->scoped($request);
        $link = $this->data->documentLink($user, $id, $key);
        if (! $link) {
            return response()->json(['message' => 'document_not_found'], 404);
        }
        EmployerAccessLog::record($user, 'download', $id, $link['name'] . ' – ' . $link['file_name'], $this->ip($request));

        return response()->json(['ok' => true] + $link);
    }

    private function employer(Request $request): CompanyUser
    {
        return $request->attributes->get('employer');
    }

    /** Data routes need a company: a staff member who has not picked one yet gets 409. */
    private function scoped(Request $request): CompanyUser
    {
        $user = $this->employer($request);
        if (! $user->company_id) {
            abort(response()->json(['message' => 'company_not_selected'], 409));
        }

        return $user;
    }

    /** The portal server forwards the employer's own IP. */
    private function ip(Request $request): ?string
    {
        return $request->header('X-Client-Ip') ?: $request->ip();
    }
}
