<?php

namespace App\Services\Employer;

use App\Exports\EmployerReportExport;
use App\Models\company\CompanyUser;
use App\Services\Ai\LabourQueryService;
use App\Services\AnalyticsService;
use App\Services\ExpiryService;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Facades\Excel;
use Mpdf\Mpdf;

/**
 * Excel / PDF reports an employer builds on the employer portal — always limited to one company.
 *
 * One report = a spec: filters (status, nationality, sex, any date field + range, expiring / expired
 * documents, keyword), the columns wanted (in order), a sort, and the format. The five presets are just
 * ready-made specs. "monthly" is the one special type (a 12-month head-count table).
 *
 * Files are written to storage/app/employer-reports and served through a signed URL (route portal.report,
 * 15 minutes); anything older than a day is deleted on the next report.
 */
class EmployerReports
{
    public const DIR = 'employer-reports';
    public const LINK_MINUTES = 15;
    public const MAX_ROWS = 5000;

    public const FORMATS = ['xlsx' => 'Excel', 'pdf' => 'PDF'];
    public const DOCS = ['visa' => 'วีซ่า', 'passport' => 'หนังสือเดินทาง', 'work' => 'ใบอนุญาตทำงาน', 'ninety' => 'รายงานตัว 90 วัน'];
    public const STATUSES = ['job' => 'ทำงานอยู่', 'resign' => 'ลาออก', 'escape' => 'หลบหนี'];
    public const SEXES = ['male' => 'ชาย', 'female' => 'หญิง'];

    /** Date fields a filter / sort may use: key => [label, column]. */
    public const DATE_FIELDS = [
        'passport_end' => ['วันหมดอายุหนังสือเดินทาง', 'labour_passport_date_end'],
        'visa_end' => ['วันหมดอายุวีซ่า', 'labour_visa_date_end'],
        'work_end' => ['วันหมดอายุใบอนุญาตทำงาน', 'labour_workpremit_date_end'],
        'ninety_end' => ['วันครบกำหนดรายงานตัว 90 วัน', 'labour_day90_date_end'],
        'visa_in' => ['วันที่เดินทางเข้ามา', 'labour_visa_date_in'],
        'job_start' => ['วันที่เริ่มงาน', 'labour_jobdate_start'],
        'birthday' => ['วันเกิด', 'labour_birthday'],
        'resign_date' => ['วันที่ลาออก', 'labour_resing_date'],
        'escape_date' => ['วันที่หลบหนี', 'labour_escape_date'],
    ];

    /** Columns an employer may put in a report (subset of LabourQueryService::columns(), no agency / internal notes). */
    public const COLUMNS = [
        'no', 'labour_number', 'labour_labour_number', 'prefix', 'fullname', 'sex', 'nationality', 'birthday', 'age',
        'passport_number', 'passport_date_start', 'passport_date_end', 'passport_days_left',
        'visa_number', 'visa_date_in', 'visa_date_start', 'visa_date_end', 'visa_days_left',
        'workpermit_number', 'workpermit_date_start', 'workpermit_date_end', 'workpermit_days_left',
        'day90_date_start', 'day90_date_end', 'day90_days_left', 'tm_number',
        'jobdate_start', 'tenure', 'status_job', 'resign_date', 'escape_date', 'docs_due',
    ];
    public const DEFAULT_COLUMNS = ['no', 'prefix', 'fullname', 'sex', 'nationality', 'passport_number', 'passport_date_end', 'visa_date_end', 'workpermit_date_end', 'day90_date_end', 'jobdate_start', 'status_job'];

    public const SORTS = ['fullname' => 'ชื่อ-สกุล', 'passport_end' => 'วันหมดอายุหนังสือเดินทาง', 'visa_end' => 'วันหมดอายุวีซ่า', 'work_end' => 'วันหมดอายุใบอนุญาตทำงาน', 'ninety_end' => 'วันครบกำหนด 90 วัน', 'job_start' => 'วันที่เริ่มงาน', 'birthday' => 'วันเกิด'];

    public function __construct(private ExpiryService $expiry, private AnalyticsService $analytics)
    {
    }

