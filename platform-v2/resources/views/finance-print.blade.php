<!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{{ $title }}</title>
<style>
@page { size: A4; margin: 14mm; }
body { color: #0b2147; background: white; font: 14px Tahoma, sans-serif; padding: 1rem; }
table { width: 100%; border-collapse: collapse; margin-block: 1rem; }
th, td { border: 1px solid #bbb; padding: .35rem; text-align: start; }
.print-table { max-width: 100%; }
@media screen and (max-width: 640px) {
  .print-table { overflow-x: auto; }
  .print-table table { min-width: 34rem; }
}
thead { display: table-header-group; background: #f6f3ee; }
h1 { border-block-end: 2px solid #ff5a1f; padding-block-end: 12px; }
tr { break-inside: avoid; }
@media print { .print-tip { display: none; } body { padding: 0; } }
</style>
</head>
<body>
<h1>{{ $title }}</h1>
<p class="print-tip">با گزینهٔ چاپ مرورگر این صفحه را چاپ کنید یا مقصد «ذخیره به‌صورت PDF» را انتخاب کنید.</p>
<dl>@foreach ($metadata as $label => $value)<dt>{{ $label }}</dt><dd><bdi>{{ in_array($label, ['از', 'تا'], true) ? \App\Modules\Core\Presentation\AccountingDisplay::date($value) : (\App\Modules\Core\Presentation\AccountingDisplay::CURRENCIES[$value] ?? $value) }}</bdi></dd>@endforeach</dl>
@if ($totals)
<h2>جمع به تفکیک ارز</h2>
<div class="print-table" tabindex="0" role="region" aria-label="جمع به تفکیک ارز"><table><thead><tr>@foreach ($totalColumns as $label)<th scope="col">{{ $label }}</th>@endforeach</tr></thead>
<tbody>@foreach ($totals as $row)<tr>@foreach ($totalColumns as $key => $label)<td><bdi>{{ \App\Modules\Core\Presentation\AccountingDisplay::cell($key, (array) $row) }}</bdi></td>@endforeach</tr>@endforeach</tbody></table></div>
@endif
@if ($rows)
<div class="print-table" tabindex="0" role="region" aria-label="ردیف‌های صورتحساب"><table><thead><tr>@foreach ($columns as $label)<th scope="col">{{ $label }}</th>@endforeach</tr></thead>
<tbody>@foreach ($rows as $row)<tr>@foreach ($columns as $key => $label)<td><bdi>{{ \App\Modules\Core\Presentation\AccountingDisplay::cell($key, (array) $row) }}</bdi></td>@endforeach</tr>@endforeach</tbody></table></div>
@else
<p>برای فیلتر انتخاب‌شده رکوردی وجود ندارد.</p>
@endif
</body>
</html>
