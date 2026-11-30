<!DOCTYPE html>
<html lang="th">
<head>
<meta charset="utf-8">
<style>
    body { font-family: garuda, sans-serif; font-size: 8pt; color: #111; }
    h1 { font-size: 13pt; margin: 0 0 2px; }
    .sub { color: #555; margin: 0 0 8px; font-size: 8pt; }
    table { border-collapse: collapse; width: 100%; }
    th, td { border: 1px solid #bbb; padding: 3px 4px; vertical-align: top; }
    th { background: #e6f7f5; font-weight: bold; text-align: left; }
    tr:nth-child(even) td { background: #fafafa; }
    .foot { color: #777; font-size: 7pt; margin-top: 6px; }
</style>
</head>
<body>
<h1>{{ $title }}</h1>
<p class="sub">{{ $subtitle }} · {{ count($rows) }} รายการ</p>
<table>
    <thead><tr>@foreach ($headings as $h)<th>{{ $h }}</th>@endforeach</tr></thead>
    <tbody>
    @forelse ($rows as $row)
        <tr>@foreach ($row as $cell)<td>{{ $cell === null ? '' : $cell }}</td>@endforeach</tr>
    @empty
        <tr><td colspan="{{ count($headings) }}">ไม่มีข้อมูล</td></tr>
    @endforelse
    </tbody>
</table>
<p class="foot">ออกจากระบบนายจ้าง The Importer 168 Co., Ltd. · ข้อมูลแรงงานเป็นข้อมูลส่วนบุคคล กรุณาใช้เฉพาะในกิจการของบริษัท</p>
</body>
</html>
