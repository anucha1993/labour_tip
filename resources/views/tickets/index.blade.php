@extends('layouts.main_layout')

@section('title', 'เรื่องแจ้งจากนายจ้าง')
@section('crumb', 'เรื่องแจ้งจากนายจ้าง')

@section('content')
    @php
        use App\Models\company\EmployerTicket;
        $tabs = ['active' => 'ยังไม่จบ', 'unread' => 'ข้อความใหม่', 'mine' => 'ของฉัน', 'open' => 'ใหม่', 'in_progress' => 'กำลังทำ', 'waiting' => 'รอนายจ้าง', 'resolved' => 'แก้ไขแล้ว', 'closed' => 'ปิดเรื่อง', 'all' => 'ทั้งหมด'];
        $link = fn (array $over) => route('tickets.index', array_filter(array_merge($f, $over), fn ($v) => $v !== '' && $v !== null && $v !== 0));
    @endphp
    <x-page-header title="เรื่องแจ้งจากนายจ้าง" subtitle="คำขอแก้ไขข้อมูล แจ้งข้อมูลผิด ปัญหาการใช้งาน และเรื่องอื่นที่นายจ้างส่งมาจากระบบนายจ้าง ตอบกลับได้ที่นี่ นายจ้างจะเห็นคำตอบในระบบ (และอีเมลถ้าตั้งค่าไว้)" />

    @if (! $ready)
        <div class="alert alert-warning"><i class="mdi mdi-alert"></i> ยังไม่ได้สร้างตารางเรื่องแจ้ง กรุณารัน <code>php artisan migrate</code> บน server ก่อน</div>
    @endif

    <div class="row g-3 mb-3">
        @foreach ([['ยังไม่จบ', $counts['active'], 'mdi-ticket', 'primary', 'active'], ['ข้อความใหม่จากนายจ้าง', $counts['unread'], 'mdi-bell-ring', 'danger', 'unread'], ['มอบหมายให้ฉัน', $counts['mine'], 'mdi-account-check', 'warning', 'mine'], ['แก้ไขแล้ว / ปิด', $counts['resolved'] + $counts['closed'], 'mdi-check-all', 'success', 'resolved']] as [$l, $n, $ic, $c, $tab])
            <div class="col-6 col-lg-3"><a href="{{ $link(['status' => $tab, 'page' => 1]) }}" class="card stat-card text-reset h-100 {{ $f['status'] === $tab ? 'border-primary' : '' }}"><span class="ic ic-{{ $c }}"><i class="mdi {{ $ic }}"></i></span><div><div class="v">{{ number_format($n) }}</div><div class="l">{{ $l }}</div></div></a></div>
        @endforeach
    </div>

    <div class="card mb-3">
        <form method="GET" action="{{ route('tickets.index') }}" class="card-body pb-0">
            <input type="hidden" name="status" value="{{ $f['status'] }}">
            <div class="row g-2 align-items-end">
                <div class="col-md-4"><label class="form-label" for="q">ค้นหา</label><div class="input-group"><span class="input-group-text bg-transparent border-end-0"><i class="mdi mdi-magnify"></i></span><input type="search" name="q" id="q" class="form-control border-start-0" value="{{ $f['q'] }}" placeholder="เลขที่ หัวเรื่อง บริษัท ชื่อแรงงาน พาสปอร์ต"></div></div>
                <div class="col-md-3"><label class="form-label" for="category">ประเภท</label><select name="category" id="category" class="form-select" data-autosubmit><option value="">ทุกประเภท</option>@foreach (EmployerTicket::CATEGORIES as $k => $c)<option value="{{ $k }}" {{ $f['category'] === $k ? 'selected' : '' }}>{{ $c['label'] }}</option>@endforeach</select></div>
                <div class="col-md-2"><label class="form-label" for="company_id">บริษัท</label><select name="company_id" id="company_id" class="form-select" data-autosubmit><option value="">ทุกบริษัท</option>@foreach ($companies as $c)<option value="{{ $c->company_id }}" {{ $f['company_id'] === (int) $c->company_id ? 'selected' : '' }}>{{ $c->company_name }}</option>@endforeach</select></div>
                <div class="col-md-2"><label class="form-label" for="assigned">ผู้รับผิดชอบ</label><select name="assigned" id="assigned" class="form-select" data-autosubmit><option value="">ทุกคน</option><option value="none" {{ $f['assigned'] === 'none' ? 'selected' : '' }}>ยังไม่มอบหมาย</option>@foreach ($staff as $s)<option value="{{ $s->id }}" {{ (string) $f['assigned'] === (string) $s->id ? 'selected' : '' }}>{{ $s->name }}</option>@endforeach</select></div>
                <div class="col-md-1 d-flex gap-2"><button type="submit" class="btn btn-primary"><i class="mdi mdi-magnify"></i></button>@if ($f['q'] || $f['category'] || $f['company_id'] || $f['assigned'])<a href="{{ route('tickets.index', ['status' => $f['status']]) }}" class="btn btn-soft" title="ล้างตัวกรอง"><i class="mdi mdi-refresh"></i></a>@endif</div>
            </div>
            <ul class="nav nav-tabs mt-3">
                @foreach ($tabs as $k => $label)
                    <li class="nav-item"><a class="nav-link {{ $f['status'] === $k ? 'active' : '' }}" href="{{ $link(['status' => $k, 'page' => 1]) }}">{{ $label }} <span class="text-3">{{ number_format($counts[$k] ?? 0) }}</span></a></li>
                @endforeach
            </ul>
        </form>
    </div>

    <div class="card">
        @if ($tickets->isEmpty())
            <x-empty-state icon="mdi-ticket" title="ไม่มีเรื่องแจ้งตามเงื่อนไข" text="เมื่อนายจ้างส่งเรื่องจากระบบนายจ้าง (เมนู แจ้งเรื่อง) จะแสดงที่นี่" />
        @else
            <div class="table-wrap"><table class="table table-modern mb-0">
                <thead><tr><th>เลขที่ / เรื่อง</th><th>บริษัท / ผู้แจ้ง</th><th class="d-none d-lg-table-cell">แรงงาน</th><th>สถานะ</th><th class="d-none d-md-table-cell">ผู้รับผิดชอบ</th><th class="d-none d-md-table-cell">ล่าสุด</th><th></th></tr></thead>
                <tbody>
                @foreach ($tickets as $t)
                    <tr class="{{ $t->staff_unread ? 'fw-semibold' : '' }}">
                        <td class="fw-name">
                            <a href="{{ route('tickets.show', $t->id) }}" class="text-reset">@if ($t->staff_unread)<i class="mdi mdi-circle text-danger" style="font-size:.5rem;vertical-align:middle" title="ข้อความใหม่จากนายจ้าง"></i> @endif{{ $t->subject }}</a>
                            <div class="sub"><span class="text-mono">{{ $t->number }}</span> · <i class="mdi {{ EmployerTicket::CATEGORIES[$t->category]['icon'] ?? 'mdi-ticket' }}"></i> {{ $t->categoryLabel() }}@if ($t->priority === 'high') · <span class="badge-soft badge-soft-danger">ด่วน</span>@elseif ($t->priority === 'low') · <span class="text-3">ต่ำ</span>@endif</div>
                        </td>
                        <td>{{ optional($t->company)->company_name ?: '-' }}<div class="sub">{{ $t->openerName() }}</div></td>
                        <td class="d-none d-lg-table-cell">@php $ls = $t->labourList(); @endphp@if ($ls)<a href="{{ route('labour.show', $ls[0]['id']) }}" class="text-reset">{{ $ls[0]['full_name'] }}</a>@if (count($ls) > 1) <span class="badge-soft badge-soft-secondary" title="{{ collect($ls)->pluck('full_name')->implode(', ') }}">+{{ count($ls) - 1 }}</span>@endif<div class="sub text-mono">{{ $ls[0]['passport_number'] }}</div>@else<span class="text-3">-</span>@endif</td>
                        <td><span class="badge-soft badge-soft-{{ $t->statusColor() }}">{{ $t->statusLabel() }}</span></td>
                        <td class="d-none d-md-table-cell">{{ optional($t->assignee)->name ?: '-' }}</td>
                        <td class="d-none d-md-table-cell text-2">{{ fmt_datetime($t->last_message_at) }}<div class="sub">{{ $t->last_reply_by === 'staff' ? 'เจ้าหน้าที่ตอบ' : 'นายจ้างส่ง' }}</div></td>
                        <td class="td-actions"><a href="{{ route('tickets.show', $t->id) }}" class="btn btn-soft btn-sm"><i class="mdi mdi-open-in-new"></i> เปิด</a></td>
                    </tr>
                @endforeach
                </tbody>
            </table></div>
            @if ($tickets->hasPages())<div class="card-footer">{{ $tickets->links() }}</div>@endif
        @endif
    </div>
@endsection
