<!doctype html><html lang="en"><head><meta charset="utf-8"><meta http-equiv="Content-Security-Policy" content="default-src 'none'; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'"><title>{{ $s['title'] }}</title><style>
@page{margin:30px 24px 30px;} body{font:9px DejaVu Sans,sans-serif;color:#173132;} h1{font-size:22px;margin:0 0 5px;} p{margin:4px 0;} .muted{color:#52666a;} table{width:100%;border-collapse:collapse;table-layout:fixed;margin:10px 0;} th{background:#e8f3ef;text-align:left;color:#17594c;} td,th{padding:5px 3px;border-bottom:1px solid #dce7e4;overflow-wrap:break-word;word-wrap:break-word;} thead{display:table-header-group;} tr{page-break-inside:avoid;} .summary td{padding:4px;} .money{text-align:right;} @media screen{body{max-width:1400px;margin:24px auto;padding:0 16px;font-size:13px;} .print-note{display:block;}} @media print{.print-note{display:none;}}
</style></head><body><h1>{{ $s['title'] }}</h1><p><strong>{{ $s['company'] }}</strong></p>
<p class="muted">{{ isset($s['filters']['from']) ? $s['filters']['from'].' to ' : 'As of ' }}{{ $s['filters']['to'] }} · {{ $s['currency'] }} · {{ $s['timezone'] }} · Generated {{ $s['generated'] }} · {{ $s['meta']['total'] }} rows</p>
<p class="muted">@foreach($s['filters'] as $key=>$value) @if(!in_array($key,['from','to'],true)) {{ ucfirst(str_replace('_',' ',$key)) }}: {{ $value }} · @endif @endforeach</p>
<p>{{ $s['note'] }}</p>
@if(isset($range))<p class="muted">{{ $range }}</p>@endif
@if(count($s['totals']))<table class="summary"><thead><tr><th>Summary</th><th>Amount ({{ $s['currency'] }})</th></tr></thead><tbody>@foreach($s['totals'] as $label=>$value)<tr><td>{{ $label }}</td><td>{{ $value }}</td></tr>@endforeach</tbody></table>@endif
<p class="print-note" style="color:#52666a">Use your browser’s Print command for a paper copy.</p>
<table><thead><tr>@foreach($s['columns'] as $key=>$label)<th>{{ $label }}</th>@endforeach</tr></thead><tbody>
@forelse($rows as $row)<tr>@foreach($s['columns'] as $key=>$label)<td>{{ $row[$key] ?? '—' }}</td>@endforeach</tr>@empty<tr><td colspan="{{ count($s['columns']) }}">No records match the filters.</td></tr>@endforelse
</tbody></table></body></html>
