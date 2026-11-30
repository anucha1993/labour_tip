<?php

namespace App\Services\Employer;

use App\Exports\EmployerReportExport;
use App\Models\company\CompanyUser;
use App\Services\Ai\LabourQueryService;
use App\Services\AnalyticsService;
use App\Services\ExpiryService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Facades\Excel;
use Mpdf\Mpdf;

/**
 * Excel / PDF reports an employer can download from the employer portal — always limited to one company.
 * Files are written to storage/app/employer-reports and served through a signed URL (route portal.report,
 * 15 minutes); anything older than a day is deleted on the next report.
 */
class EmployerReports
{
    public const DIR = 'employer-reports';
    public const LINK_MINUTES = 15;
    public const MAX_ROWS = 5000;

    public const TYPES = [
        'workers' => ['label' => 'รายชื่อแรงงาน', 'desc' => 'รายชื่อพร้อมเลขเอกสารและวันหมดอายุทุกประเภท เลือกสถานะได้', 'params' => ['status']],
        'expiring' => ['label' => 'เอกสารใกล้หมดอายุ', 'desc' => 'คนที่ทำงานอยู่และเอกสารจะหมดภายในช่วงที่เลือก เรียงตามวันหมดอายุ', 'params' => ['doc', 'within']],
        'expired' => ['label' => 'เอกสารหมดอายุแล้ว', 'desc' => 'คนที่ทำงานอยู่แต่เอกสารหมดอายุไปแล้ว ต้องรีบดำเนินการ', 'params' => ['doc']],
        'ninety' => ['label' => 'ตารางรายงานตัว 90 วัน', 'desc' => 'ใครต้องไปรายงานตัววันไหน ใน 90 วันข้างหน้า', 'params' => []],
        'monthly' => ['label' => 'สรุปกำลังคนรายเดือน', 'desc' => 'เข้าใหม่ ลาออก หลบหนี และจำนวนคนทำงาน ณ สิ้นเดือน 12 เดือนย้อนหลัง', 'params' => []],
    ];
    public const DOCS = ['all' => 'ทุกประเภท', 'visa' => 'วีซ่า', 'passport' => 'หนังสือเดินทาง', 'work' => 'ใบอนุญาตทำงาน', 'ninety' => 'รายงานตัว 90 วัน'];
    public const FORMATS = ['xlsx' => 'Excel', 'pdf' => 'PDF'];

    private const LIST_COLUMNS = ['no', 'prefix', 'fullname', 'sex', 'nationality', 'birthday', 'passport_number', 'passport_date_end', 'passport_days_left', 'visa_number', 'visa_date_end', 'visa_days_left', 'workpermit_number', 'workpermit_date_end', 'workpermit_days_left', 'day90_date_end', 'day90_days_left', 'jobdate_start', 'status_job'];

    public function __construct(private ExpiryService $expiry, private AnalyticsService $analytics)
    {
    }

    /** What the portal shows on its reports page. */
    public function catalog(): array
    {
        $out = [];
        foreach (self::TYPES as $key => $t) {
            $out[] = ['type' => $key] + $t;
        }

        return ['types' => $out, 'docs' => self::DOCS, 'formats' => self::FORMATS, 'thresholds' => $this->expiry->thresholds()];
    }

