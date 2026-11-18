<?php

namespace App\Exports;

use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Excel list of companies / employers built by the AI assistant (one row per company, with head-counts).
 */
class AiCompanyExport implements FromCollection, WithHeadings, WithMapping, ShouldAutoSize, WithStyles, WithTitle
{
    private int $i = 0;

    public function __construct(private Collection $rows, private string $title = 'รายชื่อบริษัท')
    {
    }

    public function collection()
    {
        return $this->rows;
    }

    public function headings(): array
    {
        return ['ลำดับ', 'ชื่อบริษัท / นายจ้าง', 'ชื่ออังกฤษ', 'ประเภทกิจการ', 'ผู้ประสานงาน', 'เบอร์โทร', 'อีเมล', 'เลขผู้เสียภาษี', 'สถานะ', 'แรงงานทั้งหมด', 'ทำงานอยู่', 'ลาออก', 'หลบหนี'];
    }

    public function map($r): array
    {
        return [
            ++$this->i,
            $r->company_name,
            $r->company_name_en ?? '',
            $r->company_type ?? '',
            $r->company_contact_sale ?? '',
            $r->company_phone ?? '',
            $r->company_email ?? '',
            $r->company_tax ?? '',
            enable_label($r->company_status ?? 'enable'),
            (int) $r->labours,
            (int) $r->working,
            (int) $r->resigned,
            (int) $r->n_escape,
        ];
    }

    public function styles(Worksheet $sheet)
    {
        return [1 => ['font' => ['bold' => true]]];
    }

    public function title(): string
    {
        return mb_substr(preg_replace('/[\\\\\/\?\*\[\]:]/', ' ', $this->title), 0, 31) ?: 'Companies';
    }
}