    /** Everything the portal's report builder needs: presets, filter options, columns, formats. */
    public function catalog(CompanyUser $user): array
    {
        $all = LabourQueryService::columns();
        $columns = [];
        foreach (self::COLUMNS as $c) {
            $columns[] = ['key' => $c, 'label' => self::extraColumns()[$c][0] ?? $all[$c][0]];
        }
        $nationalities = DB::table('labour')->leftJoin('nationality', 'nationality.code', '=', 'labour.labour_nationality')
            ->where('labour.company_id', $user->company_id)
            ->selectRaw("COALESCE(NULLIF(labour.labour_nationality, ''), '-') AS code, COALESCE(nationality.name_th, labour.labour_nationality) AS name, COUNT(*) AS n")
            ->groupBy('code', 'name')->orderByDesc('n')->get()
            ->map(fn ($r) => ['code' => $r->code, 'name' => $r->name ?: $r->code, 'count' => (int) $r->n])->all();
        $thresholds = $this->expiry->thresholds();

        return [
            'presets' => self::presets($thresholds),
            'filters' => [
                'statuses' => self::STATUSES,
                'sexes' => self::SEXES,
                'nationalities' => $nationalities,
                'date_fields' => array_map(fn ($f) => $f[0], self::DATE_FIELDS),
                'docs' => self::DOCS,
                'thresholds' => $thresholds,
            ],
            'columns' => $columns,
            'default_columns' => self::DEFAULT_COLUMNS,
            'sorts' => self::SORTS,
            'formats' => self::FORMATS,
            'max_rows' => self::MAX_ROWS,
        ];
    }

    /** The ready-made reports: a name + the spec they fill into the builder. */
    public static function presets(array $thresholds): array
    {
        return [
            ['key' => 'workers', 'label' => 'รายชื่อแรงงานที่ทำงานอยู่', 'desc' => 'ทุกคนที่ทำงานอยู่ พร้อมเลขเอกสารและวันหมดอายุ', 'spec' => ['filters' => ['status' => ['job']], 'columns' => self::DEFAULT_COLUMNS, 'sort' => 'fullname', 'dir' => 'asc']],
            ['key' => 'expiring', 'label' => 'เอกสารใกล้หมดอายุ', 'desc' => 'ทำงานอยู่และมีเอกสารใดก็ตามจะหมดภายในระยะเตือน', 'spec' => ['filters' => ['status' => ['job'], 'expiring' => ['doc' => 'all', 'within' => null]], 'columns' => ['no', 'prefix', 'fullname', 'docs_due', 'passport_number', 'nationality', 'passport_date_end', 'visa_date_end', 'workpermit_date_end', 'day90_date_end'], 'sort' => 'visa_end', 'dir' => 'asc']],
            ['key' => 'expired', 'label' => 'เอกสารหมดอายุแล้ว', 'desc' => 'ทำงานอยู่แต่เอกสารหมดอายุไปแล้ว', 'spec' => ['filters' => ['status' => ['job'], 'expired' => ['doc' => 'all']], 'columns' => ['no', 'prefix', 'fullname', 'docs_due', 'passport_number', 'nationality', 'passport_date_end', 'visa_date_end', 'workpermit_date_end', 'day90_date_end'], 'sort' => 'fullname', 'dir' => 'asc']],
            ['key' => 'ninety', 'label' => 'ตารางรายงานตัว 90 วัน', 'desc' => 'ครบกำหนดตั้งแต่ 30 วันที่ผ่านมาถึง 90 วันข้างหน้า', 'spec' => ['filters' => ['status' => ['job'], 'date_field' => 'ninety_end', 'date_from' => Carbon::today()->subDays(30)->toDateString(), 'date_to' => Carbon::today()->addDays(90)->toDateString()], 'columns' => ['no', 'prefix', 'fullname', 'passport_number', 'nationality', 'day90_date_start', 'day90_date_end', 'day90_days_left', 'tm_number'], 'sort' => 'ninety_end', 'dir' => 'asc']],
            ['key' => 'resigned', 'label' => 'ลาออก / หลบหนี 12 เดือน', 'desc' => 'คนที่พ้นสภาพในรอบ 12 เดือน', 'spec' => ['filters' => ['status' => ['resign', 'escape'], 'date_field' => 'job_start'], 'columns' => ['no', 'prefix', 'fullname', 'passport_number', 'nationality', 'jobdate_start', 'tenure', 'status_job', 'resign_date', 'escape_date'], 'sort' => 'fullname', 'dir' => 'asc']],
            ['key' => 'monthly', 'label' => 'สรุปกำลังคนรายเดือน', 'desc' => 'เข้าใหม่ ลาออก หลบหนี และคนทำงาน ณ สิ้นเดือน 12 เดือนย้อนหลัง (ตารางสรุป ไม่ใช่รายชื่อ)', 'spec' => ['type' => 'monthly']],
        ];
    }

    /** Row count for the builder's live preview. */
    public function count(CompanyUser $user, array $spec): int
    {
        if (($spec['type'] ?? '') === 'monthly') {
            return 13;
        }

        return (int) $this->query((int) $user->company_id, (array) ($spec['filters'] ?? []))->count();
    }

