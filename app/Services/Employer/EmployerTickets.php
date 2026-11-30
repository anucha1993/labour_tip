<?php

namespace App\Services\Employer;

use App\Mail\EmployerTicketMail;
use App\Models\company\CompanyUser;
use App\Models\company\EmployerAccessLog;
use App\Models\company\EmployerTicket;
use App\Models\company\EmployerTicketFile;
use App\Models\company\EmployerTicketMessage;
use App\Models\labour\LabourModel;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * Tickets employers raise on the employer portal. The employer side (open / reply / close, scoped to the
 * employer's own company) is used by the API; the staff side (reply, note, status, assignment) by the admin UI.
 * Mail is best-effort: staff are notified at services.tickets.notify, employers at their account e-mail.
 */
class EmployerTickets
{
    public const LINK_MINUTES = 15;


    public const PER_PAGE = 20;

    // ------------------------------------------------------------------ employer side (API)

    /** Dropdown data for the "new ticket" form. */
    public function meta(CompanyUser $user): array
    {
        $workers = LabourModel::where('company_id', $user->company_id)
            ->orderByRaw("CASE WHEN labour_status_job = 'job' THEN 0 ELSE 1 END")->orderBy('labour_fullname')
            ->get(['labour_id', 'labour_fullname', 'labour_passport_number', 'labour_status_job'])
            ->map(fn ($l) => ['id' => (int) $l->labour_id, 'full_name' => trim((string) $l->labour_fullname), 'passport_number' => (string) $l->labour_passport_number, 'active' => $l->labour_status_job === 'job'])
            ->values()->all();

        return [
            'categories' => collect(EmployerTicket::CATEGORIES)->map(fn ($c, $k) => ['key' => $k, 'label' => $c['label'], 'icon' => $c['icon'], 'hint' => $c['hint']])->values()->all(),
            'priorities' => collect(EmployerTicket::PRIORITIES)->map(fn ($l, $k) => ['key' => $k, 'label' => $l])->values()->all(),
            'statuses' => collect(EmployerTicket::STATUSES)->map(fn ($s, $k) => ['key' => $k, 'label' => $s['employer'], 'color' => $s['color']])->values()->all(),
            'workers' => $workers,
            'max_files' => EmployerTicketFile::MAX_FILES,
            'max_kb' => EmployerTicketFile::MAX_KB,
            'mimes' => EmployerTicketFile::MIMES,
        ];
    }

    /** Employer's ticket list (own company only) with counts per status. */
    public function listFor(CompanyUser $user, array $f): array
    {
        $base = EmployerTicket::where('company_id', $user->company_id);
        $counts = ['all' => (clone $base)->count(), 'active' => (clone $base)->whereIn('status', EmployerTicket::ACTIVE)->count(), 'unread' => (clone $base)->where('employer_unread', true)->count()];
        foreach (array_keys(EmployerTicket::STATUSES) as $s) {
            $counts[$s] = (clone $base)->where('status', $s)->count();
        }

        $q = (clone $base)->with(['employer', 'staffOpener', 'labour', 'labours']);
        $status = $f['status'] ?? 'active';
        if ($status === 'active') {
            $q->whereIn('status', EmployerTicket::ACTIVE);
        } elseif (isset(EmployerTicket::STATUSES[$status])) {
            $q->where('status', $status);
        }
        if (! empty($f['category']) && isset(EmployerTicket::CATEGORIES[$f['category']])) {
            $q->where('category', $f['category']);
        }
        if (! empty($f['q'])) {
            $kw = '%' . trim($f['q']) . '%';
            $q->where(fn ($w) => $w->where('subject', 'like', $kw)->orWhere('number', 'like', $kw));
        }
        $page = max(1, (int) ($f['page'] ?? 1));
        $total = (clone $q)->count();
        $rows = $q->orderByRaw('CASE WHEN employer_unread THEN 0 ELSE 1 END')->orderByDesc('last_message_at')->orderByDesc('id')
            ->forPage($page, self::PER_PAGE)->get();

        return [
            'total' => $total,
            'page' => $page,
            'per_page' => self::PER_PAGE,
            'last_page' => max(1, (int) ceil($total / self::PER_PAGE)),
            'counts' => $counts,
            'tickets' => $rows->map(fn ($t) => $this->summary($t))->values()->all(),
        ];
    }

    /** Open a ticket from the portal. */
    public function create(CompanyUser $user, array $in, array $files, ?string $ip): EmployerTicket
    {
        // workers: labour_ids[] (several) and/or labour_id (one); every id must belong to the employer's company
        $wanted = array_values(array_unique(array_filter(array_map('intval', array_merge((array) ($in['labour_ids'] ?? []), [(int) ($in['labour_id'] ?? 0)])))));
        $labourIds = $wanted ? LabourModel::where('company_id', $user->company_id)->whereIn('labour_id', $wanted)->pluck('labour_id')->map(fn ($v) => (int) $v)->all() : [];
        if (count($labourIds) !== count($wanted)) {
            throw new EmployerAuthException('worker_not_found');
        }
        $labourId = $labourIds[0] ?? null;

        $ticket = DB::transaction(function () use ($user, $in, $files, $labourId, $labourIds) {
            $ticket = EmployerTicket::create([
                'number' => 'tmp-' . Str::random(8),
                'company_id' => $user->company_id,
                'company_user_id' => $user->isStaff() ? null : $user->id,
                'user_id' => $user->isStaff() ? $user->staff_user_id : null,
                'labour_id' => $labourId,
                'category' => $in['category'],
                'priority' => $in['priority'] ?? 'normal',
                'subject' => trim($in['subject']),
                'status' => 'open',
                'last_reply_by' => 'employer',
                'last_message_at' => now(),
                'staff_unread' => true,
                'employer_unread' => false,
            ]);
            $ticket->number = EmployerTicket::makeNumber($ticket->id);
            $ticket->save();
            if ($labourIds) {
                $ticket->labours()->sync($labourIds);
            }
            $msg = $this->addMessage($ticket, $user, null, 'message', trim($in['body']), $files);
            $ticket->setRelation('firstMessage', $msg);

            return $ticket;
        });

        EmployerAccessLog::record($user, 'ticket', $labourId, 'แจ้งเรื่อง ' . $ticket->number . ': ' . $ticket->subject, $ip);
        $this->notifyStaff($ticket, $ticket->getRelation('firstMessage'), 'นายจ้างแจ้งเรื่องใหม่');
        $this->notifyEmployer($ticket, $ticket->getRelation('firstMessage'), 'รับเรื่องของคุณแล้ว');

        return $ticket;
    }

    /** One ticket with its visible thread (staff-only notes hidden). Marks staff replies as read. */
    public function show(CompanyUser $user, int $id): ?array
    {
        $ticket = EmployerTicket::with(['employer', 'staffOpener', 'labour', 'labours', 'assignee'])->where('company_id', $user->company_id)->find($id);
        if (! $ticket) {
            return null;
        }
        if ($ticket->employer_unread) {
            $ticket->forceFill(['employer_unread' => false])->saveQuietly();
        }
        $messages = $ticket->messages()->with(['employer', 'staff', 'files'])->where('kind', '!=', 'note')->get();

        return $this->summary($ticket) + [
            'assignee' => optional($ticket->assignee)->name,
            'messages' => $messages->map(fn ($m) => $this->message($m))->values()->all(),
            'can_reply' => $ticket->status !== 'closed',
            'can_close' => $ticket->status !== 'closed',
        ];
    }

    /** Employer replies; a resolved ticket reopens. */
    public function reply(CompanyUser $user, int $id, string $body, array $files, ?string $ip): ?EmployerTicket
    {
        $ticket = EmployerTicket::where('company_id', $user->company_id)->find($id);
        if (! $ticket) {
            return null;
        }
        if ($ticket->status === 'closed') {
            throw new EmployerAuthException('ticket_closed');
        }
        $msg = DB::transaction(function () use ($ticket, $user, $body, $files) {
            $msg = $this->addMessage($ticket, $user, null, 'message', trim($body), $files);
            $ticket->forceFill([
                'status' => in_array($ticket->status, ['waiting', 'resolved'], true) ? 'open' : $ticket->status,
                'last_reply_by' => 'employer', 'last_message_at' => now(), 'staff_unread' => true, 'resolved_at' => $ticket->status === 'resolved' ? null : $ticket->resolved_at,
            ])->save();

            return $msg;
        });
        EmployerAccessLog::record($user, 'ticket', $ticket->labour_id, 'ตอบเรื่อง ' . $ticket->number, $ip);
        $this->notifyStaff($ticket, $msg, 'นายจ้างตอบกลับ');

        return $ticket;
    }

    /** Employer closes their own ticket (e.g. solved by themselves). */
    public function closeByEmployer(CompanyUser $user, int $id, ?string $ip): ?EmployerTicket
    {
        $ticket = EmployerTicket::where('company_id', $user->company_id)->find($id);
        if (! $ticket) {
            return null;
        }
        if ($ticket->status !== 'closed') {
            $this->addMessage($ticket, $user, null, 'status', 'นายจ้างปิดเรื่อง', []);
            $ticket->forceFill(['status' => 'closed', 'closed_at' => now(), 'last_message_at' => now(), 'employer_unread' => false])->save();
            EmployerAccessLog::record($user, 'ticket', $ticket->labour_id, 'ปิดเรื่อง ' . $ticket->number, $ip);
            $this->notifyEmployer($ticket, null, 'ปิดเรื่องแล้ว');
        }

        return $ticket;
    }

    /** Signed link so the employer can open one attachment of their own company's ticket. */
    public function fileLink(CompanyUser $user, int $ticketId, int $fileId): ?array
    {
        $file = EmployerTicketFile::where('ticket_id', $ticketId)->whereHas('message', fn ($q) => $q->where('kind', '!=', 'note'))->find($fileId);
        if (! $file || ! EmployerTicket::where('id', $ticketId)->where('company_id', $user->company_id)->exists()) {
            return null;
        }

        return ['url' => $this->signedUrl($file), 'name' => $file->original_name, 'expires_at' => now()->addMinutes(self::LINK_MINUTES)->toIso8601String()];
    }

    // ------------------------------------------------------------------ staff side (admin UI)

    public function staffReply(EmployerTicket $ticket, User $staff, string $body, array $files, bool $internal, ?string $newStatus = null): EmployerTicketMessage
    {
        $msg = DB::transaction(function () use ($ticket, $staff, $body, $files, $internal, $newStatus) {
            $msg = $this->addMessage($ticket, null, $staff, $internal ? 'note' : 'message', trim($body), $files);
            $attrs = ['last_message_at' => now()];
            if (! $internal) {
                $attrs += ['last_reply_by' => 'staff', 'employer_unread' => true, 'staff_unread' => false];
                if ($newStatus === null && $ticket->status === 'open') {
                    $newStatus = 'in_progress';
                }
            }
            if ($newStatus !== null && $newStatus !== $ticket->status && isset(EmployerTicket::STATUSES[$newStatus])) {
                $attrs += $this->statusAttrs($newStatus);
                $this->addMessage($ticket, null, $staff, 'status', 'เปลี่ยนสถานะเป็น "' . EmployerTicket::STATUSES[$newStatus]['label'] . '"', []);
            }
            if ($ticket->assigned_to === null && ! $internal) {
                $attrs['assigned_to'] = $staff->id;
            }
            $ticket->forceFill($attrs)->save();

            return $msg;
        });
        if (! $internal) {
            $this->notifyEmployer($ticket, $msg, $ticket->status === 'closed' ? 'เจ้าหน้าที่ปิดเรื่อง' : 'เจ้าหน้าที่ตอบกลับ');
        }

        return $msg;
    }

    public function staffUpdate(EmployerTicket $ticket, User $staff, array $in): void
    {
        $attrs = [];
        $events = [];
        if (isset($in['status']) && isset(EmployerTicket::STATUSES[$in['status']]) && $in['status'] !== $ticket->status) {
            $attrs += $this->statusAttrs($in['status']);
            $this->addMessage($ticket, null, $staff, 'status', 'เปลี่ยนสถานะเป็น "' . EmployerTicket::STATUSES[$in['status']]['label'] . '"', []);
            $attrs['last_message_at'] = now();
            $attrs['employer_unread'] = true;
            $events[] = 'สถานะ: ' . EmployerTicket::STATUSES[$in['status']]['label'];
        }
        if (array_key_exists('assigned_to', $in) && (int) $in['assigned_to'] !== (int) $ticket->assigned_to) {
            $attrs['assigned_to'] = $in['assigned_to'] ? (int) $in['assigned_to'] : null;
        }
        if (isset($in['priority']) && isset(EmployerTicket::PRIORITIES[$in['priority']])) {
            $attrs['priority'] = $in['priority'];
        }
        if (array_key_exists('staff_unread', $in)) {
            $attrs['staff_unread'] = (bool) $in['staff_unread'];
        }
        if ($attrs) {
            $ticket->forceFill($attrs)->save();
        }
        if ($events) {
            $this->notifyEmployer($ticket, null, implode(' · ', $events));
        }
    }

    public function destroy(EmployerTicket $ticket): void
    {
        foreach ($ticket->files as $f) {
            try {
                Storage::disk($f->disk ?: 'local')->delete($f->path);
            } catch (\Throwable $e) {
            }
        }
        $ticket->files()->delete();
        $ticket->messages()->delete();
        $ticket->labours()->detach();
        $ticket->delete();
    }

    // ------------------------------------------------------------------ auto-close

    public static function autoCloseHours(): int
    {
        return max(0, (int) config('services.tickets.auto_close_hours', 24));
    }

    /** Tickets waiting for the employer (staff spoke last) for longer than the limit. */
    public function autoCloseCandidates()
    {
        $hours = self::autoCloseHours();
        if ($hours <= 0 || ! EmployerTicket::tableReady()) {
            return collect();
        }

        return EmployerTicket::whereIn('status', ['waiting', 'resolved'])->where('last_reply_by', 'staff')
            ->where('last_message_at', '<=', now()->subHours($hours))->orderBy('id')->get();
    }

    /** Close them (status message by "ระบบ", e-mail to the employer). Returns how many were closed. */
    public function autoClose(): int
    {
        $hours = self::autoCloseHours();
        $n = 0;
        foreach ($this->autoCloseCandidates() as $ticket) {
            try {
                DB::transaction(function () use ($ticket, $hours) {
                    EmployerTicketMessage::create(['ticket_id' => $ticket->id, 'kind' => 'status', 'body' => 'ปิดเรื่องอัตโนมัติ เนื่องจากไม่มีการตอบกลับจากนายจ้างภายใน ' . $hours . ' ชั่วโมง', 'created_at' => now()]);
                    $ticket->forceFill(['status' => 'closed', 'closed_at' => now(), 'last_message_at' => now(), 'employer_unread' => true])->save();
                });
                $this->notifyEmployer($ticket, null, 'ปิดเรื่องอัตโนมัติ (ไม่มีการตอบกลับภายใน ' . $hours . ' ชั่วโมง)');
                $n++;
            } catch (\Throwable $e) {
                logger()->warning('Ticket auto-close failed for ' . $ticket->number . ': ' . $e->getMessage());
            }
        }

        return $n;
    }

    /** Safety net when the scheduler is not running: at most once per 10 minutes, from the ticket list pages. */
    public function maybeAutoClose(): void
    {
        if (self::autoCloseHours() <= 0) {
            return;
        }
        try {
            if (! \Illuminate\Support\Facades\Cache::add('tickets.autoclose.ran', 1, 600)) {
                return;
            }
            $this->autoClose();
        } catch (\Throwable $e) {
            logger()->warning('Ticket auto-close (inline) failed: ' . $e->getMessage());
        }
    }

    /** Sidebar badge: tickets with a new employer message. */
    public static function staffUnreadCount(): int
    {
        try {
            return EmployerTicket::tableReady() ? EmployerTicket::where('staff_unread', true)->whereIn('status', EmployerTicket::ACTIVE)->count() : 0;
        } catch (\Throwable $e) {
            return 0;
        }
    }

    // ------------------------------------------------------------------ internals

    /** Disk for attachments: filesystems.ticket_files_disk (R2), local only when R2 has no bucket configured. */
    public static function disk(): string
    {
        $disk = (string) config('filesystems.ticket_files_disk', 'r2');
        if (config("filesystems.disks.{$disk}.driver") === 's3' && ! config("filesystems.disks.{$disk}.bucket")) {
            logger()->warning('Ticket attachments: disk "' . $disk . '" has no bucket configured, storing locally instead');

            return 'local';
        }

        return $disk;
    }

    private function statusAttrs(string $status): array
    {
        return [
            'status' => $status,
            'resolved_at' => $status === 'resolved' ? now() : null,
            'closed_at' => $status === 'closed' ? now() : null,
        ];
    }

    /** @param UploadedFile[] $files */
    private function addMessage(EmployerTicket $ticket, ?CompanyUser $employer, ?User $staff, string $kind, string $body, array $files): EmployerTicketMessage
    {
        $msg = EmployerTicketMessage::create([
            'ticket_id' => $ticket->id,
            'company_user_id' => $employer && ! $employer->isStaff() ? $employer->id : null,
            'user_id' => $staff ? $staff->id : ($employer && $employer->isStaff() ? $employer->staff_user_id : null),
            'kind' => $kind,
            'body' => $body,
            'created_at' => now(),
        ]);
        foreach (array_slice($files, 0, EmployerTicketFile::MAX_FILES) as $file) {
            if (! $file instanceof UploadedFile || ! $file->isValid()) {
                continue;
            }
            $ext = strtolower($file->getClientOriginalExtension() ?: $file->extension() ?: 'bin');
            $path = 'employer-tickets/' . $ticket->id . '/' . Str::uuid() . '.' . $ext;
            $disk = self::disk();
            Storage::disk($disk)->put($path, file_get_contents($file->getRealPath()));
            EmployerTicketFile::create([
                'ticket_id' => $ticket->id, 'message_id' => $msg->id, 'disk' => $disk, 'path' => $path,
                'original_name' => mb_substr($file->getClientOriginalName() ?: ('file.' . $ext), 0, 190),
                'size' => (int) $file->getSize(), 'mime' => $file->getMimeType(), 'created_at' => now(),
            ]);
        }

        return $msg->load('files');
    }

    private function summary(EmployerTicket $t): array
    {
        return [
            'id' => $t->id,
            'number' => $t->number,
            'category' => $t->category,
            'category_label' => $t->categoryLabel(),
            'priority' => $t->priority,
            'priority_label' => $t->priorityLabel(),
            'subject' => $t->subject,
            'status' => $t->status,
            'status_label' => EmployerTicket::STATUSES[$t->status]['employer'] ?? $t->status,
            'status_color' => $t->statusColor(),
            'active' => $t->isActive(),
            'unread' => (bool) $t->employer_unread,
            'opened_by' => $t->openerName(),
            'labour' => $t->labour ? ['id' => (int) $t->labour->labour_id, 'full_name' => trim((string) $t->labour->labour_fullname), 'passport_number' => (string) $t->labour->labour_passport_number] : null,
            'labours' => $t->labourList(),
            'last_reply_by' => $t->last_reply_by,
            'last_message_at' => optional($t->last_message_at)->toIso8601String(),
            'created_at' => optional($t->created_at)->toIso8601String(),
            'resolved_at' => optional($t->resolved_at)->toIso8601String(),
            'closed_at' => optional($t->closed_at)->toIso8601String(),
        ];
    }

    private function message(EmployerTicketMessage $m): array
    {
        return [
            'id' => $m->id,
            'kind' => $m->kind,
            'from' => $m->isStaff() ? 'staff' : 'employer',
            'author' => $m->isStaff() ? 'เจ้าหน้าที่ The Importer 168' : $m->authorName(),
            'body' => $m->body,
            'created_at' => optional($m->created_at)->toIso8601String(),
            'files' => $m->files->map(fn ($f) => $f->toPortal($this->signedUrl($f)))->values()->all(),
        ];
    }

    private function signedUrl(EmployerTicketFile $file): string
    {
        return URL::temporarySignedRoute('portal.ticketFile', now()->addMinutes(self::LINK_MINUTES), ['file' => $file->id]);
    }

    private function notifyStaff(EmployerTicket $ticket, ?EmployerTicketMessage $msg, string $event): void
    {
        $to = array_values(array_filter(array_map('trim', explode(',', (string) config('services.tickets.notify')))));
        if (! $to || ! EmployerAccounts::mailReady()) {
            return;
        }
        try {
            $ticket->loadMissing(['company', 'labour', 'labours']);
            Mail::to($to)->send(new EmployerTicketMail($ticket, $msg, false, route('tickets.show', $ticket->id), $event));
        } catch (\Throwable $e) {
            logger()->warning('Ticket staff mail failed: ' . $e->getMessage());
        }
    }

    private function notifyEmployer(EmployerTicket $ticket, ?EmployerTicketMessage $msg, string $event): void
    {
        $employer = $ticket->employer;
        if (! $employer || $employer->status !== 'enable' || ! EmployerAccounts::mailReady()) {
            return;
        }
        try {
            $ticket->loadMissing(['company', 'labour', 'labours']);
            Mail::to($employer->email)->send(new EmployerTicketMail($ticket, $msg, true, EmployerAccounts::portalUrl('/tickets/' . $ticket->id), $event));
        } catch (\Throwable $e) {
            logger()->warning('Ticket employer mail failed: ' . $e->getMessage());
        }
    }
}
