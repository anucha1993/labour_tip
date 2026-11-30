<?php

namespace App\Services\Employer;

use App\Models\company\CompanyModel;
use App\Models\company\CompanyUser;
use App\Models\labour\LabourDocument;
use App\Models\labour\LabourModel;
use App\Services\DocumentZipService;
use App\Services\AnalyticsService;
use App\Services\ExpiryService;
use App\Services\Portal\WorkerProfile;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;

/**
 * What an employer may see on the employer portal: only workers of their own company, never internal
 * notes or agency commercial data. Every query here is scoped by the CompanyUser's company_id.
 */
class EmployerData
{
    public const TYPES = ['visa' => 'labour_visa_date_end', 'passport' => 'labour_passport_date_end', 'work' => 'labour_workpremit_date_end', 'ninety' => 'labour_day90_date_end'];
    public const LABELS = ['visa' => ['th' => 'วีซ่า', 'en' => 'Visa'], 'passport' => ['th' => 'หนังสือเดินทาง', 'en' => 'Passport'], 'work' => ['th' => 'ใบอนุญาตทำงาน', 'en' => 'Work Permit'], 'ninety' => ['th' => 'รายงานตัว 90 วัน', 'en' => '90-Day Report']];
    public const SORTS = ['name' => 'labour_fullname', 'passport_end' => 'labour_passport_date_end', 'visa_end' => 'labour_visa_date_end', 'work_end' => 'labour_workpremit_date_end', 'ninety_end' => 'labour_day90_date_end', 'job_start' => 'labour_jobdate_start'];
    public const PER_PAGE_MAX = 100;

    public function __construct(private ExpiryService $expiry, private AnalyticsService $analytics, private WorkerProfile $profile)
    {
    }

    /** Companies a staff member may switch to (name search, working head-count). */
    public function companies(?string $q, int $limit = 50): array
    {
        $counts = DB::table('labour')->selectRaw("company_id, SUM(labour_status_job = 'job') AS working, COUNT(*) AS total")->groupBy('company_id');
        $rows = DB::table('company')
            ->leftJoinSub($counts, 'lc', 'lc.company_id', '=', 'company.company_id')
            ->when($q, fn ($x) => $x->where('company.company_name', 'LIKE', '%' . $q . '%'))
            ->orderBy('company.company_name')
            ->limit(max(1, min(200, $limit)))
            ->get(['company.company_id', 'company.company_name', 'company.company_name_en', 'company.company_status', DB::raw('COALESCE(lc.working, 0) AS working'), DB::raw('COALESCE(lc.total, 0) AS total')]);

        return $rows->map(fn ($r) => ['id' => (int) $r->company_id, 'name' => $r->company_name, 'name_en' => (string) ($r->company_name_en ?? ''), 'status' => $r->company_status, 'working' => (int) $r->working, 'total' => (int) $r->total])->all();
    }

    public function company(CompanyUser $user): array
    {
        if (! $user->company_id) {
            return [];
        }
        $c = $user->company ?: new CompanyModel;

        return [
            'id' => (int) $user->company_id,
            'name' => (string) $c->company_name,
            'name_en' => (string) ($c->company_name_en ?? ''),
            'type' => (string) ($c->company_type ?? ''),
            'tax' => (string) ($c->company_tax ?? ''),
            'phone' => (string) ($c->company_phone ?? ''),
            'email' => (string) ($c->company_email ?? ''),
            'contact_sale' => (string) ($c->company_contact_sale ?? ''),
        ];
    }

