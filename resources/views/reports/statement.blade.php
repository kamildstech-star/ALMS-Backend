<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Ledger statement</title>
<style>
@page { margin: 32px 34px 32px; } body { font: 10px DejaVu Sans,sans-serif; color:#172d30; } h1 { font-size:23px; margin:0 0 4px; } h2 { font-size:14px; } p {margin:4px 0;} .muted {color:#52666a;} table{width:100%;border-collapse:collapse;table-layout:fixed;margin:12px 0;} th{background:#e8f3ef;text-align:left;color:#17594c;} td,th{padding:5px;border-bottom:1px solid #dce7e4;overflow-wrap:break-word;} .money{text-align:right;font-variant-numeric:tabular-nums;} thead{display:table-header-group;} tr{page-break-inside:avoid;}
</style></head><body>
<h1>Ledger statement</h1><p><strong>{{ $s['company'] }} · {{ $s['name'] }}</strong></p>
<p class="muted">{{ $s['from'] ?? 'All history' }} to {{ $s['as_of'] }} · {{ $s['currency'] }} · {{ $s['timezone'] }} · Generated {{ $s['generated'] }}</p>
<table><thead><tr><th>Balance type</th><th class="money">Opening</th><th class="money">Debit</th><th class="money">Credit</th><th class="money">Closing</th></tr></thead><tbody>
@foreach($buckets as $bucket)<tr><td>{{ $labels[$bucket] }}</td>@foreach(['opening','debits','credits','balances'] as $field)<td class="money">{{ $s[$field][$bucket] }}</td>@endforeach</tr>@endforeach
</tbody></table>
<p class="muted">Posted activity only. Balances are separate by direction; reversals appear on their effective date.</p>
<table><thead><tr><th style="width:10%">Date</th><th style="width:14%">Journal / reference</th><th style="width:24%">Description</th><th style="width:13%">Balance</th><th class="money">Debit</th><th class="money">Credit</th><th class="money">Running</th></tr></thead><tbody>
@forelse($s['data'] as $row)<tr><td>{{ $row['date'] }}</td><td>{{ $row['number'] }}<br>{{ $row['reference'] }}</td><td>{{ $row['description'] }}</td><td>{{ $labels[$row['bucket']] }}</td><td class="money">{{ $row['debit'] }}</td><td class="money">{{ $row['credit'] }}</td><td class="money">{{ $row['running'] }}</td></tr>@empty<tr><td colspan="7">No posted activity in this date window.</td></tr>@endforelse
</tbody></table></body></html>
