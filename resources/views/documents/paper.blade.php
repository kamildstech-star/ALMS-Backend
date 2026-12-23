@php
$label = fn(string $text) => \App\Domain\Documents\DocumentLanguage::label($language, $text);
@endphp
<!doctype html>
<html lang="{{ $language }}" dir="{{ $language === 'ur' ? 'rtl' : 'ltr' }}">
<head>
<meta charset="utf-8">
<meta http-equiv="Content-Security-Policy" content="default-src 'none'; style-src 'unsafe-inline'; img-src data:; font-src data:; base-uri 'none'; form-action 'none'">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>{{ $doc['kind'] === 'invoice' ? $label('Invoice') : $label('Supplier bill') }} {{ $doc['number'] }}</title>
<style>
@page { size: A4 portrait; margin: 16mm 15mm 18mm; }
* { box-sizing: border-box; }
body { font-family: "DejaVu Sans", Arial, sans-serif; font-size: 10pt; color: #182b30; margin: 0; line-height: 1.35; }
h1,h2,p { margin:0; }
h1 { font-size: 27pt; line-height:1.1; color:#165849; }
h2 { font-size: 11pt; color:#165849; margin:0 0 5pt; }
small, .muted {color:#52676a; font-size:8.5pt;}
.brand {font-size:15pt;font-weight:700;color:#165849;}
.mast {border-bottom:2pt solid #165849;padding-bottom:13pt;margin-bottom:18pt;}
table {width:100%;border-collapse:collapse;}
table.frame td{vertical-align:top;padding:0;border:0;}
table.frame .right {text-align:right;}
.logo{max-width:130pt;max-height:52pt;margin-bottom:6pt;}
.address {white-space:pre-line; overflow-wrap:break-word;word-wrap:break-word;}
.info {margin: 0 0 18pt;}
.info td {vertical-align:top;width:50%;padding:0 12pt 0 0;}
.item-table {table-layout:fixed;margin-top:9pt;}
.item-table thead {display:table-header-group;}
.item-table th {background:#e6f0ec;color:#174c40;text-align:left;font-size:8pt;padding:5pt 5pt;}
.item-table td {padding:5pt 5pt;border-bottom:.6pt solid #d9e4e1;vertical-align:top;overflow-wrap:break-word;word-wrap:break-word;}
.item-table tr {page-break-inside:avoid;}
.num {text-align:right!important; font-variant-numeric:tabular-nums;}
.total {width:48%;margin:10pt 0 14pt auto;border-collapse:collapse;page-break-inside:avoid;}
.total td {padding:6pt;border-bottom:.6pt solid #d9e4e1;}
.em {font-weight:700;color:#165849;background:#e6f0ec;}
.tag {display:inline-block;color:#165849;background:#e6f0ec;padding:3pt 7pt;font-size:8pt;font-weight:bold;}
.note {border-top:.75pt solid #d9e4e1;padding-top:10pt;margin-top:14pt;}
.settlement {page-break-inside:avoid; margin-top:16pt;}
.settlement table td {padding:4pt;border-bottom:.5pt solid #d9e4e1;}
@media screen {body {max-width:210mm; min-height:297mm; margin:20px auto;padding:16mm 15mm;background:#fff;} html{background:#eef2f1;}}
@media print {body{margin:0;padding:0;}}
@if($language === 'ur')
@include('documents.urdu-style')
@endif
</style>
</head>
<body>
@php
  $issuer = $doc['identity']['issuer'];
  $party = $doc['identity']['party'];
  $money = fn(string $amount) => 'PKR '.preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', explode('.', $amount)[0]).'.'.(explode('.', $amount)[1] ?? '00');
  $format = fn(string $amount) => strpos($amount, '.') === false ? $amount : rtrim(rtrim($amount, '0'), '.');
@endphp
<div class="mast"><table class="frame"><tr>
<td>
@if($doc['logo'])<img class="logo" src="{{ $doc['logo'] }}" alt="{{ $label('Company logo') }}"><br>@endif
<span class="brand">{{ $issuer['name'] }}</span>
@if($issuer['legal_name'] && $issuer['legal_name'] !== $issuer['name'])<p>{{ $issuer['legal_name'] }}</p>@endif
<div class="address muted">{{ $issuer['address'] }}</div>
<p class="muted"><span class="ltr">{{ $issuer['phone'] }}</span></p>
</td>
<td class="right"><h1>{{ $doc['kind'] === 'invoice' ? $label('INVOICE') : $label('SUPPLIER BILL') }}</h1><p style="font-size:13pt;font-weight:bold;margin-top:5pt;"><span class="ltr">{{ $doc['number'] }}</span></p><p class="muted">{{ $label('PKR · Issued document') }}</p></td>
</tr></table></div>
<table class="info"><tr>
<td><h2>{{ $doc['kind'] === 'invoice' ? $label('Bill to') : $label('Supplier') }}</h2><p style="font-weight:bold">{{ $party['name'] }}</p><div class="address">{{ $party['address'] }}</div><p><span class="ltr">{{ $party['email'] }}</span></p><p><span class="ltr">{{ $party['phone'] }}</span></p></td>
<td><h2>{{ $label('Document details') }}</h2><p>{{ $label('Issue date:') }} <strong><span class="ltr">{{ $doc['business_date'] }}</span></strong></p><p>{{ $label('Due date:') }} <strong><span class="ltr">{{ $doc['due_date'] }}</span></strong></p>@if($doc['reference'])<p>{{ $label('Reference:') }} <span class="ltr">{{ $doc['reference'] }}</span></p>@endif</td>
</tr></table>
@if($doc['description'])<p class="address">{{ $doc['description'] }}</p>@endif
<table class="item-table">
<thead><tr><th style="width:35%">{{ $label('Description') }}</th><th class="num" style="width:12%">{{ $label('Qty') }}</th><th class="num" style="width:18%">{{ $label('Unit price (PKR)') }}</th><th class="num" style="width:15%">{{ $label('Discount (PKR)') }}</th><th class="num" style="width:20%">{{ $label('Amount (PKR)') }}</th></tr></thead>
<tbody>@foreach($doc['items'] as $item)
<tr><td>{{ $item['description'] }}</td><td class="num">{{ $format($item['quantity']) }}</td><td class="num">{{ $format($item['unit_price']) }}</td><td class="num">{{ $format($item['discount']) }}</td><td class="num">{{ substr($money($item['amount']), 4) }}</td></tr>
@endforeach</tbody>
</table>
<table class="total"><tr><td>{{ $label('Net items') }}</td><td class="num">{{ $money($doc['amount']) }}</td></tr><tr><td>{{ $label('Tax') }}</td><td class="num">{{ $label('Not configured') }}</td></tr><tr class="em"><td>{{ $label('Issued total') }}</td><td class="num">{{ $money($doc['amount']) }}</td></tr></table>
<div class="settlement"><h2>{{ $label('Settlement statement · as of') }} <span class="ltr">{{ $doc['as_of'] }}</span></h2><p class="muted">{{ $label('The issued total above does not change. This dated section reflects effective allocations and credits.') }}</p>
<p style="margin-top:6pt"><span class="tag">{{ $label(strtoupper($doc['state'])) }}</span>@if($doc['reversed_on'] && $doc['reversed_on'] <= $doc['as_of']) · {{ $label('Reversal effective') }} <span class="ltr">{{ $doc['reversed_on'] }}</span> @endif</p>
<table><tr><td>{{ $label('Applied payments') }}</td><td class="num">{{ $money($doc['payment_total']) }}</td></tr><tr><td>{{ $label('Effective credits') }}</td><td class="num">{{ $money($doc['credit_total']) }}</td></tr><tr class="em"><td><strong>{{ $label('Remaining due') }}</strong></td><td class="num"><strong>{{ $money($doc['due']) }}</strong></td></tr></table></div>
@php($effective = array_filter($doc['settlements'], fn($row) => $row['effective']))
@if($effective)<table class="item-table"><thead><tr><th>{{ $label('Date') }}</th><th>{{ $label('Voucher / type') }}</th><th class="num">{{ $label('Applied amount') }}</th></tr></thead><tbody>
@foreach($effective as $row)<tr><td><span class="ltr">{{ $row['date'] }}</span></td><td><span class="ltr">{{ $row['number'] }}</span> · {{ $label($row['kind']) }}</td><td class="num">{{ $money($row['amount']) }}</td></tr>@endforeach
</tbody></table>@endif
<p class="note muted">{{ $label('Prepared in ALMS. Tax configuration and statutory invoice numbering are not enabled in this MVP.') }}</p>
</body></html>