    /**
     * Build the file. Returns [title, rows, file_name, url, expires_at].
     *
     * @throws \InvalidArgumentException for an unknown type / format
     */
    public function make(CompanyUser $user, string $type, string $format, array $params): array
    {
        if (! isset(self::TYPES[$type]) || ! isset(self::FORMATS[$format])) {
            throw new \InvalidArgumentException('unknown_report');
        }
        $company = (string) optional($user->company)->company_name;
        [$title, $headings, $rows, $subtitle] = $this->$type((int) $user->company_id, $params);
        $title = $company . ' – ' . $title;

        $name = $type . '_' . now()->format('Ymd_His') . '_' . Str::lower(Str::random(6)) . '.' . $format;
        $path = self::DIR . '/' . $name;
        if ($format === 'xlsx') {
            Excel::store(new EmployerReportExport($headings, $rows, self::TYPES[$type]['label']), $path, 'local');
        } else {
            Storage::disk('local')->put($path, $this->pdf($title, $subtitle, $headings, $rows));
        }
        $this->cleanup();
        $expires = now()->addMinutes(self::LINK_MINUTES);
        $download = Str::slug(self::TYPES[$type]['label'] === '' ? $type : $type, '_') . '_' . now()->format('Ymd') . '.' . $format;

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

    // ------------------------------------------------------------------ report types

    private function workers(int $company, array $p): array
    {
        $status = in_array($p['status'] ?? 'job', ['job', 'resign', 'escape', 'all'], true) ? ($p['status'] ?? 'job') : 'job';
        $q = $this->base($company)->when($status !== 'all', fn ($q) => $q->where('labour.labour_status_job', $status))->orderBy('labour.labour_fullname');
        $labels = ['job' => 'ทำงานอยู่', 'resign' => 'ลาออก', 'escape' => 'หลบหนี', 'all' => 'ทุกสถานะ'];

        return ['รายชื่อแรงงาน (' . $labels[$status] . ')', $this->headings(self::LIST_COLUMNS), $this->format($q->limit(self::MAX_ROWS)->get(), self::LIST_COLUMNS), 'สถานะ: ' . $labels[$status] . ' · ข้อมูล ณ ' . fmt_datetime(now())];
    }

    private function expiring(int $company, array $p): array
    {
        $doc = isset(self::DOCS[$p['doc'] ?? '']) ? $p['doc'] : 'all';
        $within = isset($p['within']) && is_numeric($p['within']) ? max(1, min(365, (int) $p['within'])) : null;
        $today = Carbon::today()->toDateString();
        $thresholds = $this->expiry->thresholds();
        $q = $this->base($company)->where('labour.labour_status_job', 'job');
        $cols = $this->listWithHit();
        if ($doc === 'all') {
            $q->where(function ($w) use ($thresholds, $within, $today) {
                foreach (ExpiryService::TYPES as $t => $col) {
                    $cut = Carbon::today()->addDays($within ?? $thresholds[$t])->toDateString();
                    $w->orWhere(fn ($x) => $x->whereNotNull('labour.' . $col)->whereBetween('labour.' . $col, [$today, $cut]));
                }
            })->orderBy('labour.labour_fullname');
            $sub = 'ทุกประเภท ภายใน ' . ($within ? $within . ' วัน' : 'ระยะเตือนของแต่ละเอกสาร');
        } else {
            $col = 'labour.' . ExpiryService::TYPES[$doc];
            $days = $within ?? $thresholds[$doc];
            $q->whereNotNull($col)->whereBetween($col, [$today, Carbon::today()->addDays($days)->toDateString()])->orderBy($col);
            $sub = self::DOCS[$doc] . ' ภายใน ' . $days . ' วัน';
        }
        $rows = $q->limit(self::MAX_ROWS)->get();

        return ['เอกสารใกล้หมดอายุ', $this->headings($cols), $this->format($rows, $cols, $this->hitFormatter($within, $thresholds, false)), $sub . ' · ข้อมูล ณ ' . fmt_datetime(now())];
    }

    private function expired(int $company, array $p): array
    {
        $doc = isset(self::DOCS[$p['doc'] ?? '']) ? $p['doc'] : 'all';
        $today = Carbon::today()->toDateString();
        $q = $this->base($company)->where('labour.labour_status_job', 'job');
        $cols = $this->listWithHit();
        if ($doc === 'all') {
            $q->where(function ($w) use ($today) {
                foreach (ExpiryService::TYPES as $col) {
                    $w->orWhere(fn ($x) => $x->whereNotNull('labour.' . $col)->where('labour.' . $col, '<', $today));
                }
            })->orderBy('labour.labour_fullname');
        } else {
            $col = 'labour.' . ExpiryService::TYPES[$doc];
            $q->whereNotNull($col)->where($col, '<', $today)->orderBy($col);
        }

        return ['เอกสารหมดอายุแล้ว (ยังทำงานอยู่)', $this->headings($cols), $this->format($q->limit(self::MAX_ROWS)->get(), $cols, $this->hitFormatter(null, [], true)), self::DOCS[$doc] . ' · ข้อมูล ณ ' . fmt_datetime(now())];
    }

    private function ninety(int $company, array $p): array
    {
        $cols = ['no', 'prefix', 'fullname', 'passport_number', 'nationality', 'day90_date_start', 'day90_date_end', 'day90_days_left', 'tm_number'];
        $q = $this->base($company)->where('labour.labour_status_job', 'job')
            ->whereNotNull('labour.labour_day90_date_end')
            ->whereBetween('labour.labour_day90_date_end', [Carbon::today()->subDays(30)->toDateString(), Carbon::today()->addDays(90)->toDateString()])
            ->orderBy('labour.labour_day90_date_end');

        return ['ตารางรายงานตัว 90 วัน', $this->headings($cols), $this->format($q->limit(self::MAX_ROWS)->get(), $cols), 'ครบกำหนดตั้งแต่ 30 วันที่ผ่านมา ถึง 90 วันข้างหน้า · ข้อมูล ณ ' . fmt_datetime(now())];
    }

    private function monthly(int $company, array $p): array
    {
        $t = $this->analytics->trend($company, 12);
        $rows = [];
        foreach ($t['keys'] as $i => $key) {
            $rows[] = [$t['labels'][$i], $t['series']['joined'][$i], $t['series']['resigned'][$i], $t['series']['escaped'][$i], $t['series']['working'][$i]];
        }
        $rows[] = ['รวม 12 เดือน', array_sum($t['series']['joined']), array_sum($t['series']['resigned']), array_sum($t['series']['escaped']), ''];

        return ['สรุปกำลังคนรายเดือน', ['เดือน', 'เข้าใหม่', 'ลาออก', 'หลบหนี', 'คนทำงาน ณ สิ้นเดือน'], $rows, '12 เดือนย้อนหลัง · ข้อมูล ณ ' . fmt_datetime(now())];
    }

    // ------------------------------------------------------------------ helpers

    private function base(int $company)
    {
        return DB::table('labour')
            ->leftJoin('company', 'company.company_id', '=', 'labour.company_id')
            ->leftJoin('nationality', 'nationality.code', '=', 'labour.labour_nationality')
            ->select('labour.*', 'company.company_name', 'nationality.name_th as nationality_name')
            ->where('labour.company_id', $company);
    }

    private function headings(array $cols): array
    {
        $all = LabourQueryService::columns();

        return array_map(fn ($c) => $c === 'hit' ? 'เอกสารที่ต้องจัดการ' : $all[$c][0], $cols);
    }

    private function listWithHit(): array
    {
        return array_merge(['no', 'prefix', 'fullname', 'hit', 'passport_number', 'nationality'], array_slice(self::LIST_COLUMNS, 7));
    }

    private function format($rows, array $cols, ?\Closure $hit = null): array
    {
        $all = LabourQueryService::columns();
        $out = [];
        foreach ($rows as $i => $r) {
            $out[] = array_map(fn ($c) => $c === 'hit' ? ($hit ? $hit($r) : '') : $all[$c][1]($r, $i), $cols);
        }

        return $out;
    }

    /** "วีซ่า 20/12/2026 (เหลือ 20 วัน)" for every document that is inside the window (or expired). */
    private function hitFormatter(?int $within, array $thresholds, bool $expired): \Closure
    {
        return function ($r) use ($within, $thresholds, $expired) {
            $parts = [];
            foreach (ExpiryService::TYPES as $t => $col) {
                $d = days_left($r->{$col});
                if ($d === null) {
                    continue;
                }
                $ok = $expired ? $d < 0 : ($d >= 0 && $d <= ($within ?? ($thresholds[$t] ?? 30)));
                if ($ok) {
                    $parts[] = ExpiryService::LABELS[$t] . ' ' . fmt_date($r->{$col}) . ' (' . days_left_text($r->{$col}) . ')';
                }
            }

            return implode(' / ', $parts);
        };
    }

    private function pdf(string $title, string $subtitle, array $headings, array $rows): string
    {
        $tmp = storage_path('app/mpdf-tmp');
        if (! is_dir($tmp)) {
            @mkdir($tmp, 0775, true);
        }
        $mpdf = new Mpdf(['tempDir' => $tmp, 'mode' => 'utf-8', 'format' => 'A4-L', 'margin_left' => 10, 'margin_right' => 10, 'margin_top' => 14, 'margin_bottom' => 12, 'autoScriptToLang' => true, 'autoLangToFont' => true, 'default_font' => 'garuda', 'default_font_size' => 8]);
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
