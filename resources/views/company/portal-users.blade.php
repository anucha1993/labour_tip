@extends('layouts.main_layout')

@section('title', 'บัญชีนายจ้าง')
@section('crumb', 'บริษัท / นายจ้าง / บัญชีเข้าใช้ระบบนายจ้าง')

@section('content')
    <x-page-header title="บัญชีนายจ้าง: {{ $company->company_name }}" subtitle="ผู้ใช้ของบริษัทนี้ที่เข้าดูข้อมูลแรงงานของตนเองได้ที่ {{ $portalUrl }}">
        <a href="{{ route('labour.index', ['company_id' => $company->company_id]) }}" class="btn btn-soft"><i class="mdi mdi-account-multiple"></i> แรงงานของบริษัท</a>
        @can('company.edit')<a href="{{ route('company.edit', $company->company_id) }}" class="btn btn-soft"><i class="mdi mdi-pencil"></i> แก้ไขบริษัท</a>@endcan
        <a href="{{ route('company.index') }}" class="btn btn-soft"><i class="mdi mdi-arrow-left"></i> กลับ</a>
    </x-page-header>

    @if (! $ready)
        <div class="alert alert-warning"><i class="mdi mdi-alert"></i> ยังไม่ได้สร้างตารางบัญชีนายจ้าง กรุณารัน <code>php artisan migrate</code> บน server ก่อน</div>
    @endif
    @if (! $mailReady)
        <div class="alert alert-info"><i class="mdi mdi-email-outline"></i> server นี้ยังไม่ได้ตั้งค่าส่งอีเมล (MAIL_* ใน .env) ระบบจะแสดงลิงก์ตั้งรหัสผ่านให้คุณคัดลอกส่งเอง</div>
    @endif
    @if (session('employer_link'))
        <div class="alert alert-success">
            <div class="mb-1"><i class="mdi mdi-link-variant"></i> ลิงก์ตั้งรหัสผ่าน (ส่งให้ผู้ใช้ทางช่องทางที่ปลอดภัย ใช้ได้ครั้งเดียว)</div>
            <div class="input-group"><input type="text" class="form-control text-mono" value="{{ session('employer_link') }}" readonly onclick="this.select()" id="employerLink"><button type="button" class="btn btn-soft" onclick="navigator.clipboard.writeText(document.getElementById('employerLink').value)"><i class="mdi mdi-content-copy"></i> คัดลอก</button></div>
        </div>
    @endif

    <div class="row g-3">
        <div class="col-lg-8">
            <div class="card">
                <div class="card-header flex-wrap"><h5 class="card-title"><i class="mdi mdi-account-key text-primary"></i> ผู้ใช้ ({{ $users->count() }})</h5><span class="text-2 small ms-auto">บัญชีสร้างได้จากระบบนี้เท่านั้น ผู้ใช้ตั้งรหัสผ่านเองจากลิงก์ในอีเมล</span></div>
                @if ($users->isEmpty())
                    <x-empty-state icon="mdi-account-key" title="ยังไม่มีบัญชีนายจ้างของบริษัทนี้" text="เพิ่มชื่อและอีเมลทางขวา ระบบจะส่งอีเมลเชิญให้ตั้งรหัสผ่าน" />
                @else
                    <div class="table-wrap"><table class="table table-modern mb-0">
                        <thead><tr><th>ชื่อ</th><th>อีเมล</th><th>บทบาท</th><th>สถานะ</th><th class="d-none d-md-table-cell">เข้าใช้ล่าสุด</th><th></th></tr></thead>
                        <tbody>
                        @foreach ($users as $u)
                            <tr>
                                <td class="fw-name">{{ $u->name }}<div class="sub">เชิญโดย {{ $u->invited_by ?: '-' }} · {{ fmt_date($u->created_at) }}</div></td>
                                <td>{{ $u->email }}</td>
                                <td><span class="badge-soft badge-soft-{{ $u->role === 'owner' ? 'primary' : 'secondary' }}">{{ $u->roleLabel() }}</span></td>
                                <td>
                                    <x-status-badge :value="$u->status" type="enable" />
                                    @if (! $u->hasPassword())<span class="badge-soft badge-soft-warning" title="ยังไม่ได้ตั้งรหัสผ่านจากลิงก์เชิญ">รอตั้งรหัส</span>@endif
                                    @if ($u->two_factor_required || $u->two_factor)<span class="badge-soft badge-soft-info" title="{{ $u->two_factor_required ? 'บังคับโดย Admin' : 'ผู้ใช้เปิดเอง' }}">OTP</span>@endif
                                    @if ($u->isLocked())<span class="badge-soft badge-soft-danger" title="ใส่รหัสผิดเกิน {{ \App\Services\Employer\EmployerAccounts::MAX_FAILED }} ครั้ง">ล็อกชั่วคราว</span>@endif
                                </td>
                                <td class="d-none d-md-table-cell text-2">{{ $u->last_login_at ? fmt_datetime($u->last_login_at) : '-' }}<div class="sub">{{ $u->last_login_ip }}</div></td>
                                <td class="td-actions">
                                    <form method="POST" action="{{ route('company.users.resend', $u->id) }}" class="d-inline">@csrf<button type="submit" class="btn btn-soft btn-sm" title="{{ $u->hasPassword() ? 'ส่งลิงก์ตั้งรหัสผ่านใหม่' : 'ส่งอีเมลเชิญอีกครั้ง' }}"><i class="mdi {{ $u->hasPassword() ? 'mdi-lock-open' : 'mdi-email' }}"></i></button></form>
                                    <button type="button" class="btn btn-soft btn-sm" title="แก้ไข" data-edit-cu data-id="{{ $u->id }}" data-name="{{ $u->name }}" data-role="{{ $u->role }}" data-status="{{ $u->status }}" data-tfa="{{ $u->two_factor_required ? 1 : 0 }}" data-email="{{ $u->email }}" data-action="{{ route('company.users.update', $u->id) }}"><i class="mdi mdi-pencil"></i></button>
                                    <x-delete-form :action="route('company.users.destroy', $u->id)" confirm="ลบบัญชี {{ $u->email }}? ผู้ใช้จะเข้าระบบนายจ้างไม่ได้อีก" title="ยืนยันการลบบัญชี" />
                                </td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table></div>
                @endif
            </div>

            <div class="card mt-3">
                <div class="card-header flex-wrap"><h5 class="card-title"><i class="mdi mdi-history text-secondary"></i> การเข้าใช้ล่าสุด</h5><span class="text-2 small ms-auto">50 รายการล่าสุด ว่าใครดู/ดาวน์โหลดอะไร</span></div>
                @if ($logs->isEmpty())
                    <div class="card-body text-3 small">ยังไม่มีการเข้าใช้</div>
                @else
                    <div class="table-wrap"><table class="table table-modern mb-0">
                        <thead><tr><th>เวลา</th><th>ผู้ใช้</th><th>การกระทำ</th><th>รายละเอียด</th><th class="d-none d-md-table-cell">IP</th></tr></thead>
                        <tbody>
                        @foreach ($logs as $log)
                            <tr>
                                <td class="text-2">{{ fmt_datetime($log->created_at) }}</td>
                                <td>{{ $log->actorName() }} @if ($log->isStaff())<span class="badge-soft badge-soft-warning" title="เจ้าหน้าที่ The Importer 168 ดูผ่านมุมมองนายจ้าง">เจ้าหน้าที่</span>@endif</td>
                                <td>{{ $log->actionLabel() }}</td>
                                <td>@if ($log->labour)<a href="{{ route('labour.show', $log->labour_id) }}">{{ $log->labour->labour_fullname }}</a> @endif<span class="text-2">{{ $log->detail }}</span></td>
                                <td class="d-none d-md-table-cell text-mono text-2">{{ $log->ip }}</td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table></div>
                @endif
            </div>
        </div>

        <div class="col-lg-4">
            <form method="POST" action="{{ route('company.users.store', $company->company_id) }}" class="card">
                @csrf
                <div class="card-header"><h5 class="card-title"><i class="mdi mdi-account-plus text-success"></i> เพิ่มผู้ใช้</h5></div>
                <div class="card-body">
                    <x-form.input name="name" label="ชื่อ-สกุล" :value="old('name')" required />
                    <x-form.input name="email" type="email" label="อีเมล (ใช้เข้าสู่ระบบ)" :value="old('email')" required help="ระบบจะส่งลิงก์ตั้งรหัสผ่านไปที่อีเมลนี้" />
                    <x-form.select name="role" label="บทบาท" :value="old('role', 'staff')" :options="$roles" required />
                    <div class="text-2 small"><i class="mdi mdi-information-outline"></i> ทั้งสองบทบาทเห็นข้อมูลแรงงานของบริษัทนี้เหมือนกัน บทบาท "เจ้าของ" มีไว้แยกผู้รับผิดชอบหลักสำหรับขั้นต่อไป</div>
                </div>
                <div class="card-footer text-end"><button type="submit" class="btn btn-primary" {{ $ready ? '' : 'disabled' }}><i class="mdi mdi-email"></i> สร้างบัญชีและส่งอีเมลเชิญ</button></div>
            </form>
        </div>
    </div>

    <div class="modal fade" id="cuEditModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog">
            <form method="POST" action="" class="modal-content" id="cuEditForm">
                @csrf
                @method('PATCH')
                <div class="modal-header"><h5 class="modal-title">แก้ไขบัญชี <span id="cuEditEmail" class="text-2 small"></span></h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="ปิด"></button></div>
                <div class="modal-body">
                    <div class="mb-3"><label class="form-label required" for="cu_name">ชื่อ-สกุล</label><input type="text" class="form-control" name="name" id="cu_name" required maxlength="150"></div>
                    <div class="mb-3"><label class="form-label required" for="cu_role">บทบาท</label><select class="form-select" name="role" id="cu_role">@foreach ($roles as $k => $v)<option value="{{ $k }}">{{ $v }}</option>@endforeach</select></div>
                    <div><label class="form-label required d-block">สถานะ</label>
                        <div class="btn-group" role="group">
                            <input type="radio" class="btn-check" name="status" id="cu_enable" value="enable"><label class="btn btn-outline-success" for="cu_enable">เปิดใช้งาน</label>
                            <input type="radio" class="btn-check" name="status" id="cu_disable" value="disable"><label class="btn btn-outline-secondary" for="cu_disable">ปิดใช้งาน</label>
                        </div>
                        <div class="form-text">ปิดใช้งาน = เข้าระบบไม่ได้ทันที และถูกออกจากระบบทุกเครื่อง</div>
                    </div>
                    <div class="form-check form-switch mt-3">
                        <input type="hidden" name="two_factor_required" value="0">
                        <input class="form-check-input" type="checkbox" name="two_factor_required" value="1" id="cu_tfa">
                        <label class="form-check-label" for="cu_tfa">บังคับยืนยันตัวตน 2 ขั้น (รหัส OTP ทางอีเมลทุกครั้งที่เข้าสู่ระบบ)</label>
                    </div>
                </div>
                <div class="modal-footer"><button type="button" class="btn btn-soft" data-bs-dismiss="modal">ยกเลิก</button><button type="submit" class="btn btn-primary"><i class="mdi mdi-content-save"></i> บันทึก</button></div>
            </form>
        </div>
    </div>
@endsection

@push('scripts')
<script>
document.querySelectorAll('[data-edit-cu]').forEach(function (btn) {
    btn.addEventListener('click', function () {
        document.getElementById('cuEditForm').action = btn.dataset.action;
        document.getElementById('cuEditEmail').textContent = btn.dataset.email;
        document.getElementById('cu_name').value = btn.dataset.name;
        document.getElementById('cu_role').value = btn.dataset.role;
        document.getElementById(btn.dataset.status === 'disable' ? 'cu_disable' : 'cu_enable').checked = true;
        document.getElementById('cu_tfa').checked = btn.dataset.tfa === '1';
        new bootstrap.Modal(document.getElementById('cuEditModal')).show();
    });
});
</script>
@endpush
