@extends('layouts.main_layout')

@section('title', $ticket->number)
@section('crumb', 'เรื่องแจ้งจากนายจ้าง / ' . $ticket->number)

@section('content')
    @php use App\Models\company\EmployerTicket; $inlineErrors = true; @endphp
    <x-page-header title="{{ $ticket->subject }}" subtitle="{{ $ticket->number }} · {{ $ticket->categoryLabel() }} · แจ้งโดย {{ $ticket->openerName() }} ({{ optional($ticket->company)->company_name }}) · {{ fmt_datetime($ticket->created_at) }}">
        <span class="badge-soft badge-soft-{{ $ticket->statusColor() }} fs-6 align-self-center">{{ $ticket->statusLabel() }}</span>
        @if ($ticket->priority === 'high')<span class="badge-soft badge-soft-danger fs-6 align-self-center">ด่วน</span>@endif
        <a href="{{ route('tickets.index') }}" class="btn btn-soft"><i class="mdi mdi-arrow-left"></i> กลับรายการ</a>
    </x-page-header>
    @if ($errors->any())<div class="alert alert-danger"><i class="mdi mdi-alert-circle"></i> {{ $errors->first() }}</div>@endif

    <div class="row g-3">
        <div class="col-lg-8">
            <div class="card mb-3">
                <div class="card-header"><h5 class="card-title"><i class="mdi mdi-forum text-primary"></i> การสนทนา ({{ $ticket->messages->count() }})</h5></div>
                <div class="card-body">
                    @foreach ($ticket->messages as $m)
                        @if ($m->kind === 'status')
                            <div class="text-center text-3 small my-2"><i class="mdi mdi-swap-vertical"></i> {{ $m->body }} · {{ $m->authorName() }} · {{ fmt_datetime($m->created_at) }}</div>
                            @continue
                        @endif
                        <div class="d-flex gap-2 mb-3 {{ $m->isStaff() ? 'flex-row-reverse' : '' }}">
                            <span class="avatar flex-shrink-0 {{ $m->isStaff() ? 'bg-primary text-white' : '' }}" style="width:36px;height:36px;font-size:14px">{{ mb_substr($m->authorName(), 0, 1) }}</span>
                            <div class="flex-grow-1" style="max-width:85%">
                                <div class="p-3 rounded-3 {{ $m->isInternal() ? 'border border-warning bg-warning bg-opacity-10' : ($m->isStaff() ? 'bg-primary bg-opacity-10' : 'bg-light border') }}">
                                    <div class="d-flex justify-content-between gap-2 small mb-1"><b>{{ $m->authorName() }}@if ($m->isStaff()) <span class="text-3 fw-normal">(เจ้าหน้าที่)</span>@endif @if ($m->isInternal())<span class="badge-soft badge-soft-warning">บันทึกภายใน นายจ้างไม่เห็น</span>@endif</b><span class="text-3">{{ fmt_datetime($m->created_at) }}</span></div>
                                    <div style="white-space:pre-wrap">{{ $m->body }}</div>
                                    @if ($m->files->isNotEmpty())
                                        <div class="d-flex flex-wrap gap-2 mt-2">
                                            @foreach ($m->files as $f)
                                                <a href="{{ route('tickets.file', $f->id) }}" target="_blank" rel="noopener" class="btn btn-soft btn-sm" data-no-loader><i class="mdi {{ $f->isImage() ? 'mdi-file-image text-info' : 'mdi-file-document text-danger' }}"></i> {{ $f->original_name }} <span class="text-3">{{ $f->humanSize() }}</span></a>
                                            @endforeach
                                        </div>
                                    @endif
                                </div>
                            </div>
                        </div>
                    @endforeach
                </div>
            </div>

            @can('tickets.reply')
                <form method="POST" action="{{ route('tickets.reply', $ticket->id) }}" enctype="multipart/form-data" class="card" novalidate>
                    @csrf
                    <div class="card-header flex-wrap"><h5 class="card-title"><i class="mdi mdi-reply text-success"></i> ตอบกลับ</h5>
                        <div class="form-check form-switch ms-auto mb-0"><input class="form-check-input" type="checkbox" name="internal" value="1" id="internal" {{ old('internal') ? 'checked' : '' }}><label class="form-check-label" for="internal">บันทึกภายใน (นายจ้างไม่เห็น)</label></div>
                    </div>
                    <div class="card-body">
                        <x-form.textarea name="body" :value="old('body')" rows="5" required placeholder="พิมพ์คำตอบถึงนายจ้าง หรือบันทึกภายในสำหรับทีม" />
                        <div class="row g-2 align-items-end">
                            <div class="col-md-5"><label class="form-label" for="files">แนบไฟล์ (สูงสุด {{ \App\Models\company\EmployerTicketFile::MAX_FILES }} ไฟล์ ไฟล์ละไม่เกิน 10 MB)</label><input type="file" class="form-control" name="files[]" id="files" multiple accept=".pdf,.jpg,.jpeg,.png,.webp,.xlsx,.xls,.docx,.doc"></div>
                            <div class="col-md-4"><label class="form-label" for="reply_status">เปลี่ยนสถานะพร้อมตอบ</label><select name="status" id="reply_status" class="form-select"><option value="">คงเดิม{{ $ticket->status === 'open' ? ' (ใหม่ → กำลังดำเนินการ)' : '' }}</option>@foreach (EmployerTicket::STATUSES as $k => $s)<option value="{{ $k }}" {{ old('status') === $k ? 'selected' : '' }}>{{ $s['label'] }}</option>@endforeach</select></div>
                            <div class="col-md-3 text-end"><button type="submit" class="btn btn-primary w-100"><i class="mdi mdi-send"></i> ส่ง</button></div>
                        </div>
                        @unless ($mailReady)<div class="form-text mt-2"><i class="mdi mdi-email-outline"></i> server นี้ยังไม่ได้ตั้งค่าอีเมล นายจ้างจะเห็นคำตอบเมื่อเปิดระบบนายจ้าง</div>@endunless
                    </div>
                </form>
            @endcan
        </div>

        <div class="col-lg-4">
            <div class="card mb-3">
                <div class="card-header"><h5 class="card-title"><i class="mdi mdi-information text-info"></i> รายละเอียด</h5></div>
                <div class="card-body">
                    <dl class="kv mb-0">
                        <dt>เลขที่</dt><dd class="text-mono">{{ $ticket->number }}</dd>
                        <dt>ประเภท</dt><dd><i class="mdi {{ EmployerTicket::CATEGORIES[$ticket->category]['icon'] ?? '' }}"></i> {{ $ticket->categoryLabel() }}</dd>
                        <dt>บริษัท</dt><dd>@if ($ticket->company)<a href="{{ route('company.users.index', $ticket->company_id) }}">{{ $ticket->company->company_name }}</a>@else - @endif</dd>
                        <dt>ผู้แจ้ง</dt><dd>{{ $ticket->openerName() }}@if ($ticket->employer)<div class="sub">{{ $ticket->employer->email }}</div>@endif</dd>
                        <dt>แรงงาน{{ count($ticket->labourList()) > 1 ? ' (' . count($ticket->labourList()) . ')' : '' }}</dt><dd>
                            @forelse ($ticket->labourList() as $l)
                                <div class="d-flex align-items-center gap-2 {{ $loop->last ? '' : 'mb-1' }}"><span><a href="{{ route('labour.show', $l['id']) }}">{{ $l['full_name'] }}</a> <span class="text-mono text-3 small">{{ $l['passport_number'] }}</span></span>@if (user_can('labour.edit'))<a href="{{ route('labour.edit', $l['id']) }}" class="btn btn-soft btn-sm py-0 px-1" title="แก้ไขข้อมูลแรงงาน"><i class="mdi mdi-pencil"></i></a>@endif</div>
                            @empty
                                <span class="text-3">ไม่ระบุ</span>
                            @endforelse
                        </dd>
                        <dt>แจ้งเมื่อ</dt><dd>{{ fmt_datetime($ticket->created_at) }}</dd>
                        <dt>ล่าสุด</dt><dd>{{ fmt_datetime($ticket->last_message_at) }}</dd>
                        @if ($ticket->resolved_at)<dt>แก้ไขเมื่อ</dt><dd>{{ fmt_datetime($ticket->resolved_at) }}</dd>@endif
                        @if ($ticket->closed_at)<dt>ปิดเมื่อ</dt><dd>{{ fmt_datetime($ticket->closed_at) }}</dd>@endif
                    </dl>
                </div>
            </div>

            @can('tickets.reply')
                <form method="POST" action="{{ route('tickets.update', $ticket->id) }}" class="card mb-3" novalidate>
                    @csrf @method('PATCH')
                    <div class="card-header"><h5 class="card-title"><i class="mdi mdi-tune text-warning"></i> จัดการ</h5></div>
                    <div class="card-body">
                        <div class="mb-3"><label class="form-label" for="status">สถานะ</label><select name="status" id="status" class="form-select">@foreach (EmployerTicket::STATUSES as $k => $s)<option value="{{ $k }}" {{ $ticket->status === $k ? 'selected' : '' }}>{{ $s['label'] }}</option>@endforeach</select></div>
                        <div class="mb-3"><label class="form-label" for="assigned_to">ผู้รับผิดชอบ</label><select name="assigned_to" id="assigned_to" class="form-select"><option value="">ยังไม่มอบหมาย</option>@foreach ($staff as $s)<option value="{{ $s->id }}" {{ (int) $ticket->assigned_to === (int) $s->id ? 'selected' : '' }}>{{ $s->name }}</option>@endforeach</select></div>
                        <div class="mb-3"><label class="form-label" for="priority">ความสำคัญ</label><select name="priority" id="priority" class="form-select">@foreach (EmployerTicket::PRIORITIES as $k => $l)<option value="{{ $k }}" {{ $ticket->priority === $k ? 'selected' : '' }}>{{ $l }}</option>@endforeach</select></div>
                        <div class="form-check"><input class="form-check-input" type="checkbox" name="staff_unread" value="1" id="staff_unread" {{ $ticket->staff_unread ? 'checked' : '' }}><label class="form-check-label" for="staff_unread">ทำเครื่องหมายยังไม่ได้อ่าน</label></div>
                        <input type="hidden" name="staff_unread" value="0" disabled>
                    </div>
                    <div class="card-footer d-flex justify-content-between">
                        @can('tickets.delete')<x-delete-form :action="route('tickets.destroy', $ticket->id)" confirm="ลบเรื่อง {{ $ticket->number }} พร้อมไฟล์แนบทั้งหมด? นายจ้างจะไม่เห็นเรื่องนี้อีก" title="ยืนยันการลบ" />@else<span></span>@endcan
                        <button type="submit" class="btn btn-primary"><i class="mdi mdi-content-save"></i> บันทึก</button>
                    </div>
                </form>
            @endcan

            @if ($others->isNotEmpty())
                <div class="card">
                    <div class="card-header"><h5 class="card-title"><i class="mdi mdi-history text-secondary"></i> เรื่องอื่นของบริษัทนี้</h5></div>
                    <div class="list-group list-group-flush">
                        @foreach ($others as $o)
                            <a href="{{ route('tickets.show', $o->id) }}" class="list-group-item list-group-item-action d-flex justify-content-between gap-2"><span class="text-truncate"><span class="text-mono text-3">{{ $o->number }}</span> {{ $o->subject }}</span><span class="badge-soft badge-soft-{{ $o->statusColor() }} flex-shrink-0">{{ $o->statusLabel() }}</span></a>
                        @endforeach
                    </div>
                </div>
            @endif
        </div>
    </div>
@endsection

@push('scripts')
<script>
(function () {
    // unchecked checkbox should still send 0 (the hidden field is enabled only when the box is unticked)
    var box = document.getElementById('staff_unread'); if (!box) return;
    var hidden = box.closest('form').querySelector('input[type=hidden][name=staff_unread]');
    function sync() { hidden.disabled = box.checked; }
    box.addEventListener('change', sync); sync();
})();
</script>
@endpush
