<?php

namespace App\Http\Controllers\api;

use App\Http\Controllers\Controller;
use App\Models\company\CompanyUser;
use App\Models\company\EmployerAccessLog;
use App\Services\Employer\EmployerAccounts;
use App\Services\Employer\EmployerAuthException;
use App\Services\Employer\EmployerData;
use App\Services\Employer\EmployerReports;
use App\Services\Employer\EmployerTickets;
use App\Models\company\EmployerTicket;
use App\Models\company\EmployerTicketFile;
use Illuminate\Validation\Rule;
use Illuminate\Http\Request;

/**
 * JSON API consumed by the employer portal (employer.importer168.com).
 * Every route needs X-Portal-Key (shared secret); the session routes also need X-Employer-Token
 * (bearer token issued by login, see VerifyEmployerToken).
 */
class EmployerApiController extends Controller
{
    public function __construct(private EmployerAccounts $accounts, private EmployerData $data, private EmployerReports $reports, private EmployerTickets $tickets)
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

        if (! empty($r['two_factor'])) {
            return response()->json(['ok' => true, 'two_factor' => true, 'challenge' => $r['challenge'], 'expires_at' => $r['expires_at']->toIso8601String(), 'email_hint' => $r['email_hint']]);
        }

        return response()->json($this->loginPayload($r));
    }

    /** POST /api/portal/employer/login/verify {challenge, code} */
    public function verifyOtp(Request $request)
    {
        $in = $request->validate(['challenge' => ['required', 'string', 'max:100'], 'code' => ['required', 'string', 'max:10']]);
        try {
            $r = $this->accounts->verifyOtp($in['challenge'], $in['code'], $this->ip($request), $request->header('X-Client-Agent') ?: $request->userAgent());
        } catch (EmployerAuthException $e) {
            return response()->json(['message' => $e->getMessage()], $e->status());
        }

        return response()->json($this->loginPayload($r));
    }

    /** POST /api/portal/employer/login/resend {challenge} */
    public function resendOtp(Request $request)
    {
        $in = $request->validate(['challenge' => ['required', 'string', 'max:100']]);

        return response()->json(['ok' => $this->accounts->resendOtp($in['challenge'])]);
    }

    private function loginPayload(array $r): array
    {
        return [
            'ok' => true,
            'token' => $r['token'],
            'expires_at' => $r['expires_at']->toIso8601String(),
            'user' => $r['user']->toPortal(),
            'company' => $this->data->company($r['user']),
        ];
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

    /** PATCH /api/portal/employer/me {name} */
    public function updateMe(Request $request)
    {
        $user = $this->employer($request);
        if ($user->isStaff()) {
            return response()->json(['message' => 'not_allowed'], 403);
        }
        $in = $request->validate(['name' => ['required', 'string', 'max:150'], 'locale' => ['nullable', 'in:th,en']]);
        $user->name = trim($in['name']);
        if (! empty($in['locale'])) {
            $user->locale = $in['locale'];
        }
        $user->save();
        EmployerAccessLog::record($user, 'profile', null, 'ชื่อ: ' . $user->name, $this->ip($request));

        return response()->json(['ok' => true, 'user' => $user->toPortal()]);
    }

    /** PATCH /api/portal/employer/me/two-factor {enabled, current_password} */
    public function twoFactor(Request $request)
    {
        $user = $this->employer($request);
        if ($user->isStaff()) {
            return response()->json(['message' => 'not_allowed'], 403);
        }
        $in = $request->validate(['enabled' => ['required', 'boolean'], 'current_password' => ['required', 'string']]);
        if (! $in['enabled'] && $user->two_factor_required) {
            return response()->json(['message' => 'two_factor_required'], 422);
        }
        if (! $this->accounts->setTwoFactor($user, (bool) $in['enabled'], $in['current_password'])) {
            return response()->json(['message' => 'current_password_wrong'], 422);
        }

        return response()->json(['ok' => true, 'user' => $user->fresh()->toPortal()]);
    }

    /** GET /api/portal/employer/reports — report builder catalogue (presets, filter options, columns) */
    public function reportCatalog(Request $request)
    {
        return response()->json(['ok' => true] + $this->reports->catalog($this->scoped($request)));
    }

    /** POST /api/portal/employer/reports/count — rows the spec would produce */
    public function reportCount(Request $request)
    {
        $user = $this->scoped($request);
        $spec = $this->reportSpec($request);

        return response()->json(['ok' => true, 'rows' => $this->reports->count($user, $spec), 'max_rows' => EmployerReports::MAX_ROWS]);
    }

    /** POST /api/portal/employer/reports — build the file from a spec (see EmployerReports) */
    public function report(Request $request)
    {
        $user = $this->scoped($request);
        $spec = $this->reportSpec($request);
        try {
            $out = $this->reports->make($user, $spec);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        EmployerAccessLog::record($user, 'report', null, $out['title'] . ' (' . strtoupper($out['format']) . ', ' . $out['rows'] . ' แถว)', $this->ip($request));

        return response()->json(['ok' => true] + $out);
    }

    /** Validate the builder spec: type/preset/title/format, filters, columns, sort. Unknown values are dropped, not refused. */
    private function reportSpec(Request $request): array
    {
        $in = $request->validate([
            'type' => ['nullable', 'string', 'max:20'],
            'preset' => ['nullable', 'string', 'max:20'],
            'title' => ['nullable', 'string', 'max:80'],
            'format' => ['nullable', 'string', \Illuminate\Validation\Rule::in(array_keys(EmployerReports::FORMATS))],
            'filters' => ['nullable', 'array'],
            'filters.status' => ['nullable', 'array'],
            'filters.status.*' => ['string'],
            'filters.nationality' => ['nullable', 'array'],
            'filters.nationality.*' => ['string', 'max:50'],
            'filters.sex' => ['nullable', 'string'],
            'filters.keyword' => ['nullable', 'string', 'max:100'],
            'filters.date_field' => ['nullable', 'string'],
            'filters.date_from' => ['nullable', 'date'],
            'filters.date_to' => ['nullable', 'date'],
            'filters.expiring' => ['nullable', 'array'],
            'filters.expiring.doc' => ['nullable', 'string'],
            'filters.expiring.within' => ['nullable', 'integer', 'min:1', 'max:365'],
            'filters.expired' => ['nullable', 'array'],
            'filters.expired.doc' => ['nullable', 'string'],
            'columns' => ['nullable', 'array', 'max:40'],
            'columns.*' => ['string', 'max:30'],
            'sort' => ['nullable', 'string'],
            'dir' => ['nullable', 'in:asc,desc'],
        ]);

        return $in;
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

    /** GET /api/portal/employer/documents?q=&status=&only_files=&sort=&page= — explorer root: one folder per worker */
    public function documents(Request $request)
    {
        return response()->json(['ok' => true] + $this->data->folders($this->scoped($request), $request->query()));
    }

    /** GET /api/portal/employer/documents/search?q=&type= — files across the company */
    public function searchDocuments(Request $request)
    {
        $user = $this->scoped($request);
        $q = trim((string) $request->query('q', ''));
        $out = $this->data->searchFiles($user, $q, trim((string) $request->query('type', '')), (int) $request->query('limit', 200));
        EmployerAccessLog::record($user, 'list_workers', null, 'ค้นหาไฟล์: ' . ($q !== '' ? $q : '(ทั้งหมด)'), $this->ip($request));

        return response()->json(['ok' => true] + $out);
    }

    /** POST /api/portal/employer/documents/zip {labours[], documents[]} — signed link for a multi-folder zip */
    public function zipSelection(Request $request)
    {
        $user = $this->scoped($request);
        $in = $request->validate([
            'labours' => ['nullable', 'array', 'max:' . \App\Services\DocumentZipService::maxFiles()], 'labours.*' => ['integer'],
            'documents' => ['nullable', 'array', 'max:' . \App\Services\DocumentZipService::maxFiles()], 'documents.*' => ['integer'],
        ]);
        $link = $this->data->zipSelectionLink($user, $in['labours'] ?? [], $in['documents'] ?? []);
        if (! $link) {
            return response()->json(['message' => 'document_not_found'], 404);
        }
        EmployerAccessLog::record($user, 'download', null, 'zip ' . $link['labours'] . ' โฟลเดอร์ + ' . $link['documents'] . ' ไฟล์', $this->ip($request));

        return response()->json(['ok' => true] + $link);
    }

    /** GET /portal-zip-selection?labours=1,2&documents=3,4 (temporary signed URL): streams the selection as one zip. */
    public function zipSelectionStream(Request $request, \App\Services\DocumentZipService $zipper)
    {
        $ids = fn (string $k) => array_values(array_filter(array_map('intval', explode(',', (string) $request->query($k, '')))));
        $labours = $ids('labours') ? \App\Models\labour\LabourModel::with('company')->whereIn('labour_id', $ids('labours'))->get() : collect();
        $documents = $ids('documents') && \App\Models\labour\LabourDocument::tableReady() ? \App\Models\labour\LabourDocument::with('labour.company')->whereIn('id', $ids('documents'))->get() : collect();
        try {
            $entries = $zipper->entries($labours, $documents);
        } catch (\InvalidArgumentException $e) {
            abort(404, $e->getMessage());
        }
        $company = optional($labours->first() ?: optional($documents->first())->labour)->company;

        return $zipper->stream($entries, \App\Services\DocumentZipService::nameFor($labours, $documents, $company ? $company->company_name : null));
    }

    /** POST /api/portal/employer/workers/{id}/zip {keys[]} — signed link that streams the chosen files as one zip */
    public function zipLink(Request $request, int $id)
    {
        $user = $this->scoped($request);
        $in = $request->validate(['keys' => ['required', 'array', 'min:1', 'max:200'], 'keys.*' => ['string', 'max:60']]);
        $link = $this->data->zipLink($user, $id, $in['keys']);
        if (! $link) {
            return response()->json(['message' => 'document_not_found'], 404);
        }
        EmployerAccessLog::record($user, 'download', $id, 'zip ' . $link['files'] . ' ไฟล์', $this->ip($request));

        return response()->json(['ok' => true] + $link);
    }

    /** GET /portal-zip/{labourModel}?keys=a,b (temporary signed URL): streams the files as one zip, no login. */
    public function zip(Request $request, \App\Models\labour\LabourModel $labourModel, \App\Services\DocumentZipService $zipper)
    {
        $keys = array_filter(explode(',', (string) $request->query('keys', '')));
        $documents = collect();
        foreach ($labourModel->documentList() as $doc) {
            if (in_array(\App\Services\Portal\WorkerProfile::documentKey($doc), $keys, true)) {
                $doc->setRelation('labour', $labourModel);
                $documents->push($doc);
            }
        }
        try {
            $entries = $zipper->entries(collect(), $documents);
        } catch (\InvalidArgumentException $e) {
            abort(404, $e->getMessage());
        }

        return $zipper->stream($entries, \App\Services\DocumentZipService::nameFor(collect([$labourModel]), collect()));
    }

    /** GET /portal-report/{file} (temporary signed URL): the Excel / PDF built by report(). */
    public function downloadReport(Request $request, string $file)
    {
        abort_unless(preg_match('/^[a-z]+_[0-9_]+_[a-z0-9]+\.(xlsx|pdf)$/', $file), 404);
        $path = EmployerReports::DIR . '/' . $file;
        abort_unless(\Illuminate\Support\Facades\Storage::disk('local')->exists($path), 404, 'ไฟล์รายงานหมดอายุแล้ว กรุณาสั่งออกรายงานใหม่');
        $name = preg_replace('/[^A-Za-z0-9_.\-]+/', '_', (string) $request->query('name', $file)) ?: $file;

        return \Illuminate\Support\Facades\Storage::disk('local')->download($path, $name);
    }

    // ------------------------------------------------------------------ tickets

    /** GET /api/portal/employer/tickets?status=&category=&q=&page= */
    public function tickets(Request $request)
    {
        $user = $this->scoped($request);
        if (! EmployerTicket::tableReady()) {
            return response()->json(['message' => 'tickets_not_ready'], 503);
        }

        $this->tickets->maybeAutoClose();

        return response()->json(['ok' => true] + $this->tickets->listFor($user, $request->query()));
    }

    /** GET /api/portal/employer/tickets/unread — tickets with a staff reply the employer has not opened (sidebar badge) */
    public function ticketsUnread(Request $request)
    {
        $user = $this->scoped($request);
        $n = EmployerTicket::tableReady() ? EmployerTicket::where('company_id', $user->company_id)->where('employer_unread', true)->count() : 0;

        return response()->json(['ok' => true, 'count' => $n]);
    }

    /** GET /api/portal/employer/tickets/meta — categories, priorities, workers for the new-ticket form */
    public function ticketMeta(Request $request)
    {
        return response()->json(['ok' => true] + $this->tickets->meta($this->scoped($request)));
    }

    /** POST /api/portal/employer/tickets (multipart) {category, priority, subject, body, labour_id?, files[]} */
    public function createTicket(Request $request)
    {
        $user = $this->scoped($request);
        if (! EmployerTicket::tableReady()) {
            return response()->json(['message' => 'tickets_not_ready'], 503);
        }
        $in = $request->validate([
            'category' => ['required', Rule::in(array_keys(EmployerTicket::CATEGORIES))],
            'priority' => ['nullable', Rule::in(array_keys(EmployerTicket::PRIORITIES))],
            'subject' => ['required', 'string', 'max:190'],
            'body' => ['required', 'string', 'max:5000'],
            'labour_id' => ['nullable', 'integer'],
            'labour_ids' => ['nullable', 'array', 'max:100'],
            'labour_ids.*' => ['integer'],
            'files' => ['nullable', 'array', 'max:' . EmployerTicketFile::MAX_FILES],
            'files.*' => ['file', 'max:' . EmployerTicketFile::MAX_KB, 'mimes:' . implode(',', EmployerTicketFile::MIMES)],
        ]);
        try {
            $ticket = $this->tickets->create($user, $in, $request->file('files', []), $this->ip($request));
        } catch (EmployerAuthException $e) {
            return response()->json(['message' => $e->getMessage()], $e->status());
        }

        return response()->json(['ok' => true, 'id' => $ticket->id, 'number' => $ticket->number], 201);
    }

    /** GET /api/portal/employer/tickets/{id} */
    public function ticket(Request $request, int $id)
    {
        $t = $this->tickets->show($this->scoped($request), $id);
        if (! $t) {
            return response()->json(['message' => 'ticket_not_found'], 404);
        }

        return response()->json(['ok' => true, 'ticket' => $t]);
    }

    /** POST /api/portal/employer/tickets/{id}/reply (multipart) {body, files[]} */
    public function replyTicket(Request $request, int $id)
    {
        $user = $this->scoped($request);
        $in = $request->validate([
            'body' => ['required', 'string', 'max:5000'],
            'files' => ['nullable', 'array', 'max:' . EmployerTicketFile::MAX_FILES],
            'files.*' => ['file', 'max:' . EmployerTicketFile::MAX_KB, 'mimes:' . implode(',', EmployerTicketFile::MIMES)],
        ]);
        try {
            $ticket = $this->tickets->reply($user, $id, $in['body'], $request->file('files', []), $this->ip($request));
        } catch (EmployerAuthException $e) {
            return response()->json(['message' => $e->getMessage()], $e->status());
        }
        if (! $ticket) {
            return response()->json(['message' => 'ticket_not_found'], 404);
        }

        return response()->json(['ok' => true, 'status' => $ticket->status]);
    }

    /** POST /api/portal/employer/tickets/{id}/close */
    public function closeTicket(Request $request, int $id)
    {
        $ticket = $this->tickets->closeByEmployer($this->scoped($request), $id, $this->ip($request));
        if (! $ticket) {
            return response()->json(['message' => 'ticket_not_found'], 404);
        }

        return response()->json(['ok' => true, 'status' => $ticket->status]);
    }

    /** GET /portal-ticket-file/{file} (temporary signed URL): one attachment, no login. */
    public function ticketFileStream(EmployerTicketFile $file)
    {
        abort_unless($file->exists(), 404, 'ไม่พบไฟล์แนบ / Attachment not found');

        return $file->response();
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
