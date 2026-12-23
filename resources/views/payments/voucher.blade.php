@php
$label = fn(string $text) => \App\Domain\Documents\DocumentLanguage::label($language, $text);
@endphp
<!doctype html>
<html lang="{{ $language }}" dir="{{ $language === 'ur' ? 'rtl' : 'ltr' }}">
<head>
<meta charset="utf-8">
<meta http-equiv="Content-Security-Policy" content="default-src 'none'; style-src 'unsafe-inline'; img-src data:; font-src data:; base-uri 'none'; form-action 'none'">
<meta name="viewport" content="width=device-width,initial-scale=1">
@php
  $titles = ['receipt' => 'RECEIPT VOUCHER', 'payment' => 'PAYMENT VOUCHER', 'customer_refund' => 'CUSTOMER REFUND', 'supplier_refund' => 'SUPPLIER REFUND'];
  $title = $label($titles[$voucher['kind']]);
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
@if($language === 'ur')
@include('documents.urdu-style')
@endif
</style>
</head>
<body>
<div class="mast"><table class="frame"><tr><td>
@if($voucher['logo'])<img class="logo" src="{{ $voucher['logo'] }}" alt="{{ $label('Company logo') }}"><br>@endif
<p style="font-size:15pt;font-weight:bold;color:#165849">{{ $issuer['name'] }}</p>
@if($issuer['legal_name'] && $issuer['legal_name'] !== $issuer['name'])<p>{{ $issuer['legal_name'] }}</p>@endif
<p class="address muted">{{ $issuer['address'] }}</p><p class="muted"><span class="ltr">{{ $issuer['phone'] }}</span></p>
</td><td class="right"><h1>{{ $title }}</h1><p style="font-size:13pt;font-weight:bold;margin-top:5pt"><span class="ltr">{{ $voucher['number'] }}</span></p><p class="muted">{{ $label('Issued voucher · PKR') }}</p></td></tr></table></div>
<table class="info"><tr><td><h2>{{ in_array($voucher['kind'],['receipt','supplier_refund']) ? $label('Received from') : $label('Paid to') }}</h2><p style="font-weight:bold">{{ $party['name'] }}</p><p class="address">{{ $party['address'] }}</p><p><span class="ltr">{{ $party['phone'] }}</span></p><p><span class="ltr">{{ $party['email'] }}</span></p></td>
<td><h2>{{ $label('Voucher details') }}</h2><p>{{ $label('Date:') }} <strong><span class="ltr">{{ $voucher['business_date'] }}</span></strong></p><p>{{ $label('Account:') }} {{ $account['name'] }} ({{ $account['code'] }})</p><p>{{ $label('Method:') }} {{ $label(ucfirst(str_replace('_',' ',$voucher['method'] ?? 'not recorded'))) }}</p>@if($voucher['reference'])<p>{{ $label('Reference:') }} <span class="ltr">{{ $voucher['reference'] }}</span></p>@endif</td></tr></table>
<div class="amount"><p class="muted">{{ in_array($voucher['kind'],['receipt','supplier_refund']) ? $label('Cash / bank received') : $label('Cash / bank paid') }}</p><strong><span class="ltr">{{ $money($voucher['amount']) }}</span></strong></div>
@if($voucher['notes'])<p class="address">{{ $label('Notes:') }} {{ $voucher['notes'] }}</p>@endif
@if($voucher['reason'])<p class="address">{{ $label('Reason:') }} {{ $voucher['reason'] }}</p>@endif
@if($voucher['refund_of_id'])
<p>{{ $label('Refund of unused advance from voucher') }} <strong><span class="ltr">{{ $voucher['source_number'] }}</span></strong>.</p>
@else
<h2 style="margin-top:13pt">{{ $label('Original allocation at issue') }}</h2>
@php($original = array_filter($voucher['allocations'], fn($a) => $a['operation'] === 'payment'))
@if($original)<table class="items"><thead><tr><th>{{ $label('Document number') }}</th><th style="text-align:right">{{ $label('Applied amount') }}</th></tr></thead><tbody>
@foreach($original as $a)<tr><td><span class="ltr">{{ $a['document_number'] }}</span></td><td class="right"><span class="ltr">{{ $money($a['amount']) }}</span></td></tr>@endforeach
</tbody></table>@else<p class="muted">{{ $label('No document was selected at issue.') }}</p>@endif
<table class="summary"><tr><td>{{ $label('Originally applied') }}</td><td class="right"><span class="ltr">{{ $money($voucher['initial_applied']) }}</span></td></tr><tr class="em"><td>{{ $label('Originally unapplied advance') }}</td><td class="right"><span class="ltr">{{ $money($voucher['initial_advance']) }}</span></td></tr></table>
@endif
<h2 style="margin-top:15pt">{{ $label('Voucher status · as of') }} <span class="ltr">{{ $voucher['as_of'] }}</span></h2>
<p style="font-weight:bold;color:#165849">{{ $label(strtoupper($voucher['state'])) }} @if($voucher['reversed_on'] && $voucher['reversed_on'] <= $voucher['as_of']) · {{ $label('Reversed') }} <span class="ltr">{{ $voucher['reversed_on'] }}</span> (<span class="ltr">{{ $voucher['reversal_number'] }}</span>)@endif</p>
@if($voucher['state'] === 'reversed' && $voucher['reversal_reason'])<p>{{ $voucher['reversal_reason'] }}</p>@endif
@if(!$voucher['refund_of_id'])<table class="summary"><tr class="em"><td>{{ $label('Remaining advance at cutoff') }}</td><td class="right"><span class="ltr">{{ $money($voucher['available_advance']) }}</span></td></tr></table>
<p class="muted">{{ $label('Later advance allocations do not move cash again. Refunds are separate vouchers. The original cash amount above is unchanged.') }}</p>@endif
<p class="note muted">{{ $label('Recorded in ALMS against the selected cash/bank account. This voucher is an internal accounting record, not a bank transfer confirmation.') }}</p>
</body>
</html>