    /** Head-line numbers, expiring / overdue per document type and the next months' renewal workload. */
    public function dashboard(CompanyUser $user): array
    {
        $company = (int) $user->company_id;
        $thresholds = $this->expiry->thresholds();
        $today = Carbon::today()->toDateString();

        $row = DB::table('labour')->where('company_id', $company)->selectRaw("
            COUNT(*) AS total,
            SUM(labour_status_job = 'job') AS job,
            SUM(labour_status_job = 'resign') AS resign,
            SUM(labour_status_job = 'escape') AS esc,
            SUM(labour_status_job = 'job' AND labour_jobdate_start >= ?) AS joined_30
        ", [Carbon::today()->subDays(30)->toDateString()])->first();

        $selects = [];
        $bindings = [];
        foreach (self::TYPES as $type => $column) {
            $cut = Carbon::today()->addDays($thresholds[$type] ?? 30)->toDateString();
            $selects[] = "SUM(`$column` IS NOT NULL AND `$column` BETWEEN ? AND ?) AS `soon_$type`";
            $bindings[] = $today;
            $bindings[] = $cut;
            $selects[] = "SUM(`$column` IS NOT NULL AND `$column` < ?) AS `over_$type`";
            $bindings[] = $today;
        }
        $docs = DB::table('labour')->where('company_id', $company)->where('labour_status_job', 'job')->selectRaw(implode(', ', $selects), $bindings)->first();

        $expiring = [];
        $overdue = [];
        foreach (self::TYPES as $type => $column) {
            $expiring[$type] = ['label' => self::LABELS[$type], 'within_days' => (int) ($thresholds[$type] ?? 30), 'count' => (int) $docs->{'soon_' . $type}];
            $overdue[$type] = ['label' => self::LABELS[$type], 'count' => (int) $docs->{'over_' . $type}];
        }

        return [
            'company' => $this->company($user),
            'summary' => [
                'total' => (int) $row->total,
                'job' => (int) $row->job,
                'resign' => (int) $row->resign,
                'escape' => (int) $row->esc,
                'joined_30' => (int) $row->joined_30,
            ],
            'expiring' => $expiring,
            'expiring_total' => array_sum(array_column($expiring, 'count')),
            'overdue' => $overdue,
            'overdue_total' => array_sum(array_column($overdue, 'count')),
            'timeline' => $this->analytics->timeline($company, 6),
            'generated_at' => now()->toIso8601String(),
        ];
    }

    /**
     * Paginated worker list. Filters: q, status (job|resign|escape|all), expiring (type) + within (days),
     * expired (type), sort (see SORTS) + dir, page, per_page.
     */
    /**
     * Paginated worker list. Filters (same set as the report builder): q, status (job|resign|escape|all),
     * nationality[] (codes), sex, date_field + date_from/date_to (EmployerReports::DATE_FIELDS keys),
     * expiring (type|all) + within (days), expired (type|all), sort (see SORTS) + dir, page, per_page.
     */
    public function workers(CompanyUser $user, array $f): array
    {
        $thresholds = $this->expiry->thresholds();
        $q = LabourModel::query()->where('company_id', $user->company_id);

        $status = $f['status'] ?? 'job';
        if (in_array($status, ['job', 'resign', 'escape'], true)) {
            $q->where('labour_status_job', $status);
        }
        if (($kw = trim((string) ($f['q'] ?? ''))) !== '') {
            $like = '%' . $kw . '%';
            $q->where(fn (Builder $w) => $w->where('labour_fullname', 'LIKE', $like)->orWhere('labour_passport_number', 'LIKE', $like)->orWhere('labour_workpremit_number', 'LIKE', $like)->orWhere('labour_visa_number', 'LIKE', $like)->orWhere('labour_labour_number', 'LIKE', $like));
        }
        $nat = array_values(array_filter((array) ($f['nationality'] ?? []), fn ($v) => is_string($v) && $v !== ''));
        if ($nat) {
            $q->whereIn(DB::raw("COALESCE(NULLIF(labour_nationality, ''), '-')"), $nat);
        }
        if (in_array($f['sex'] ?? '', ['male', 'female'], true)) {
            $q->where('labour_sex', $f['sex']);
        }
        if (isset(EmployerReports::DATE_FIELDS[$f['date_field'] ?? ''])) {
            $column = EmployerReports::DATE_FIELDS[$f['date_field']][1];
            $from = $this->isoDate($f['date_from'] ?? null);
            $to = $this->isoDate($f['date_to'] ?? null);
            if ($from) {
                $q->where($column, '>=', $from);
            }
            if ($to) {
                $q->where($column, '<=', $to);
            }
            if ($from || $to) {
                $q->whereNotNull($column);
            }
        }
        $today = Carbon::today()->toDateString();
        $expiring = $f['expiring'] ?? '';
        if ($expiring === 'all' || isset(self::TYPES[$expiring])) {
            $within = isset($f['within']) && is_numeric($f['within']) ? max(1, min(365, (int) $f['within'])) : null;
            $types = $expiring === 'all' ? array_keys(self::TYPES) : [$expiring];
            $q->where(function (Builder $w) use ($types, $within, $thresholds, $today) {
                foreach ($types as $t) {
                    $column = self::TYPES[$t];
                    $cut = Carbon::today()->addDays($within ?? ($thresholds[$t] ?? 30))->toDateString();
                    $w->orWhere(fn (Builder $x) => $x->whereNotNull($column)->whereBetween($column, [$today, $cut]));
                }
            });
        }
        $expired = $f['expired'] ?? '';
        if ($expired === 'all' || isset(self::TYPES[$expired])) {
            $types = $expired === 'all' ? array_keys(self::TYPES) : [$expired];
            $q->where(function (Builder $w) use ($types, $today) {
                foreach ($types as $t) {
                    $column = self::TYPES[$t];
                    $w->orWhere(fn (Builder $x) => $x->whereNotNull($column)->where($column, '<', $today));
                }
            });
        }
        $sort = self::SORTS[$f['sort'] ?? 'name'] ?? 'labour_fullname';
        $dir = ($f['dir'] ?? 'asc') === 'desc' ? 'desc' : 'asc';
        $q->orderBy($sort, $dir)->orderBy('labour_fullname');

        $perPage = max(1, min(self::PER_PAGE_MAX, (int) ($f['per_page'] ?? 25)));
        $page = max(1, (int) ($f['page'] ?? 1));
        $total = (clone $q)->count();
        $rows = $q->offset(($page - 1) * $perPage)->limit($perPage)->get();

        return [
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
            'last_page' => max(1, (int) ceil($total / $perPage)),
            'thresholds' => $thresholds,
            'facets' => $this->facets((int) $user->company_id),
            'workers' => $rows->map(fn (LabourModel $l) => $this->row($l, $thresholds))->values()->all(),
        ];
    }

    /** Filter options of this company: nationalities with counts, head-count per status. */
    public function facets(int $company): array
    {
        $nat = DB::table('labour')->leftJoin('nationality', 'nationality.code', '=', 'labour.labour_nationality')
            ->where('labour.company_id', $company)
            ->selectRaw("COALESCE(NULLIF(labour.labour_nationality, ''), '-') AS code, COALESCE(nationality.name_th, labour.labour_nationality) AS name, COUNT(*) AS n")
            ->groupBy('code', 'name')->orderByDesc('n')->get()
            ->map(fn ($r) => ['code' => $r->code, 'name' => $r->name ?: $r->code, 'count' => (int) $r->n])->all();
        $status = DB::table('labour')->where('company_id', $company)->selectRaw('labour_status_job AS s, COUNT(*) AS n')->groupBy('s')->pluck('n', 's');

        return [
            'nationalities' => $nat,
            'status_counts' => ['job' => (int) ($status['job'] ?? 0), 'resign' => (int) ($status['resign'] ?? 0), 'escape' => (int) ($status['escape'] ?? 0), 'all' => (int) $status->sum()],
            'date_fields' => array_map(fn ($d) => $d[0], EmployerReports::DATE_FIELDS),
        ];
    }

    private function isoDate($v): ?string
    {
        if (! is_string($v) || $v === '') {
            return null;
        }
        try {
            return Carbon::parse($v)->toDateString();
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** One worker of this company (null when it belongs to someone else). Same JSON as the worker portal. */
    public function worker(CompanyUser $user, int $labourId): ?array
    {
        $labour = LabourModel::where('labour_id', $labourId)->where('company_id', $user->company_id)->first();
        if (! $labour) {
            return null;
        }
        $data = $this->profile->make($labour);
        unset($data['agency']); // commercial detail, not for employers
        // Signed preview links (same 15 min as the other links) so the portal can draw thumbnails / previews
        // without one API call per file.
        $expires = now()->addMinutes(WorkerProfile::LINK_MINUTES);
        foreach ($data['documents'] as &$doc) {
            $doc['preview_url'] = URL::temporarySignedRoute('portal.file', $expires, ['labourModel' => $labour->labour_id, 'key' => $doc['key']]);
        }
        unset($doc);

        return $data;
    }

    /**
     * Signed URL (15 min) that streams the chosen documents of one worker as a zip. Keys not belonging to
     * the worker are dropped; null when nothing is left or the worker is not this employer's.
     *
     * @return array{url:string, files:int, file_name:string, expires_at:string}|null
     */
    public function zipLink(CompanyUser $user, int $labourId, array $keys): ?array
    {
        $labour = LabourModel::where('labour_id', $labourId)->where('company_id', $user->company_id)->first();
        if (! $labour) {
            return null;
        }
        $valid = [];
        foreach ($labour->documentList() as $doc) {
            $k = WorkerProfile::documentKey($doc);
            if (in_array($k, $keys, true) && $doc->exists()) {
                $valid[] = $k;
            }
        }
        if (! $valid) {
            return null;
        }
        $expires = now()->addMinutes(WorkerProfile::LINK_MINUTES);
        $name = \App\Services\DocumentZipService::nameFor(collect([$labour]), collect()) . '.zip';

        return [
            'url' => URL::temporarySignedRoute('portal.zip', $expires, ['labourModel' => $labour->labour_id, 'keys' => implode(',', $valid)]),
            'files' => count($valid),
            'file_name' => $name,
            'expires_at' => $expires->toIso8601String(),
        ];
    }

    /**
     * Document explorer root: one folder per worker (file count + size), paginated, with company totals.
     * q matches the worker's name / passport. Legacy files (labour_file_*) count as files but have no size.
     */
    public function folders(CompanyUser $user, array $f): array
    {
        $company = (int) $user->company_id;
        $ready = LabourDocument::tableReady();
        $q = LabourModel::query()->where('company_id', $company);
        if (($kw = trim((string) ($f['q'] ?? ''))) !== '') {
            $like = '%' . $kw . '%';
            $q->where(fn (Builder $w) => $w->where('labour_fullname', 'LIKE', $like)->orWhere('labour_passport_number', 'LIKE', $like));
        }
        $status = $f['status'] ?? 'all';
        if (in_array($status, ['job', 'resign', 'escape'], true)) {
            $q->where('labour_status_job', $status);
        }
        if ($ready) {
            $q->withCount('documents')->withSum('documents', 'size');
        }
        $legacy = "(labour_file_passport IS NOT NULL AND labour_file_passport <> '') + (labour_file_visa IS NOT NULL AND labour_file_visa <> '') + (labour_file_work IS NOT NULL AND labour_file_work <> '')";
        $q->selectRaw('labour.*, (' . $legacy . ') AS legacy_files');
        if (! empty($f['only_files'])) {
            $q->where(function (Builder $w) use ($ready, $legacy) {
                $w->whereRaw('(' . $legacy . ') > 0');
                if ($ready) {
                    $w->orWhereExists(fn ($s) => $s->selectRaw('1')->from('labour_documents')->whereColumn('labour_documents.labour_id', 'labour.labour_id'));
                }
            });
        }
        $sort = ($f['sort'] ?? 'name') === 'files' ? 'files' : 'name';
        if ($sort === 'files' && $ready) {
            $q->orderByDesc('documents_count');
        }
        $q->orderBy('labour_fullname');

        $perPage = max(1, min(200, (int) ($f['per_page'] ?? 60)));
        $page = max(1, (int) ($f['page'] ?? 1));
        $total = (clone $q)->count();
        $rows = $q->offset(($page - 1) * $perPage)->limit($perPage)->get();

        $stats = $ready
            ? DB::table('labour_documents')->join('labour', 'labour.labour_id', '=', 'labour_documents.labour_id')->where('labour.company_id', $company)->selectRaw('COUNT(*) AS files, COALESCE(SUM(labour_documents.size), 0) AS bytes')->first()
            : (object) ['files' => 0, 'bytes' => 0];
        $legacyTotal = (int) DB::table('labour')->where('company_id', $company)->selectRaw('COALESCE(SUM(' . $legacy . '), 0) AS n')->value('n');
        $types = $ready
            ? DB::table('labour_documents')->join('labour', 'labour.labour_id', '=', 'labour_documents.labour_id')->where('labour.company_id', $company)->selectRaw('labour_documents.name AS name, COUNT(*) AS n')->groupBy('labour_documents.name')->orderByDesc('n')->limit(20)->get()->map(fn ($r) => ['name' => $r->name, 'count' => (int) $r->n])->all()
            : [];

        return [
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
            'last_page' => max(1, (int) ceil($total / $perPage)),
            'stats' => ['workers' => (int) DB::table('labour')->where('company_id', $company)->count(), 'files' => (int) $stats->files + $legacyTotal, 'bytes' => (int) $stats->bytes, 'bytes_text' => DocumentZipService::human((int) $stats->bytes), 'types' => $types],
            'zip_max_files' => DocumentZipService::maxFiles(),
            'zip_max_bytes' => DocumentZipService::maxBytes(),
            'folders' => $rows->map(function (LabourModel $l) use ($ready) {
                $files = ($ready ? (int) $l->documents_count : 0) + (int) $l->legacy_files;
                $bytes = $ready ? (int) ($l->documents_sum_size ?? 0) : 0;

                return [
                    'id' => (int) $l->labour_id,
                    'full_name' => trim(trim((string) $l->labour_prefix) . ' ' . trim((string) $l->labour_fullname)),
                    'name' => trim((string) $l->labour_fullname),
                    'passport_number' => (string) $l->labour_passport_number,
                    'status' => ['job' => (string) $l->labour_status_job, 'label_th' => status_job_label($l->labour_status_job)],
                    'files' => $files,
                    'bytes' => $bytes,
                    'bytes_text' => $bytes ? DocumentZipService::human($bytes) : '-',
                    'photo_url' => $l->hasPhoto() ? URL::temporarySignedRoute('portal.file', now()->addMinutes(WorkerProfile::LINK_MINUTES), ['labourModel' => $l->labour_id, 'key' => 'photo']) : null,
                ];
            })->values()->all(),
        ];
    }

    /** Files of the whole company matching q (document name, file name, worker name / passport), newest first. */
    public function searchFiles(CompanyUser $user, string $q, string $type = '', int $limit = 200): array
    {
        if (! LabourDocument::tableReady()) {
            return ['total' => 0, 'files' => []];
        }
        $query = LabourDocument::query()->with('labour')
            ->whereHas('labour', fn ($l) => $l->where('company_id', $user->company_id))
            ->when($type !== '', fn ($x) => $x->where('name', $type));
        if (($kw = trim($q)) !== '') {
            $like = '%' . $kw . '%';
            $query->where(fn ($w) => $w->where('name', 'LIKE', $like)->orWhere('original_name', 'LIKE', $like)
                ->orWhereHas('labour', fn ($l) => $l->where('labour_fullname', 'LIKE', $like)->orWhere('labour_passport_number', 'LIKE', $like)));
        }
        $total = (clone $query)->count();
        $rows = $query->orderByDesc('id')->limit(max(1, min(500, $limit)))->get();

        return [
            'total' => $total,
            'files' => $rows->map(fn (LabourDocument $d) => [
                'key' => WorkerProfile::documentKey($d),
                'id' => (int) $d->id,
                'name' => (string) $d->name,
                'file_name' => $d->fileName(),
                'ext' => $d->extension(),
                'is_image' => $d->isImage(),
                'size' => (int) $d->size,
                'size_text' => $d->humanSize(),
                'updated_at' => optional($d->updated_at)->toIso8601String(),
                'labour' => ['id' => (int) $d->labour_id, 'full_name' => trim(trim((string) optional($d->labour)->labour_prefix) . ' ' . trim((string) optional($d->labour)->labour_fullname)), 'passport_number' => (string) optional($d->labour)->labour_passport_number],
            ])->values()->all(),
        ];
    }

    /**
     * Signed URL that streams whole worker folders and/or single files as one zip (folder per worker when
     * more than one). Anything outside the company is dropped; null when nothing is left.
     */
    public function zipSelectionLink(CompanyUser $user, array $labourIds, array $documentIds): ?array
    {
        $labours = $labourIds ? LabourModel::where('company_id', $user->company_id)->whereIn('labour_id', array_map('intval', $labourIds))->pluck('labour_id')->all() : [];
        $documents = $documentIds && LabourDocument::tableReady()
            ? LabourDocument::whereIn('id', array_map('intval', $documentIds))->whereHas('labour', fn ($l) => $l->where('company_id', $user->company_id))->pluck('id')->all()
            : [];
        if (! $labours && ! $documents) {
            return null;
        }
        $expires = now()->addMinutes(WorkerProfile::LINK_MINUTES);

        return [
            'url' => URL::temporarySignedRoute('portal.zipSelection', $expires, ['labours' => implode(',', $labours), 'documents' => implode(',', $documents)]),
            'labours' => count($labours),
            'documents' => count($documents),
            'expires_at' => $expires->toIso8601String(),
        ];
    }

    public function documentLink(CompanyUser $user, int $labourId, string $key): ?array
    {
        $labour = LabourModel::where('labour_id', $labourId)->where('company_id', $user->company_id)->first();

        return $labour ? $this->profile->documentLink($labour, $key) : null;
    }

    private ?array $nationalities = null;

    private function nationalityName($code): string
    {
        if ($this->nationalities === null) {
            try {
                $this->nationalities = DB::table('nationality')->pluck('name_th', 'code')->all();
            } catch (\Throwable $e) {
                $this->nationalities = [];
            }
        }

        return $this->nationalities[$code] ?? ucfirst((string) $code);
    }

    private function row(LabourModel $l, array $thresholds): array
    {
        $date = fn ($end, string $type) => [
            'date' => is_blank_date($end) ? null : Carbon::parse($end)->toDateString(),
            'text' => fmt_date($end),
            'days_left' => days_left($end),
            'level' => days_left_level($end, $thresholds[$type] ?? 30),
        ];

        return [
            'id' => (int) $l->labour_id,
            'full_name' => trim(trim((string) $l->labour_prefix) . ' ' . trim((string) $l->labour_fullname)),
            'name' => trim((string) $l->labour_fullname),
            'passport_number' => (string) $l->labour_passport_number,
            'nationality' => (string) $l->labour_nationality,
            'nationality_th' => $this->nationalityName($l->labour_nationality),
            'sex' => (string) $l->labour_sex,
            'sex_label' => sex_label($l->labour_sex),
            'status' => ['job' => (string) $l->labour_status_job, 'label_th' => status_job_label($l->labour_status_job), 'label_en' => WorkerProfile::STATUS_JOB_EN[$l->labour_status_job] ?? '-'],
            'job_date_start' => is_blank_date($l->labour_jobdate_start) ? null : Carbon::parse($l->labour_jobdate_start)->toDateString(),
            'job_date_start_text' => fmt_date($l->labour_jobdate_start),
            'passport' => $date($l->labour_passport_date_end, 'passport'),
            'visa' => $date($l->labour_visa_date_end, 'visa'),
            'work_permit' => ['number' => (string) $l->labour_workpremit_number] + $date($l->labour_workpremit_date_end, 'work'),
            'ninety_day' => $date($l->labour_day90_date_end, 'ninety'),
            'photo_url' => $l->hasPhoto() ? URL::temporarySignedRoute('portal.file', now()->addMinutes(WorkerProfile::LINK_MINUTES), ['labourModel' => $l->labour_id, 'key' => 'photo']) : null,
        ];
    }
}