    /**
     * Build the file. Returns title, rows, file_name, url, expires_at.
     *
     * @throws \InvalidArgumentException for an unknown format
     */
    public function make(CompanyUser $user, array $spec): array
    {
        $format = (string) ($spec['format'] ?? 'xlsx');
        if (! isset(self::FORMATS[$format])) {
            throw new \InvalidArgumentException('unknown_format');
        }
        $company = (string) optional($user->company)->company_name;
        if (($spec['type'] ?? '') === 'monthly') {
            [$title, $headings, $rows, $subtitle] = $this->monthly((int) $user->company_id);
            $type = 'monthly';
        } else {
            [$title, $headings, $rows, $subtitle] = $this->custom((int) $user->company_id, $spec);
            $type = (string) ($spec['preset'] ?? 'custom');
        }
        $title = $company . ' – ' . $title;

        $name = preg_replace('/[^a-z]/', '', strtolower($type)) . '_' . now()->format('Ymd_His') . '_' . Str::lower(Str::random(6)) . '.' . $format;
        $path = self::DIR . '/' . $name;
        if ($format === 'xlsx') {
            Excel::store(new EmployerReportExport($headings, $rows, mb_substr($title, 0, 31)), $path, 'local');
        } else {
            Storage::disk('local')->put($path, $this->pdf($title, $subtitle, $headings, $rows));
        }
        $this->cleanup();
        $expires = now()->addMinutes(self::LINK_MINUTES);
        $download = $type . '_' . now()->format('Ymd_Hi') . '.' . $format;

        return [
            'type' => $type,
            'format' => $format,
            'title' => $title,
            'rows' => count($rows),
            'truncated' => count($rows) >= self::MAX_ROWS,
            'file_name' => $download,
            'url' => URL::temporarySignedRoute('portal.report', $expires, ['file' => $name, 'name' => $download]),
            'expires_at' => $expires->toIso8601String(),
        ];
    }

    // ------------------------------------------------------------------ custom (filters + columns)

    private function custom(int $company, array $spec): array
    {
        $filters = (array) ($spec['filters'] ?? []);
        $q = $this->query($company, $filters);

        $sortKey = isset(self::SORTS[$spec['sort'] ?? '']) ? $spec['sort'] : 'fullname';
        $dir = ($spec['dir'] ?? 'asc') === 'desc' ? 'desc' : 'asc';
        $q->orderBy($sortKey === 'fullname' ? 'labour.labour_fullname' : 'labour.' . self::DATE_FIELDS[$sortKey][1], $dir)->orderBy('labour.labour_fullname');

        $cols = array_values(array_filter((array) ($spec['columns'] ?? []), fn ($c) => in_array($c, self::COLUMNS, true)));
        if (! $cols) {
            $cols = self::DEFAULT_COLUMNS;
        }
        if (! in_array('no', $cols, true)) {
            array_unshift($cols, 'no');
        }
        $rows = $q->limit(self::MAX_ROWS)->get();

        return [(string) ($spec['title'] ?? 'รายงานแรงงาน') ?: 'รายงานแรงงาน', $this->headings($cols), $this->format($rows, $cols, $filters), $this->describe($filters) . ' · ข้อมูล ณ ' . fmt_datetime(now())];
    }

