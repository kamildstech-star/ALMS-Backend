@verbatim
/* Urdu layout. Financial values and business dates retain Western digits. */
@endverbatim
@font-face { font-family: "ALMS Urdu"; src: url(data:font/woff2;base64,{{ \App\Domain\Documents\DocumentLanguage::font('400') }}) format("woff2"); font-weight: 400; }
@font-face { font-family: "ALMS Urdu"; src: url(data:font/woff2;base64,{{ \App\Domain\Documents\DocumentLanguage::font('700') }}) format("woff2"); font-weight: 700; }
body { font-family:"ALMS Urdu","DejaVu Sans",Arial,sans-serif; direction:rtl; text-align:right; line-height:1.65; }
h1 { line-height:1.4; }
h2 { line-height:1.5; }
table { direction:rtl; }
table.frame .right, .right { text-align:left; }
.info td { padding-left:12pt; padding-right:0; }
.item-table th,.items th { text-align:right; }
.num { direction:ltr; unicode-bidi:isolate; text-align:left!important; }
.ltr { direction:ltr; unicode-bidi:isolate; display:inline-block; }
.total { margin:10pt auto 14pt 0; }
@page { @bottom-center { content:"صفحہ " counter(page) " / " counter(pages); font-family:"ALMS Urdu","DejaVu Sans"; font-size:8pt; color:#52676a; direction:rtl; } }
