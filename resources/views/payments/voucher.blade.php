<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta http-equiv="Content-Security-Policy" content="default-src 'none'; style-src 'unsafe-inline'; img-src data:; base-uri 'none'; form-action 'none'">
<meta name="viewport" content="width=device-width,initial-scale=1">
@php
  $titles = ['receipt' => 'RECEIPT VOUCHER', 'payment' => 'PAYMENT VOUCHER', 'customer_refund' => 'CUSTOMER REFUND', 'supplier_refund' => 'SUPPLIER REFUND'];
  $title = $titles[$voucher['kind']];
  $issuer = $voucher['identity']['issuer'];
  $party = $voucher['identity']['party'];
  $account = $voucher['identity']['account'];
  $money = fn(string $amount) => 'PKR '.preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', explode('.', $amount)[0]).'.'.(explode('.', $amount)[1] ?? '00');
@endphp
<title>{{ $title }} {{ $voucher['number'] }}</title>
<style>
@page{size:A4 portrait;margin:16mm 15mm 18mm;}
*{box-sizing:border-box;}
body{font-family:"DejaVu Sans",Arial,sans-serif;font-size:10pt;color:#182b30;margin:0;line-height:1.35}
h1,h2,p{margin:0}
h1{font-size:22pt;color:#165849;line-height:1.12}
h2{font-size:11pt;color:#165849;margin-bottom:5pt}
.muted{font-size:8.5pt;color:#52676a}
.logo{max-width:130pt;max-height:50pt;margin-bottom:5pt}
.mast{border-bottom:2pt solid #165849;padding-bottom:12pt;margin-bottom:16pt}
table{width:100%;border-collapse:collapse}
.frame td{vertical-align:top;border:0;padding:0}
.right{text-align:right}
.address{white-space:pre-line;word-wrap:break-word}
.info td{vertical-align:top;width:50%;padding:0 10pt 10pt 0}
.amount{margin:12pt 0;background:#e6f0ec;padding:12pt;color:#165849;page-break-inside:avoid}
.amount strong{font-size:20pt}
.items{margin:8pt 0 14pt;table-layout:fixed}
.items thead{display:table-header-group}
.items th{background:#e6f0ec;padding:5pt;text-align:left;font-size:8.5pt;color:#165849}
.items td{padding:6pt;border-bottom:.6pt solid #d9e4e1;vertical-align:top;word-wrap:break-word}
.items tr{page-break-inside:avoid}
.summary{margin:10pt 0;page-break-inside:avoid}
.summary td{padding:6pt;border-bottom:.6pt solid #d9e4e1}
.em{font-weight:bold;color:#165849;background:#e6f0ec}
.note{border-top:.75pt solid #d9e4e1;padding-top:9pt;margin-top:14pt}
@media screen{body{max-width:210mm;min-height:297mm;margin:20px auto;padding:16mm 15mm;background:#fff}html{background:#eef2f1}}
@media print{body{margin:0;padding:0}}
</style>
</head>
<body>
<div class="mast"><table class="frame"><tr><td>
@if($voucher['logo'])<img class="logo" src="{{ $voucher['logo'] }}" alt="Company logo"><br>@endif
<p style="font-size:15pt;font-weight:bold;color:#165849">{{ $issuer['name'] }}</p>
@if($issuer['legal_name'] && $issuer['legal_name'] !== $issuer['name'])<p>{{ $issuer['legal_name'] }}</p>@endif
<p class="address muted">{{ $issuer['address'] }}</p><p class="muted">{{ $issuer['phone'] }}</p>
</td><td class="right"><h1>{{ $title }}</h1><p style="font-size:13pt;font-weight:bold;margin-top:5pt">{{ $voucher['number'] }}</p><p class="muted">Issued voucher · PKR</p></td></tr></table></div>
<table class="info"><tr><td><h2>{{ in_array($voucher['kind'],['receipt','supplier_refund']) ? 'Received from' : 'Paid to' }}</h2><p style="font-weight:bold">{{ $party['name'] }}</p><p class="address">{{ $party['address'] }}</p><p>{{ $party['phone'] }}</p><p>{{ $party['email'] }}</p></td>
<td><h2>Voucher details</h2><p>Date: <strong>{{ $voucher['business_date'] }}</strong></p><p>Account: {{ $account['name'] }} ({{ $account['code'] }})</p><p>Method: {{ ucfirst(str_replace('_',' ',$voucher['method'] ?? 'not recorded')) }}</p>@if($voucher['reference'])<p>Reference: {{ $voucher['reference'] }}</p>@endif</td></tr></table>
<div class="amount"><p class="muted">{{ in_array($voucher['kind'],['receipt','supplier_refund']) ? 'Cash / bank received' : 'Cash / bank paid' }}</p><strong>{{ $money($voucher['amount']) }}</strong></div>
@if($voucher['notes'])<p class="address">Notes: {{ $voucher['notes'] }}</p>@endif
@if($voucher['reason'])<p class="address">Reason: {{ $voucher['reason'] }}</p>@endif
@if($voucher['refund_of_id'])
<p>Refund of unused advance from voucher <strong>{{ $voucher['source_number'] }}</strong>.</p>
@else
<h2 style="margin-top:13pt">Original allocation at issue</h2>
@php($original = array_filter($voucher['allocations'], fn($a) => $a['operation'] === 'payment'))
@if($original)<table class="items"><thead><tr><th>Document number</th><th style="text-align:right">Applied amount</th></tr></thead><tbody>
@foreach($original as $a)<tr><td>{{ $a['document_number'] }}</td><td class="right">{{ $money($a['amount']) }}</td></tr>@endforeach
</tbody></table>@else<p class="muted">No document was selected at issue.</p>@endif
<table class="summary"><tr><td>Originally applied</td><td class="right">{{ $money($voucher['initial_applied']) }}</td></tr><tr class="em"><td>Originally unapplied advance</td><td class="right">{{ $money($voucher['initial_advance']) }}</td></tr></table>
@endif
<h2 style="margin-top:15pt">Voucher status · as of {{ $voucher['as_of'] }}</h2>
<p style="font-weight:bold;color:#165849">{{ strtoupper($voucher['state']) }} @if($voucher['reversed_on'] && $voucher['reversed_on'] <= $voucher['as_of']) · Reversed {{ $voucher['reversed_on'] }} ({{ $voucher['reversal_number'] }})@endif</p>
@if($voucher['state'] === 'reversed' && $voucher['reversal_reason'])<p>{{ $voucher['reversal_reason'] }}</p>@endif
@if(!$voucher['refund_of_id'])<table class="summary"><tr class="em"><td>Remaining advance at cutoff</td><td class="right">{{ $money($voucher['available_advance']) }}</td></tr></table>
<p class="muted">Later advance allocations do not move cash again. Refunds are separate vouchers. The original cash amount above is unchanged.</p>@endif
<p class="note muted">Recorded in ALMS against the selected cash/bank account. This voucher is an internal accounting record, not a bank transfer confirmation.</p>
</body>
</html>