    /** The filtered query — everything is scoped to the company. */
    private function query(int $company, array $f): Builder
    {
        $today = Carbon::today()->toDateString();
        $thresholds = $this->expiry->thresholds();
        $q = DB::table('labour')
            ->leftJoin('nationality', 'nationality.code', '=', 'labour.labour_nationality')
            ->select('labour.*', 'nationality.name_th as nationality_name')
            ->where('labour.company_id', $company);

        $statuses = array_values(array_intersect((array) ($f['status'] ?? []), array_keys(self::STATUSES)));
        if ($statuses) {
            $q->whereIn('labour.labour_status_job', $statuses);
        }
        $nat = array_values(array_filter((array) ($f['nationality'] ?? []), fn ($v) => is_string($v) && $v !== ''));
        if ($nat) {
            $q->whereIn(DB::raw("COALESCE(NULLIF(labour.labour_nationality, ''), '-')"), $nat);
        }
        if (isset(self::SEXES[$f['sex'] ?? ''])) {
            $q->where('labour.labour_sex', $f['sex'] === 'male' ? 'male' : 'female');
        }
        if (($kw = trim((string) ($f['keyword'] ?? ''))) !== '') {
            $like = '%' . $kw . '%';
            $q->where(fn ($w) => $w->where('labour.labour_fullname', 'LIKE', $like)->orWhere('labour.labour_passport_number', 'LIKE', $like)->orWhere('labour.labour_workpremit_number', 'LIKE', $like)->orWhere('labour.labour_visa_number', 'LIKE', $like)->orWhere('labour.labour_labour_number', 'LIKE', $like));
        }
        if (isset(self::DATE_FIELDS[$f['date_field'] ?? ''])) {
            $col = 'labour.' . self::DATE_FIELDS[$f['date_field']][1];
            $from = $this->date($f['date_from'] ?? null);
            $to = $this->date($f['date_to'] ?? null);
            if ($from) {
                $q->where($col, '>=', $from);
            }
            if ($to) {
                $q->where($col, '<=', $to);
            }
            if ($from || $to) {
                $q->whereNotNull($col);
            }
        }
        $exp = $f['expiring'] ?? null;
        if (is_array($exp) && ($exp['doc'] ?? '') !== '') {
            $within = isset($exp['within']) && is_numeric($exp['within']) ? max(1, min(365, (int) $exp['within'])) : null;
            $docs = $exp['doc'] === 'all' ? array_keys(self::DOCS) : (isset(self::DOCS[$exp['doc']]) ? [$exp['doc']] : []);
            if ($docs) {
                $q->where(function ($w) use ($docs, $within, $thresholds, $today) {
                    foreach ($docs as $t) {
                        $col = 'labour.' . ExpiryService::TYPES[$t];
                        $cut = Carbon::today()->addDays($within ?? ($thresholds[$t] ?? 30))->toDateString();
                        $w->orWhere(fn ($x) => $x->whereNotNull($col)->whereBetween($col, [$today, $cut]));
                    }
                });
            }
        }
        $ex = $f['expired'] ?? null;
        if (is_array($ex) && ($ex['doc'] ?? '') !== '') {
            $docs = $ex['doc'] === 'all' ? array_keys(self::DOCS) : (isset(self::DOCS[$ex['doc']]) ? [$ex['doc']] : []);
            if ($docs) {
                $q->where(function ($w) use ($docs, $today) {
                    foreach ($docs as $t) {
                        $col = 'labour.' . ExpiryService::TYPES[$t];
                        $w->orWhere(fn ($x) => $x->whereNotNull($col)->where($col, '<', $today));
                    }
                });
            }
        }

        return $q;
    }

    /** Human description of the filters for the PDF subtitle. */
    private function describe(array $f): string
    {
        $parts = [];
        $statuses = array_values(array_intersect((array) ($f['status'] ?? []), array_keys(self::STATUSES)));
        $parts[] = 'สถานะ: ' . ($statuses ? implode('/', array_map(fn ($s) => self::STATUSES[$s], $statuses)) : 'ทั้งหมด');
        if (! empty($f['nationality'])) {
            $parts[] = 'สัญชาติ: ' . implode('/', (array) $f['nationality']);
        }
        if (isset(self::SEXES[$f['sex'] ?? ''])) {
            $parts[] = 'เพศ: ' . self::SEXES[$f['sex']];
        }
        if (isset(self::DATE_FIELDS[$f['date_field'] ?? '']) && (! empty($f['date_from']) || ! empty($f['date_to']))) {
            $parts[] = self::DATE_FIELDS[$f['date_field']][0] . ' ' . fmt_date($f['date_from'] ?? null, 'd/m/Y', '…') . ' – ' . fmt_date($f['date_to'] ?? null, 'd/m/Y', '…');
        }
        if (! empty($f['expiring']['doc'])) {
            $parts[] = 'ใกล้หมดอายุ: ' . ($f['expiring']['doc'] === 'all' ? 'ทุกเอกสาร' : (self::DOCS[$f['expiring']['doc']] ?? '')) . (! empty($f['expiring']['within']) ? ' ภายใน ' . (int) $f['expiring']['within'] . ' วัน' : ' ตามระยะเตือน');
        }
        if (! empty($f['expired']['doc'])) {
            $parts[] = 'หมดอายุแล้ว: ' . ($f['expired']['doc'] === 'all' ? 'ทุกเอกสาร' : (self::DOCS[$f['expired']['doc']] ?? ''));
        }
        if (! empty($f['keyword'])) {
            $parts[] = 'ค้นหา: ' . $f['keyword'];
        }

        return implode(' · ', $parts);
    }

