<?php

namespace App\Http\Controllers\company;

use App\Http\Controllers\Controller;
use App\Models\company\CompanyModel;
use App\Models\company\EmployerTicket;
use App\Models\company\EmployerTicketFile;
use App\Models\User;
use App\Services\Employer\EmployerTickets;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * เรื่องแจ้งจากนายจ้าง: tickets employers raise on the employer portal, handled here.
 * tickets.view = list / read / download, tickets.reply = reply, note, status, assignment, tickets.delete = delete.
 */
class EmployerTicketController extends Controller
{
    public function __construct(private EmployerTickets $tickets)
    {
        $this->middleware('auth');
    }

    public function index(Request $request)
    {
        $ready = EmployerTicket::tableReady();
        $f = [
            'status' => $request->query('status', 'active'),
            'category' => $request->query('category', ''),
            'company_id' => (int) $request->query('company_id', 0),
            'assigned' => $request->query('assigned', ''),
            'q' => trim((string) $request->query('q', '')),
        ];
        $counts = ['active' => 0, 'all' => 0, 'unread' => 0, 'mine' => 0];
        foreach (array_keys(EmployerTicket::STATUSES) as $s) {
            $counts[$s] = 0;
        }
        $rows = collect();
        if ($ready) {
            $this->tickets->maybeAutoClose();
            $base = EmployerTicket::query();
            $counts['all'] = (clone $base)->count();
            $counts['active'] = (clone $base)->whereIn('status', EmployerTicket::ACTIVE)->count();
            $counts['unread'] = (clone $base)->where('staff_unread', true)->whereIn('status', EmployerTicket::ACTIVE)->count();
            $counts['mine'] = (clone $base)->where('assigned_to', $request->user()->id)->whereIn('status', EmployerTicket::ACTIVE)->count();
            foreach (array_keys(EmployerTicket::STATUSES) as $s) {
                $counts[$s] = (clone $base)->where('status', $s)->count();
            }
            $q = EmployerTicket::with(['company', 'employer', 'staffOpener', 'labour', 'labours', 'assignee']);
            if ($f['status'] === 'active') {
                $q->whereIn('status', EmployerTicket::ACTIVE);
            } elseif ($f['status'] === 'unread') {
                $q->where('staff_unread', true)->whereIn('status', EmployerTicket::ACTIVE);
            } elseif ($f['status'] === 'mine') {
                $q->where('assigned_to', $request->user()->id)->whereIn('status', EmployerTicket::ACTIVE);
            } elseif (isset(EmployerTicket::STATUSES[$f['status']])) {
                $q->where('status', $f['status']);
            }
            if ($f['category'] && isset(EmployerTicket::CATEGORIES[$f['category']])) {
                $q->where('category', $f['category']);
            }
            if ($f['company_id']) {
                $q->where('company_id', $f['company_id']);
            }
            if ($f['assigned'] === 'none') {
                $q->whereNull('assigned_to');
            } elseif (ctype_digit((string) $f['assigned'])) {
                $q->where('assigned_to', (int) $f['assigned']);
            }
            if ($f['q'] !== '') {
                $kw = '%' . $f['q'] . '%';
                $q->where(fn ($w) => $w->where('subject', 'like', $kw)->orWhere('number', 'like', $kw)
                    ->orWhereHas('company', fn ($c) => $c->where('company_name', 'like', $kw))
                    ->orWhereHas('labours', fn ($l) => $l->where('labour_fullname', 'like', $kw)->orWhere('labour_passport_number', 'like', $kw)));
            }
            $rows = $q->orderByRaw('CASE WHEN staff_unread THEN 0 ELSE 1 END')
                ->orderByRaw("CASE priority WHEN 'high' THEN 0 WHEN 'normal' THEN 1 ELSE 2 END")
                ->orderByDesc('last_message_at')->paginate(25)->withQueryString();
        }

        return view('tickets.index', [
            'ready' => $ready,
            'f' => $f,
            'counts' => $counts,
            'tickets' => $rows,
            'companies' => $ready ? CompanyModel::whereIn('company_id', EmployerTicket::query()->distinct()->pluck('company_id'))->orderBy('company_name')->get(['company_id', 'company_name']) : collect(),
            'staff' => User::where('status', 'enable')->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function show(Request $request, EmployerTicket $ticket)
    {
        $ticket->load(['company', 'employer', 'staffOpener', 'labour', 'labours', 'assignee', 'messages.employer', 'messages.staff', 'messages.files']);
        if ($ticket->staff_unread && user_can('tickets.reply')) {
            $ticket->forceFill(['staff_unread' => false])->saveQuietly();
        }

        return view('tickets.show', [
            'ticket' => $ticket,
            'staff' => User::where('status', 'enable')->orderBy('name')->get(['id', 'name']),
            'mailReady' => \App\Services\Employer\EmployerAccounts::mailReady(),
            'others' => EmployerTicket::where('company_id', $ticket->company_id)->where('id', '!=', $ticket->id)->orderByDesc('id')->limit(8)->get(),
        ]);
    }

    public function reply(Request $request, EmployerTicket $ticket)
    {
        $in = $request->validate([
            'body' => ['required', 'string', 'max:5000'],
            'internal' => ['nullable', 'boolean'],
            'status' => ['nullable', Rule::in(array_keys(EmployerTicket::STATUSES))],
            'files' => ['nullable', 'array', 'max:' . EmployerTicketFile::MAX_FILES],
            'files.*' => ['file', 'max:' . EmployerTicketFile::MAX_KB, 'mimes:' . implode(',', EmployerTicketFile::MIMES)],
        ], ['body.required' => 'กรุณาพิมพ์ข้อความ', 'files.*.max' => 'ไฟล์ต้องไม่เกิน 10 MB', 'files.*.mimes' => 'รองรับเฉพาะ PDF รูปภาพ Excel และ Word']);

        $this->tickets->staffReply($ticket, $request->user(), $in['body'], $request->file('files', []), (bool) ($in['internal'] ?? false), $in['status'] ?? null);

        return redirect()->route('tickets.show', $ticket->id)->with('success', ($in['internal'] ?? false) ? 'บันทึกภายในแล้ว' : 'ตอบกลับนายจ้างแล้ว');
    }

    public function update(Request $request, EmployerTicket $ticket)
    {
        $in = $request->validate([
            'status' => ['nullable', Rule::in(array_keys(EmployerTicket::STATUSES))],
            'assigned_to' => ['nullable', 'integer'],
            'priority' => ['nullable', Rule::in(array_keys(EmployerTicket::PRIORITIES))],
            'staff_unread' => ['nullable', 'boolean'],
        ]);
        $this->tickets->staffUpdate($ticket, $request->user(), $in);

        return redirect()->route('tickets.show', $ticket->id)->with('success', 'บันทึกแล้ว');
    }

    public function file(EmployerTicketFile $file)
    {
        abort_unless($file->exists(), 404, 'ไม่พบไฟล์แนบ');

        return $file->response();
    }

    public function destroy(EmployerTicket $ticket)
    {
        $number = $ticket->number;
        $this->tickets->destroy($ticket);

        return redirect()->route('tickets.index')->with('success', 'ลบเรื่อง ' . $number . ' แล้ว');
    }
}
