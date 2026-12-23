<?php

namespace App\Domain\Documents;

final class DocumentLanguage
{
    private const UR = [
        'Invoice' => 'انوائس',
        'INVOICE' => 'فروخت کی انوائس',
        'Supplier bill' => 'سپلائر بل',
        'SUPPLIER BILL' => 'سپلائر کا بل',
        'Company logo' => 'کمپنی کا لوگو',
        'PKR · Issued document' => 'جاری شدہ دستاویز · PKR',
        'Bill to' => 'گاہک کی تفصیلات',
        'Supplier' => 'سپلائر',
        'Document details' => 'دستاویز کی تفصیلات',
        'Issue date:' => 'اجرا کی تاریخ:',
        'Due date:' => 'آخری تاریخ:',
        'Reference:' => 'حوالہ:',
        'Description' => 'تفصیل',
        'Qty' => 'مقدار',
        'Unit price (PKR)' => 'فی یونٹ قیمت (PKR)',
        'Discount (PKR)' => 'رعایت (PKR)',
        'Amount (PKR)' => 'رقم (PKR)',
        'Net items' => 'آئٹمز کی خالص رقم',
        'Tax' => 'ٹیکس',
        'Not configured' => 'مقرر نہیں',
        'Issued total' => 'جاری شدہ کل رقم',
        'Settlement statement · as of' => 'تصفیے کی تفصیل · بتاریخ',
        'The issued total above does not change. This dated section reflects effective allocations and credits.' => 'اوپر درج اصل جاری شدہ رقم تبدیل نہیں ہوتی۔ یہ تاریخ وار حصہ مؤثر تخصیصات اور کریڈٹ کو ظاہر کرتا ہے۔',
        'Reversal effective' => 'منسوخی مؤثر بتاریخ',
        'Applied payments' => 'مختص ادائیگیاں',
        'Effective credits' => 'مؤثر کریڈٹ',
        'Remaining due' => 'باقی واجب الادا رقم',
        'Date' => 'تاریخ',
        'Voucher / type' => 'واؤچر / قسم',
        'Applied amount' => 'مختص رقم',
        'Prepared in ALMS. Tax configuration and statutory invoice numbering are not enabled in this MVP.' => 'ALMS میں تیار کردہ۔ اس ورژن میں ٹیکس اور قانونی انوائس نمبرنگ فعال نہیں ہیں۔',
        'RECEIPT VOUCHER' => 'وصولی کا واؤچر',
        'PAYMENT VOUCHER' => 'ادائیگی کا واؤچر',
        'CUSTOMER REFUND' => 'گاہک کو رقم واپسی',
        'SUPPLIER REFUND' => 'سپلائر سے رقم واپسی',
        'Issued voucher · PKR' => 'جاری شدہ واؤچر · PKR',
        'Received from' => 'رقم وصول کی گئی از',
        'Paid to' => 'ادا کیا گیا',
        'Voucher details' => 'واؤچر کی تفصیلات',
        'Date:' => 'تاریخ:',
        'Account:' => 'اکاؤنٹ:',
        'Method:' => 'طریقہ:',
        'Cash / bank received' => 'نقد / بینک میں وصول شدہ رقم',
        'Cash / bank paid' => 'نقد / بینک سے ادا شدہ رقم',
        'Notes:' => 'نوٹس:',
        'Reason:' => 'وجہ:',
        'Refund of unused advance from voucher' => 'اس واؤچر کی غیر استعمال شدہ پیشگی رقم کی واپسی',
        'Original allocation at issue' => 'اجرا کے وقت اصل تخصیص',
        'Document number' => 'دستاویز نمبر',
        'No document was selected at issue.' => 'اجرا کے وقت کوئی دستاویز منتخب نہیں کی گئی۔',
        'Originally applied' => 'اصل مختص رقم',
        'Originally unapplied advance' => 'اصل غیر مختص پیشگی رقم',
        'Voucher status · as of' => 'واؤچر کی حیثیت · بتاریخ',
        'Reversed' => 'منسوخ بتاریخ',
        'Remaining advance at cutoff' => 'منتخب تاریخ تک باقی پیشگی رقم',
        'Later advance allocations do not move cash again. Refunds are separate vouchers. The original cash amount above is unchanged.' => 'بعد میں پیشگی رقم کی تخصیص سے نقد رقم دوبارہ منتقل نہیں ہوتی۔ واپسی کے الگ واؤچرز ہیں۔ اوپر درج اصل نقد رقم تبدیل نہیں ہوتی۔',
        'Recorded in ALMS against the selected cash/bank account. This voucher is an internal accounting record, not a bank transfer confirmation.' => 'ALMS میں منتخب نقد یا بینک اکاؤنٹ کے خلاف درج کیا گیا۔ یہ واؤچر اندرونی حسابی ریکارڈ ہے، بینک منتقلی کی تصدیق نہیں۔',
        'ACTIVE' => 'فعال',
        'SCHEDULED' => 'مقررہ',
        'REVERSED' => 'منسوخ شدہ',
        'SETTLED' => 'تصفیہ شدہ',
        'OVERDUE' => 'تاخیر شدہ',
        'OUTSTANDING' => 'بقایا',
        'Cash' => 'نقد',
        'Bank transfer' => 'بینک ٹرانسفر',
        'Cheque' => 'چیک',
        'Card' => 'کارڈ',
        'Other' => 'دیگر',
        'Not recorded' => 'درج نہیں',
        'payment' => 'ادائیگی',
        'allocation' => 'تخصیص',
        'allocate' => 'پیشگی رقم کی تخصیص',
        'credit' => 'کریڈٹ',
        'refund' => 'رقم واپسی',
        'receipt' => 'وصولی',
    ];

    public static function label(string $language, string $text): string
    {
        return $language === 'ur' ? (self::UR[$text] ?? $text) : $text;
    }

    public static function font(string $weight): string
    {
        if (! in_array($weight, ['400', '700'], true)) {
            throw new \InvalidArgumentException('Invalid document font weight.');
        }

        return base64_encode(file_get_contents(resource_path('fonts/noto-sans-arabic-arabic-'.$weight.'-normal.woff2')));
    }
}