    /** Columns that exist only for employer reports. */
    private static function extraColumns(): array
    {
        return [
            'tenure' => ['อายุงาน', function ($r) {
                if (is_blank_date($r->labour_jobdate_start)) {
                    return '-';
                }
                $end = $r->labour_status_job === 'resign' && ! is_blank_date($r->labour_resing_date) ? $r->labour_resing_date : ($r->labour_status_job === 'escape' && ! is_blank_date($r->labour_escape_date) ? $r->labour_escape_date : null);
                $d = Carbon::parse($r->labour_jobdate_start)->diff($end ? Carbon::parse($end) : Carbon::today());

                return $d->y . ' ปี ' . $d->m . ' เดือน';
            }],
            'docs_due' => ['เอกสารที่ต้องจัดการ', null], // filled by format() because it depends on the filters
        ];
    }

    private function headings(array $cols): array
    {
        $all = LabourQueryService::columns();

        return array_map(fn ($c) => self::extraColumns()[$c][0] ?? $all[$c][0], $cols);
    }

    private function format($rows, array $cols, array $filters): array
    {
        $all = LabourQueryService::columns();
        $extra = self::extraColumns();
        $due = $this->dueFormatter($filters);
        $out = [];
        foreach ($rows as $i => $r) {
            $out[] = array_map(function ($c) use ($r, $i, $all, $extra, $due) {
                if ($c === 'docs_due') {
                    return $due($r);
                }
                if (isset($extra[$c])) {
                    return $extra[$c][1]($r);
                }

                return $all[$c][1]($r, $i);
            }, $cols);
        }

        return $out;
    }

    /** "วีซ่า 20/12/2026 (เหลือ 20 วัน) / ..." for every document inside the expiring window or already expired. */
    private function dueFormatter(array $f): \Closure
    {
        $thresholds = $this->expiry->thresholds();
        $within = isset($f['expiring']['within']) && is_numeric($f['expiring']['within']) ? (int) $f['expiring']['within'] : null;

        return function ($r) use ($thresholds, $within) {
            $parts = [];
            foreach (ExpiryService::TYPES as $t => $col) {
                $d = days_left($r->{$col});
                if ($d === null) {
                    continue;
                }
                if ($d < 0 || $d <= ($within ?? ($thresholds[$t] ?? 30))) {
                    $parts[] = ExpiryService::LABELS[$t] . ' ' . fmt_date($r->{$col}) . ' (' . days_left_text($r->{$col}) . ')';
                }
            }

            return implode(' / ', $parts);
        };
    }

    private function date($v): ?string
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

    // ------------------------------------------------------------------ monthly summary

    private function monthly(int $company): array
    {
        $t = $this->analytics->trend($company, 12);
        $rows = [];
        foreach ($t['keys'] as $i => $key) {
            $rows[] = [$t['labels'][$i], $t['series']['joined'][$i], $t['series']['resigned'][$i], $t['series']['escaped'][$i], $t['series']['working'][$i]];
        }
        $rows[] = ['รวม 12 เดือน', array_sum($t['series']['joined']), array_sum($t['series']['resigned']), array_sum($t['series']['escaped']), ''];

        return ['สรุปกำลังคนรายเดือน', ['เดือน', 'เข้าใหม่', 'ลาออก', 'หลบหนี', 'คนทำงาน ณ สิ้นเดือน'], $rows, '12 เดือนย้อนหลัง · ข้อมูล ณ ' . fmt_datetime(now())];
    }

    // ------------------------------------------------------------------ output

    private function pdf(string $title, string $subtitle, array $headings, array $rows): string
    {
        $tmp = storage_path('app/mpdf-tmp');
        if (! is_dir($tmp)) {
            @mkdir($tmp, 0775, true);
        }
        $mpdf = new Mpdf(['tempDir' => $tmp, 'mode' => 'utf-8', 'format' => count($headings) > 8 ? 'A4-L' : 'A4', 'margin_left' => 10, 'margin_right' => 10, 'margin_top' => 14, 'margin_bottom' => 12, 'autoScriptToLang' => true, 'autoLangToFont' => true, 'default_font' => 'garuda', 'default_font_size' => count($headings) > 12 ? 7 : 8]);
        $mpdf->SetTitle($title);
        $mpdf->WriteHTML(view('reports.employer-pdf', ['title' => $title, 'subtitle' => $subtitle, 'headings' => $headings, 'rows' => $rows])->render());

        return $mpdf->Output('', 'S');
    }

    private function cleanup(): void
    {
        try {
            $disk = Storage::disk('local');
            foreach ($disk->files(self::DIR) as $path) {
                if ($disk->lastModified($path) < now()->subDay()->getTimestamp()) {
                    $disk->delete($path);
                }
            }
        } catch (\Throwable $e) {
            // best effort
        }
    }
}
