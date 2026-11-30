<?php

namespace App\Http\Controllers\company;

use App\Http\Controllers\Controller;
use App\Models\company\CompanyModel;
use App\Models\company\CompanyUser;
use App\Models\company\EmployerAccessLog;
use App\Services\Employer\EmployerAccounts;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * บัญชีนายจ้าง: employer-portal accounts of one company, managed from the admin system only
 * (invite by e-mail, resend / reset, enable / disable, change role, delete, access log).
 * Needs permission company.portal_users (routes/web.php).
 */
class CompanyUserController extends Controller
{
    public function __construct(private EmployerAccounts $accounts)
    {
        $this->middleware('auth');
    }

    public function index(CompanyModel $companyModel)
    {
        $ready = CompanyUser::tableReady();
        $users = $ready ? CompanyUser::where('company_id', $companyModel->company_id)->orderBy('role')->orderBy('name')->get() : collect();
        $logs = $ready
            ? EmployerAccessLog::with(['user', 'staffUser', 'labour'])->where('company_id', $companyModel->company_id)->orderByDesc('id')->limit(50)->get()
            : collect();

        return view('company.portal-users', [
            'company' => $companyModel,
            'users' => $users,
            'logs' => $logs,
            'ready' => $ready,
            'mailReady' => EmployerAccounts::mailReady(),
            'portalUrl' => EmployerAccounts::portalUrl(),
            'roles' => CompanyUser::ROLES,
        ]);
    }

    public function store(Request $request, CompanyModel $companyModel)
    {
        if ($r = $this->notReady()) {
            return $r;
        }
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'email' => ['required', 'email', 'max:190', 'unique:company_users,email'],
            'role' => ['required', Rule::in(array_keys(CompanyUser::ROLES))],
        ], [
            'name.required' => 'กรุณาระบุชื่อผู้ใช้',
            'email.required' => 'กรุณาระบุอีเมล',
            'email.email' => 'รูปแบบอีเมลไม่ถูกต้อง',
            'email.unique' => 'อีเมลนี้มีบัญชีนายจ้างอยู่แล้ว (อาจอยู่บริษัทอื่น)',
        ]);

        [$user, $link] = $this->accounts->invite($companyModel, $data['name'], $data['email'], $data['role'], (string) $request->user()->name);

        return redirect()->route('company.users.index', $companyModel->company_id)
            ->with('success', $link
                ? 'สร้างบัญชี ' . $user->email . ' แล้ว แต่ server ยังไม่ได้ตั้งค่าส่งอีเมล กรุณาส่งลิงก์ตั้งรหัสผ่านนี้ให้ผู้ใช้เอง (ใช้ได้ ' . EmployerAccounts::INVITE_HOURS . ' ชม.)'
                : 'สร้างบัญชีและส่งอีเมลเชิญไปที่ ' . $user->email . ' แล้ว (ลิงก์ตั้งรหัสผ่านใช้ได้ ' . EmployerAccounts::INVITE_HOURS . ' ชม.)')
            ->with('employer_link', $link);
    }

    /** Resend the invite (no password yet) or send a reset link. */
    public function resend(Request $request, CompanyUser $companyUser)
    {
        if ($r = $this->notReady()) {
            return $r;
        }
        if (! $companyUser->isEnabled()) {
            return back()->with('error', 'บัญชีนี้ถูกปิดใช้งาน เปิดใช้งานก่อนจึงจะส่งลิงก์ได้');
        }
        $link = $this->accounts->resend($companyUser);
        $what = $companyUser->hasPassword() ? 'ลิงก์ตั้งรหัสผ่านใหม่' : 'อีเมลเชิญ';

        return back()->with('success', $link ? 'สร้าง' . $what . 'แล้ว กรุณาส่งลิงก์นี้ให้ผู้ใช้เอง' : 'ส่ง' . $what . 'ไปที่ ' . $companyUser->email . ' แล้ว')->with('employer_link', $link);
    }

    /** Name / role / status. */
    public function update(Request $request, CompanyUser $companyUser)
    {
        if ($r = $this->notReady()) {
            return $r;
        }
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'role' => ['required', Rule::in(array_keys(CompanyUser::ROLES))],
            'status' => ['required', Rule::in(['enable', 'disable'])],
            'two_factor_required' => ['nullable', 'boolean'],
        ]);
        $companyUser->name = $data['name'];
        $companyUser->role = $data['role'];
        $companyUser->two_factor_required = (bool) ($data['two_factor_required'] ?? false);
        $companyUser->save();
        $this->accounts->setStatus($companyUser, $data['status']);

        return back()->with('success', 'บันทึกบัญชี ' . $companyUser->email . ' แล้ว' . ($data['status'] === 'disable' ? ' (ปิดใช้งาน และออกจากระบบทุกเครื่องแล้ว)' : ''));
    }

    public function destroy(CompanyUser $companyUser)
    {
        if ($r = $this->notReady()) {
            return $r;
        }
        $email = $companyUser->email;
        $companyUser->tokens()->delete();
        $companyUser->links()->delete();
        $companyUser->delete(); // access logs stay (they reference the id only)

        return back()->with('success', 'ลบบัญชี ' . $email . ' แล้ว');
    }

    private function notReady()
    {
        if (CompanyUser::tableReady()) {
            return null;
        }

        return back()->with('error', 'ยังใช้บัญชีนายจ้างไม่ได้ กรุณารัน php artisan migrate ก่อน (migration 2026_11_30_000001)');
    }
}
