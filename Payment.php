<?php
declare(strict_types=1);

namespace App\Core;

/**
 * درگاه پرداخت — لایه‌ی مستقل از ارائه‌دهنده.
 *
 * تا وقتی مدیر از «تنظیمات → درگاه پرداخت» فعالش نکند (payment_enabled = 1)
 * هیچ پرداختی انجام نمی‌شود؛ ثبت‌نام‌ها مثل قبل فقط ثبت می‌شوند و
 * «تسویه‌ی شهریه با هماهنگی مؤسسه» می‌ماند.
 *
 * ارائه‌دهنده‌های پشتیبانی‌شده:
 *   zarinpal | zibal | idpay | payir | nextpay | manual (کارت‌به‌کارت) | test (آزمایشی)
 *
 * مبالغ در دیتابیس «تومان» ذخیره می‌شوند و برای درگاه‌ها ×۱۰ (ریال) ارسال می‌شوند.
 */
final class Payment
{
    public static function providers(): array
    {
        return [
            'zarinpal' => 'زرین‌پال (Zarinpal)',
            'zibal'    => 'زیبال (Zibal)',
            'idpay'    => 'آیدی‌پی (IDPay)',
            'payir'    => 'پی‌آی‌آر (Pay.ir)',
            'nextpay'  => 'نکست‌پی (NextPay)',
            'manual'   => 'کارت‌به‌کارت / واریز دستی',
            'test'     => 'حالت آزمایشی (بدون پرداخت واقعی)',
        ];
    }

    public static function statuses(): array
    {
        return [
            'pending'  => ['در انتظار پرداخت', 'warning'],
            'paid'     => ['پرداخت‌شده', 'success'],
            'failed'   => ['ناموفق', 'danger'],
            'canceled' => ['لغو‌شده', 'neutral'],
            'refunded' => ['بازگشت داده شده', 'info'],
        ];
    }

    public static function enabled(): bool
    {
        return (string) setting('payment_enabled', '0') === '1'
            && self::provider() !== ''
            && self::ready();
    }

    /** مدیر پرداخت آنلاین را روشن و درگاه را انتخاب کرده (جدول پرداخت‌ها آماده باشد یا نه) */
    public static function wanted(): bool
    {
        return (string) setting('payment_enabled', '0') === '1' && self::provider() !== '';
    }

    public static function provider(): string
    {
        return (string) setting('payment_provider', '');
    }

    public static function providerLabel(): string
    {
        return self::providers()[self::provider()] ?? '—';
    }

    public static function merchantId(): string
    {
        return trim((string) setting('payment_api_key', ''));
    }

    public static function sandbox(): bool
    {
        return (string) setting('payment_sandbox', '0') === '1';
    }

    /** آیا تنظیمات درگاه کامل است؟ */
    public static function configured(): bool
    {
        if (!self::enabled()) return false;
        if (in_array(self::provider(), ['manual', 'test'], true)) return true;
        return self::merchantId() !== '';
    }

    /**
     * حداقل مبلغ قابل پرداخت در درگاه فعلی (تومان). صفر یعنی محدودیتی اعمال نمی‌کنیم.
     * زرین‌پال: ۱٬۰۰۰ تومان (همان سقفی که در startZarinpal بررسی می‌شود).
     */
    public static function minToman(): int
    {
        return self::provider() === 'zarinpal' ? 1000 : 0;
    }

    /** مبلغ تومانی → مبلغ درگاه (ریال) */
    public static function gatewayAmount(int $toman): int
    {
        return max(0, $toman) * 10;
    }

    /* ═══════════════ ثبت پرداخت ═══════════════ */

    /** @var bool|null کش بررسی ستون‌های تخفیف */
    private static ?bool $discountCols = null;

    /** آیا ستون‌های تخفیف در جدول payments موجودند؟ (نصب‌های قدیمی ممکن است نداشته باشند) */
    public static function hasDiscountColumns(): bool
    {
        if (self::$discountCols !== null) {
            return self::$discountCols;
        }
        try {
            $count = Database::value(
                "SELECT COUNT(*) FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payments'
                   AND COLUMN_NAME IN ('original_toman','discount_code','discount_toman')"
            );
            return self::$discountCols = ((int) $count === 3);
        } catch (\Throwable) {
            return self::$discountCols = false;
        }
    }

    public static function create(array $data): int
    {
        if (!self::ready()) {
            throw new \RuntimeException('جدول پرداخت‌ها ساخته نشده است؛ tools/upgrade.php را اجرا کنید.');
        }
        $cols = ['user_id', 'course_id', 'enrollment_id', 'amount_toman', 'provider', 'status', 'authority', 'description'];
        $vals = [
            (int) $data['user_id'],
            (int) $data['course_id'],
            (int) ($data['enrollment_id'] ?? 0),
            (int) $data['amount_toman'],
            (string) ($data['provider'] ?? self::provider()),
            'pending',
            (string) ($data['authority'] ?? ''),
            mb_substr((string) ($data['description'] ?? ''), 0, 255),
        ];

        // ستون‌های تخفیف فقط اگر در دیتابیس موجود باشند (نصب‌های قدیمی بی‌خطا بمانند)
        if (self::hasDiscountColumns()) {
            $cols[] = 'original_toman';
            $cols[] = 'discount_code';
            $cols[] = 'discount_toman';
            $vals[] = (int) ($data['original_toman'] ?? $data['amount_toman']);
            $vals[] = mb_substr((string) ($data['discount_code'] ?? ''), 0, 40);
            $vals[] = (int) ($data['discount_toman'] ?? 0);
        }

        // فاکتور شهریهٔ ماهانه (ستون tuition_id را Tuition::ensureSchema می‌سازد)
        if (!empty($data['tuition_id']) && Tuition::ensureSchema()) {
            $cols[] = 'tuition_id';
            $vals[] = (int) $data['tuition_id'];
        }

        $placeholders = implode(',', array_fill(0, count($cols), '?'));
        return Database::insert(
            'INSERT INTO payments (' . implode(', ', $cols) . ', created_at, updated_at) VALUES (' . $placeholders . ', NOW(), NOW())',
            $vals
        );
    }

    /** آیا جدول‌های پرداخت ساخته شده‌اند؟ (نصب قدیمی بدون tools/upgrade.php) */
    public static function ready(): bool
    {
        static $ready = null;
        if ($ready !== null) return $ready;
        try {
            Database::value('SELECT 1 FROM payments LIMIT 1');
            $ready = true;
        } catch (\Throwable) {
            $ready = false;
        }
        return $ready;
    }

    public static function find(int $id): ?array
    {
        if (!self::ready()) return null;
        try {
            return Database::one('SELECT * FROM payments WHERE id = ?', [$id]);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * آخرین پرداختِ «پرداخت‌نشده» برای یک ثبت‌نام (برای دکمه‌ی «پرداخت مجدد»).
     * پرداختِ ناموفق/انصرافی هم برمی‌گردد تا کاربر بعد از بازگشت از درگاه
     * به‌جای پیام «در انتظار تأیید مؤسسه»، دوباره گزینه‌ی پرداخت را ببیند.
     */
    public static function pendingForEnrollment(int $enrollmentId, int $userId = 0, int $courseId = 0): ?array
    {
        if (!self::ready()) return null;
        try {
            // اگر enrollment_id روی فاکتور ثبت نشده یا اشتباه باشد، با کاربر+دوره هم پیدا می‌شود
            // فاکتورهای شهریهٔ ماهانه جدا هستند و نباید به‌جای فاکتور ثبت‌نام نمایش داده شوند
            $skipTuition = Tuition::ensureSchema() ? ' AND tuition_id IS NULL' : '';
            $sql = "SELECT * FROM payments WHERE status <> 'canceled'" . $skipTuition . " AND (enrollment_id = ?";
            $params = [$enrollmentId];
            if ($userId > 0 && $courseId > 0) {
                $sql .= ' OR (user_id = ? AND course_id = ?)';
                $params[] = $userId;
                $params[] = $courseId;
            }
            $sql .= ') ORDER BY id DESC LIMIT 1';

            $last = Database::one($sql, $params);
            if ($last && in_array($last['status'], ['pending', 'failed'], true)) {
                return $last;
            }
            return null;
        } catch (\Throwable) {
            return null;
        }
    }

    public static function paidForCourse(int $userId, int $courseId): bool
    {
        if (!self::ready()) return false;
        try {
            // این تابع فقط می‌پرسد «شهریهٔ ثبت‌نام (اولیه) پرداخت شده؟»؛ فاکتورهای شهریهٔ ماهانه حساب نمی‌شوند،
            // وگرنه کسی که فقط یک ماه شهریه داده، موقع ثبت‌نام دوباره بدون پرداخت وارد دوره می‌شود.
            $skipTuition = Tuition::ensureSchema() ? ' AND tuition_id IS NULL' : '';
            return (bool) Database::value(
                "SELECT id FROM payments WHERE user_id = ? AND course_id = ? AND status = 'paid'" . $skipTuition . " ORDER BY id DESC LIMIT 1",
                [$userId, $courseId]
            );
        } catch (\Throwable) {
            return false;
        }
    }

    /* ═══════════════ شروع پرداخت (ساخت لینک درگاه) ═══════════════ */

    /**
     * @return array{ok:bool,redirect:string,message:string}
     */
    public static function start(int $paymentId): array
    {
        $res = self::startRaw($paymentId);
        if (!empty($res['ok'])) return $res;

        // پیام فنی (IP سرور، مرچنت‌کد، کد خطای درگاه…) فقط برای مدیر و لاگ است، نه دانش‌آموز
        $detail = (string) ($res['message'] ?? '');
        self::logFailure('payment.start_failed', $paymentId, $detail);

        $res['detail'] = $detail;
        $res['message'] = self::viewerIsAdmin()
            ? $detail   // مدیر برای عیب‌یابی متن کامل را می‌بیند
            : 'اتصال به درگاه پرداخت ممکن نشد. لطفاً چند دقیقه دیگر دوباره تلاش کنید؛ اگر تکرار شد، با پشتیبانی تماس بگیرید.';
        return $res;
    }

    /** پیام امن برای کاربر بعد از بازگشت از درگاه (متن فنی در gateway_message و لاگ می‌ماند) */
    private static function publicCallbackMessage(string $raw, string $kind): string
    {
        if (self::viewerIsAdmin()) return $raw;
        return match ($kind) {
            'retry'  => 'ارتباط با درگاه برقرار نشد؛ لطفاً چند دقیقه دیگر دوباره تلاش کنید.',
            'failed' => 'پرداخت انجام یا تأیید نشد. می‌توانید از «دوره‌های من» دوباره تلاش کنید. اگر مطمئنید مبلغ از حساب شما کسر شده، با پشتیبانی تماس بگیرید و کد رهگیری بانک را همراه داشته باشید.',
            default  => 'بازگشت از درگاه معتبر نبود. لطفاً از «دوره‌های من» دوباره تلاش کنید.',
        };
    }

    private static function viewerIsAdmin(): bool
    {
        try {
            $u = Auth::user();
            return $u && ($u['role'] ?? '') === 'admin';
        } catch (\Throwable) {
            return false;
        }
    }

    /** ثبت متن فنی خطا: لاگ سرور + پیام درگاه فاکتور (در «پرداخت‌ها»ی پنل مدیر دیده می‌شود) */
    private static function logFailure(string $action, int $paymentId, string $detail): void
    {
        error_log('[payment] ' . $action . ' #' . $paymentId . ' ' . $detail);
        if (function_exists('audit')) audit($action, 'Payment', $paymentId, $detail);
        if ($paymentId > 0 && self::ready()) {
            try {
                Database::query(
                    'UPDATE payments SET gateway_message = ?, updated_at = NOW() WHERE id = ? AND status <> ?',
                    [mb_substr($detail, 0, 255), $paymentId, 'paid']
                );
            } catch (\Throwable) { /* ثبت گزارش نباید پرداخت را خراب کند */ }
        }
    }

    private static function startRaw(int $paymentId): array
    {
        $payment = self::find($paymentId);
        if (!$payment) return ['ok' => false, 'redirect' => '', 'message' => 'پرداخت پیدا نشد.'];

        if (!self::configured()) {
            return [
                'ok' => false,
                'redirect' => '',
                'message' => 'درگاه پرداخت هنوز کامل تنظیم نشده است (کلید/مرچنت را در تنظیمات وارد کنید).',
            ];
        }
        if ($payment['status'] === 'paid') return ['ok' => true, 'redirect' => url('/panel/courses'), 'message' => 'این پرداخت قبلاً انجام شده است.'];

        $course = Database::one('SELECT * FROM courses WHERE id = ?', [$payment['course_id']]);
        $user = Database::one('SELECT * FROM users WHERE id = ?', [$payment['user_id']]);
        if (!$course || !$user) return ['ok' => false, 'redirect' => '', 'message' => 'اطلاعات پرداخت کامل نیست.'];

        $amount = self::gatewayAmount((int) $payment['amount_toman']);
        $callback = absolute_url('/payment/callback');
        $description = 'شهریه دوره ' . $course['title'];

        try {
            return match ((string) $payment['provider']) {
                'zarinpal' => self::startZarinpal($paymentId, $amount, $callback, $description, $user),
                'zibal'    => self::startZibal($paymentId, $amount, $callback, $description, $user),
                'idpay'    => self::startIdpay($paymentId, $amount, $callback, $description, $user),
                'payir'    => self::startPayir($paymentId, $amount, $callback, $description, $user),
                'nextpay'  => self::startNextpay($paymentId, $amount, $callback, $course),
                'manual'   => self::startManual($paymentId),
                'test'     => self::startTest($paymentId),
                default    => ['ok' => false, 'redirect' => '', 'message' => 'درگاه انتخاب‌شده پشتیبانی نمی‌شود.'],
            };
        } catch (\Throwable $e) {
            return ['ok' => false, 'redirect' => '', 'message' => 'خطا در ارتباط با درگاه: ' . $e->getMessage()];
        }
    }

    /* ═══════════════ زرین‌پال ═══════════════ */

    /** دامنه‌ی رسمی زرین‌پال (در تست با define('ZARINPAL_BASE', …) قابل تغییر است) */
    private static function zarinpalOfficialBase(): string
    {
        if (defined('ZARINPAL_BASE')) return rtrim((string) ZARINPAL_BASE, '/');

        return self::sandbox()
            ? 'https://sandbox.zarinpal.com'   // مستندات سندباکس: فقط دامنه عوض می‌شود
            : 'https://payment.zarinpal.com';
    }

    /**
     * آدرس‌های کاندید زرین‌پال، به ترتیب اولویت.
     *
     * اگر «زیردامنه‌ی اختصاصی» تنظیم شده باشد اول همان امتحان می‌شود؛ تراکنش و صفحه‌ی پرداخت
     * باید روی یک دامنه باشند، پس هر دو از همان دامنه‌ای استفاده می‌کنند که تراکنش روی آن
     * ساخته شد. اگر زیردامنه جواب ندهد یا زرین‌پال آن را نپذیرد (مثلاً خطای ‎-10‎ چون
     * زیردامنه هنوز به این مرچنت‌کد وصل نیست)، خودکار روی دامنه‌ی رسمی ادامه می‌دهیم
     * تا پرداخت هیچ‌وقت قطع نشود.
     *
     * @return array<int,string>
     */
    private static function zarinpalBases(): array
    {
        $official = self::zarinpalOfficialBase();
        $sub = self::sandbox() ? '' : self::zarinpalSubdomain();
        if ($sub === '') return [$official];

        $custom = 'https://' . $sub;
        return $custom === $official ? [$official] : [$custom, $official];
    }

    /**
     * فراخوانی API زرین‌پال با تلاش روی دامنه‌های کاندید.
     *
     * @param array<int,int> $retryCodes کدهای خطایی که یعنی «این تراکنش روی این دامنه نیست»
     * @return array{json:mixed,error:string,status:int,base:string}
     */
    private static function zarinpalPost(string $path, array $payload, array $retryCodes = []): array
    {
        $last = ['json' => null, 'error' => 'آدرس زرین‌پال تنظیم نشده است.', 'status' => 0, 'base' => ''];

        foreach (self::zarinpalBases() as $base) {
            $res = Http::postJson($base . $path, $payload, ['Accept: application/json']);
            $last = [
                'json'   => $res['json'] ?? null,
                'error'  => (string) ($res['error'] ?? ''),
                'status' => (int) ($res['status'] ?? 0),
                'base'   => $base,
            ];

            // پاسخ JSON نبود (۴۰۴/HTML/قطعی شبکه) ⇒ دامنه‌ی بعدی
            if (!is_array($last['json'])) continue;

            $code = (int) ($last['json']['data']['code'] ?? 0);
            $err  = (int) ($last['json']['errors']['code'] ?? 0);

            if ($code === 100 || $code === 101) return $last;                     // موفق

            // هر شکستی روی زیردامنه‌ی اختصاصی ⇒ دامنه‌ی رسمی (آخرین کاندید) را امتحان کن
            if ($base !== self::zarinpalOfficialBase()) continue;

            if ($err !== 0 && !in_array($err, $retryCodes, true)) return $last;   // خطای معنادار
            // «تراکنش یافت نشد» یا خطای بی‌کد ⇒ دامنه‌ی بعدی را امتحان کن
        }

        return $last;
    }

    /** آدرس پایه‌ای که صفحه‌ی پرداخت (در حالت عادی) روی آن باز می‌شود (برای نمایش در پنل) */
    private static function zarinpalPayBase(): string
    {
        if (defined('ZARINPAL_PAY_BASE')) return rtrim((string) ZARINPAL_PAY_BASE, '/');
        return self::zarinpalBases()[0];
    }

    /**
     * زیردامنه‌ی اختصاصی ذخیره‌شده در تنظیمات، پاک‌سازی‌شده.
     * فقط «میزبان» پذیرفته می‌شود: pay.khanenoor.ir (بدون https:// و بدون مسیر)
     */
    public static function zarinpalSubdomain(): string
    {
        $raw = trim((string) setting('payment_subdomain', ''));
        if ($raw === '') return '';

        $host = strtolower($raw);
        $host = (string) preg_replace('~^[a-z]+://~i', '', $host);   // حذف https://
        $host = (string) preg_split('~[/?#]~', $host)[0];            // حذف مسیر
        $host = rtrim(trim($host), '.');
        $host = (string) preg_replace('~:\d+$~', '', $host);        // حذف پورت

        // فقط نام میزبان معتبر با حداقل دو بخش (مثل pay.khanenoor.ir)
        if (!preg_match('/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)+$/', $host)) {
            return '';
        }
        return mb_substr($host, 0, 190);
    }

    /** آدرسی که صفحه‌ی پرداخت در حال حاضر روی آن باز می‌شود (برای نمایش در پنل) */
    public static function zarinpalPayHost(): string
    {
        return (string) preg_replace('~^https?://~', '', self::zarinpalPayBase());
    }

    /**
     * جدول رسمی خطاهای زرین‌پال.
     * منبع: https://www.zarinpal.com/docs/paymentGateway/errorList
     * @return array<int,string>
     */
    private static function zarinpalErrors(): array
    {
        return [
            -9  => 'خطای اعتبارسنجی: مرچنت‌کد، آدرس بازگشت، توضیحات یا مبلغ درست نیست (مبلغ باید بین حد مجاز باشد و توضیحات حداکثر ۵۰۰ کاراکتر).',
            -10 => 'مرچنت‌کد یا IP سرور پذیرفته نشد؛ مرچنت‌کد را بررسی و IP سرور را در پنل زرین‌پال ثبت کنید.',
            -11 => 'درگاه فعال نیست؛ در پنل زرین‌پال وضعیت پذیرنده را بررسی کنید.',
            -12 => 'تلاش بیش از حد در زمان کوتاه؛ کمی بعد دوباره تلاش کنید.',
            -13 => 'به محدودیت تراکنش درگاه رسیده‌اید؛ برای رفع، مدارک پنل را تکمیل کنید.',
            -14 => 'دامنه‌ی آدرس بازگشت با دامنه‌ی ثبت‌شده‌ی درگاه یکی نیست؛ در پنل زرین‌پال دامنه را اصلاح کنید.',
            -15 => 'درگاه به حالت تعلیق درآمده است؛ با پشتیبانی زرین‌پال تماس بگیرید.',
            -16 => 'سطح تأیید پذیرنده پایین‌تر از «نقره‌ای» است.',
            -17 => 'محدودیت پذیرنده در سطح آبی؛ سقف تراکنش درگاه پر شده است.',
            -30 => 'اجازه‌ی تسویه‌ی اشتراکی شناور برای این درگاه فعال نیست.',
            -31 => 'حساب بانکی تسویه در پنل زرین‌پال ثبت نشده یا تأیید نشده است.',
            -50 => 'مبلغ پرداخت‌شده با مبلغ درخواستی یکسان نیست.',
            -51 => 'پرداخت ناموفق بود یا نشست پرداخت معتبر نیست.',
            -53 => 'این تراکنش مربوط به مرچنت‌کد شما نیست.',
            -54 => 'کد authority نامعتبر است.',
            -55 => 'تراکنش مورد نظر یافت نشد.',
            -60 => 'امکان بازگشت (ریورس) این تراکنش با بانک وجود ندارد.',
        ];
    }

    /**
     * استخراج کد و پیام خطا از پاسخ زرین‌پال.
     * v4 می‌تواند errors را به سه شکل برگرداند:
     *   {"errors":{"code":-10,"message":"..."}} | {"errors":[{"code":-9,...}]} | {"errors":{"authority":["...","-54"]}}
     * @return array{code:int,message:string}
     */
    private static function zarinpalError(array $json): array
    {
        $code = 0;
        $messages = [];

        $data = is_array($json['data'] ?? null) ? $json['data'] : [];
        if (isset($data['code']) && (int) $data['code'] !== 100 && (int) $data['code'] !== 101) {
            $code = (int) $data['code'];
        }
        if (!empty($data['message']) && is_string($data['message'])) {
            $messages[] = $data['message'];
        }

        $errors = $json['errors'] ?? null;

        $walk = static function ($node) use (&$walk, &$code, &$messages): void {
            if (!is_array($node)) {
                // رشته‌هایی مثل "-54" یا متن خطا
                if (is_string($node) && preg_match('/^-?\d+$/', trim($node))) {
                    if ($code === 0) $code = (int) trim($node);
                } elseif (is_string($node) && trim($node) !== '') {
                    $messages[] = trim($node);
                }
                return;
            }
            if (isset($node['code']) && is_numeric($node['code'])) {
                if ($code === 0) $code = (int) $node['code'];
            }
            if (isset($node['message'])) {
                if (is_array($node['message'])) {
                    foreach ($node['message'] as $m) { if (is_string($m) && trim($m) !== '') $messages[] = trim($m); }
                } elseif (is_string($node['message']) && trim($node['message']) !== '') {
                    $messages[] = trim($node['message']);
                }
            }
            foreach ($node as $k => $v) {
                if ($k === 'code' || $k === 'message') continue;
                $walk($v);
            }
        };
        $walk($errors);

        $messages = array_values(array_unique(array_filter($messages, static fn ($m) => trim($m) !== '')));
        $message = implode(' — ', $messages);

        if ($code === 0 && $message !== '' && preg_match('/-?\d+/', $message, $mm) && str_contains($message, 'authority')) {
            $code = (int) $mm[0];
        }

        return ['code' => $code, 'message' => $message];
    }

    /** پیام فارسی خطای زرین‌پال (کد شناخته‌شده → متن رسمی، وگرنه متن خود سرور) */
    private static function zarinpalMessage(array $json, string $fallback = ''): string
    {
        $err = self::zarinpalError($json);
        $map = self::zarinpalErrors();

        $parts = [];
        if (isset($map[$err['code']])) {
            $parts[] = $map[$err['code']];
        } elseif ($err['message'] !== '') {
            $parts[] = $err['message'];
        } elseif ($fallback !== '') {
            $parts[] = $fallback;
        } else {
            $parts[] = 'خطای نامشخص از زرین‌پال (کد ' . ($err['code'] ?: '—') . ')';
        }

        // متن انگلیسی سرور را هم به‌عنوان جزئیات نگه دار
        if (isset($map[$err['code']]) && $err['message'] !== '' && !preg_match('/[\x{0600}-\x{06FF}]/u', $err['message'])) {
            $parts[] = $err['message'];
        }

        return implode(' — ', array_unique($parts));
    }

    private static function startZarinpal(int $id, int $amount, string $callback, string $description, array $user): array
    {
        // مستندات: مبلغ به «ریال» و حداقل مجاز درگاه ۱٬۰۰۰ تومان است.
        if ($amount < 10000) {
            return ['ok' => false, 'redirect' => '', 'message' => 'حداقل مبلغ قابل پرداخت در زرین‌پال ۱٬۰۰۰ تومان است؛ شهریه‌ی این دوره کمتر از این مقدار است.'];
        }
        if (!preg_match('/^[0-9a-fA-F-]{36}$/', self::merchantId())) {
            return ['ok' => false, 'redirect' => '', 'message' => 'مرچنت‌کد زرین‌پال باید ۳۶ کاراکتر باشد (مثل 1344b5d4-0048-11e8-94db-005056a205be).'];
        }

        // metadata: فقط فیلدهای غیرخالی (مستندات: mobile، email، order_id)
        $metadata = array_filter([
            'mobile'   => (string) ($user['phone'] ?? ''),
            'email'    => (string) ($user['email'] ?? ''),
            'order_id' => (string) $id,
        ], static fn ($v) => trim((string) $v) !== '');

        $payload = [
            'merchant_id'  => self::merchantId(),
            'amount'       => $amount,          // ریال
            'currency'     => 'IRR',            // صریح: ریال (تا هرگز تومان تفسیر نشود)
            'callback_url' => $callback,
            'description'  => mb_substr($description, 0, 500),   // سقف رسمی ۵۰۰ کاراکتر
            'metadata'     => $metadata,
        ];

        $res = self::zarinpalPost('/pg/v4/payment/request.json', $payload);

        $code = (int) ($res['json']['data']['code'] ?? 0);
        $authority = (string) ($res['json']['data']['authority'] ?? '');

        if ($code !== 100 || $authority === '') {
            $msg = self::zarinpalMessage(
                is_array($res['json']) ? $res['json'] : [],
                $res['error'] !== '' ? $res['error'] : 'پاسخ نامعتبر (HTTP ' . $res['status'] . ')'
            );
            return ['ok' => false, 'redirect' => '', 'message' => 'زرین‌پال: ' . $msg];
        }

        Database::query('UPDATE payments SET authority = ?, updated_at = NOW() WHERE id = ?', [$authority, $id]);

        // مستندات: انتقال خریدار به /pg/StartPay/{authority}
        // اگر «زیردامنه‌ی اختصاصی» در پنل زرین‌پال ثبت و در DNS تعریف شده باشد،
        // صفحه‌ی پرداخت روی دامنه‌ی خود مؤسسه باز می‌شود (الزام شاپرک/CNAME).
        // مهم: صفحه‌ی پرداخت باید روی همان دامنه‌ای باز شود که authority روی آن ساخته شد
        // (اگر زیردامنه جواب نداده باشد، این همان دامنه‌ی رسمی است)
        $payBase = (string) ($res['base'] ?? '') !== '' ? (string) $res['base'] : self::zarinpalPayBase();
        if (defined('ZARINPAL_PAY_BASE')) $payBase = rtrim((string) ZARINPAL_PAY_BASE, '/');
        return ['ok' => true, 'redirect' => $payBase . '/pg/StartPay/' . $authority, 'message' => 'انتقال به درگاه…'];
    }

    private static function startZibal(int $id, int $amount, string $callback, string $description, array $user): array
    {
        $res = Http::postJson('https://gateway.zibal.ir/v1/request', [
            'merchant'    => self::merchantId(),
            'amount'      => $amount,
            'callbackUrl' => $callback,
            'description' => $description,
            'mobile'      => $user['phone'] ?? '',
        ]);

        $result = (int) ($res['json']['result'] ?? 0);
        $trackId = (string) ($res['json']['trackId'] ?? '');

        if ($result !== 100 || $trackId === '') {
            return ['ok' => false, 'redirect' => '', 'message' => 'زیبال: ' . self::zibalMessage($result)];
        }

        Database::query('UPDATE payments SET authority = ?, updated_at = NOW() WHERE id = ?', [$trackId, $id]);

        return ['ok' => true, 'redirect' => 'https://gateway.zibal.ir/start/' . $trackId, 'message' => 'انتقال به درگاه…'];
    }

    private static function startIdpay(int $id, int $amount, string $callback, string $description, array $user): array
    {
        $res = Http::postJson('https://api.idpay.ir/v1.1/payment', [
            'order_id' => (string) $id,
            'amount'   => $amount,
            'callback' => $callback,
            'name'     => $user['full_name'] ?? '',
            'phone'    => $user['phone'] ?? '',
            'mail'     => $user['email'] ?? '',
            'desc'     => $description,
        ], [
            'X-API-KEY: ' . self::merchantId(),
            'X-SANDBOX: ' . (self::sandbox() ? '1' : '0'),
        ]);

        $authority = (string) ($res['json']['id'] ?? '');
        $link = (string) ($res['json']['link'] ?? '');

        if ($authority === '' || $link === '') {
            $err = $res['json']['error_message'] ?? ($res['error'] ?: 'پاسخ نامعتبر از آیدی‌پی');
            return ['ok' => false, 'redirect' => '', 'message' => 'آیدی‌پی: ' . $err];
        }

        Database::query('UPDATE payments SET authority = ?, updated_at = NOW() WHERE id = ?', [$authority, $id]);
        return ['ok' => true, 'redirect' => $link, 'message' => 'انتقال به درگاه…'];
    }

    private static function startPayir(int $id, int $amount, string $callback, string $description, array $user): array
    {
        $res = Http::postJson('https://pay.ir/pg/send', [
            'api'          => self::merchantId(),
            'amount'       => $amount,
            'redirect'     => $callback,
            'mobile'       => $user['phone'] ?? '',
            'description'  => $description,
        ]);

        $status = (int) ($res['json']['status'] ?? 0);
        $token = (string) ($res['json']['token'] ?? '');

        if ($status !== 1 || $token === '') {
            return ['ok' => false, 'redirect' => '', 'message' => 'Pay.ir: ' . (string) ($res['json']['errorMessage'] ?? $res['error'] ?? 'خطای نامشخص')];
        }

        Database::query('UPDATE payments SET authority = ?, updated_at = NOW() WHERE id = ?', [$token, $id]);
        return ['ok' => true, 'redirect' => 'https://pay.ir/pg/' . $token, 'message' => 'انتقال به درگاه…'];
    }

    private static function startNextpay(int $id, int $amount, string $callback, array $course): array
    {
        $res = Http::postForm('https://nextpay.org/nx/gateway/token', [
            'api_key'      => self::merchantId(),
            'order_id'     => (string) $id,
            'amount'       => $amount,
            'callback_uri' => $callback,
        ]);

        $code = (int) ($res['json']['code'] ?? 1);
        $transId = (string) ($res['json']['trans_id'] ?? '');

        if ($code !== -1 || $transId === '') {
            return ['ok' => false, 'redirect' => '', 'message' => 'نکست‌پی: ' . (string) ($res['json']['message'] ?? $res['error'] ?? 'خطای نامشخص')];
        }

        Database::query('UPDATE payments SET authority = ?, updated_at = NOW() WHERE id = ?', [$transId, $id]);
        return ['ok' => true, 'redirect' => 'https://nextpay.org/nx/gateway/payment/' . $transId, 'message' => 'انتقال به درگاه…'];
    }

    private static function startManual(int $id): array
    {
        Database::query(
            "UPDATE payments SET authority = ?, updated_at = NOW() WHERE id = ?",
            ['manual-' . $id . '-' . bin2hex(random_bytes(4)), $id]
        );
        return ['ok' => true, 'redirect' => url('/payment/manual/' . $id), 'message' => 'راهنمای واریز'];
    }

    private static function startTest(int $id): array
    {
        Database::query(
            'UPDATE payments SET authority = ?, updated_at = NOW() WHERE id = ?',
            ['test-' . $id . '-' . bin2hex(random_bytes(4)), $id]
        );
        return ['ok' => true, 'redirect' => url('/payment/test/' . $id), 'message' => 'درگاه آزمایشی'];
    }

    /* ═══════════════ بازگشت از درگاه ═══════════════ */

    /**
     * پردازش درخواست بازگشت از درگاه (GET یا POST).
     * @param array $input معمولاً $_REQUEST
     * @return array{ok:bool,message:string,payment:?array}
     */
    public static function callback(array $input, bool $allowTest = false): array
    {
        $authority = '';

        // تشخیص توکن بر اساس پارامترهای هر درگاه
        if (isset($input['Authority'])) $authority = (string) $input['Authority'];          // زرین‌پال
        elseif (isset($input['trackId'])) $authority = (string) $input['trackId'];          // زیبال
        elseif (isset($input['token'])) $authority = (string) $input['token'];              // Pay.ir
        elseif (isset($input['trans_id'])) $authority = (string) $input['trans_id'];        // نکست‌پی
        elseif (isset($input['id']) && isset($input['order_id'])) $authority = (string) $input['id']; // آیدی‌پی

        if ($authority === '') {
            return ['ok' => false, 'message' => self::publicCallbackMessage('پارامترهای بازگشت از درگاه ناقص است.', 'invalid'), 'payment' => null];
        }

        if (!self::ready()) {
            error_log('[payment] payments table missing');
            return ['ok' => false, 'message' => self::publicCallbackMessage('جدول پرداخت‌ها ساخته نشده است.', 'invalid'), 'payment' => null];
        }

        $payment = Database::one(
            'SELECT * FROM payments WHERE authority = ? ORDER BY id DESC LIMIT 1',
            [$authority]
        );
        if (!$payment) {
            return ['ok' => false, 'message' => self::publicCallbackMessage('پرداخت متناظر با این بازگشت پیدا نشد.', 'invalid'), 'payment' => null];
        }
        if ($payment['status'] === 'paid') {
            return ['ok' => true, 'already_paid' => true, 'message' => 'این پرداخت قبلاً تأیید شده است.', 'payment' => $payment];
        }

        // درگاه همیشه از خودِ فاکتور خوانده می‌شود، نه از پارامترهای درخواست (جلوگیری از جعل بازگشت)
        $provider = (string) $payment['provider'];

        try {
            $result = match ($provider) {
                'zarinpal' => self::verifyZarinpal($payment, $input),
                'zibal'    => self::verifyZibal($payment, $input),
                'idpay'    => self::verifyIdpay($payment, $input),
                'payir'    => self::verifyPayir($payment, $input),
                'nextpay'  => self::verifyNextpay($payment, $input),
                'test'     => $allowTest
                    ? ['ok' => true, 'reference' => 'TEST-' . $payment['id'], 'card' => '0000', 'message' => 'پرداخت آزمایشی']
                    : ['ok' => false, 'retryable' => true, 'reference' => '', 'card' => '', 'message' => 'تأیید پرداخت آزمایشی فقط از صفحه‌ی درگاه آزمایشی ممکن است.'],
                default    => ['ok' => false, 'reference' => '', 'card' => '', 'message' => 'درگاه نامشخص'],
            };
        } catch (\Throwable $e) {
            $result = ['ok' => false, 'reference' => '', 'card' => '', 'message' => 'خطا: ' . $e->getMessage()];
        }

        if (empty($result['ok'])) {
            // خطای موقت (قطعی شبکه/۵xx): وضعیت را «ناموفق» نکن تا با تلاش دوباره تأیید شود
            if (!empty($result['retryable'])) {
                self::logFailure('payment.verify_retryable', (int) $payment['id'], (string) ($result['message'] ?? ''));
                return ['ok' => false, 'message' => self::publicCallbackMessage((string) ($result['message'] ?? ''), 'retry'), 'payment' => $payment];
            }

            // انصراف کاربر در درگاه: فاکتور «در انتظار پرداخت» می‌ماند تا بتواند دوباره پرداخت کند
            if (!empty($result['user_canceled'])) {
                return ['ok' => false, 'message' => $result['message'] ?? 'پرداخت لغو شد.', 'payment' => $payment];
            }

            self::markStatus($payment, 'failed', $result['message'] ?? 'ناموفق', (string) ($result['reference'] ?? ''));
            error_log('[payment] verify_failed #' . $payment['id'] . ' ' . ($result['message'] ?? ''));
            return ['ok' => false, 'message' => self::publicCallbackMessage((string) ($result['message'] ?? ''), 'failed'), 'payment' => $payment];
        }

        self::markStatus($payment, 'paid', $result['message'] ?? 'پرداخت موفق', (string) ($result['reference'] ?? ''), (string) ($result['card'] ?? ''));
        $payment = self::find((int) $payment['id']);

        return ['ok' => true, 'message' => $result['message'] ?? 'پرداخت با موفقیت انجام شد.', 'payment' => $payment];
    }

    private static function verifyZarinpal(array $payment, array $input): array
    {
        // مستندات: verify فقط وقتی صدا زده شود که Status = OK باشد.
        $status = (string) ($input['Status'] ?? '');
        if ($status !== '' && strtoupper($status) !== 'OK') {
            return ['ok' => false, 'user_canceled' => true, 'message' => 'پرداخت در درگاه لغو شد یا ناموفق بود.', 'reference' => ''];
        }

        $authority = trim((string) ($payment['authority'] ?? ''));
        if ($authority === '') {
            return ['ok' => false, 'message' => 'کد authority برای این پرداخت ثبت نشده است؛ پرداخت را از ابتدا شروع کنید.', 'reference' => ''];
        }

        // اگر تراکنش روی دامنه‌ی دیگری ساخته شده باشد، دامنه‌ی بعدی هم امتحان می‌شود
        // (verify دوباره‌زدن ضرری ندارد؛ پاسخ ۱۰۱ یعنی قبلاً تأیید شده)
        $res = self::zarinpalPost('/pg/v4/payment/verify.json', [
            'merchant_id' => self::merchantId(),
            'amount'      => self::gatewayAmount((int) $payment['amount_toman']),  // همان مبلغ ریالیِ درخواست
            'authority'   => $authority,
        ], [-51, -54, -55]);

        $code = (int) ($res['json']['data']['code'] ?? 0);

        // ۱۰۰ = تأیید شد · ۱۰۱ = قبلاً تأیید شده بود (هر دو موفق)
        if ($code === 100 || $code === 101) {
            $refId = (string) ($res['json']['data']['ref_id'] ?? '');
            $note  = $code === 101 ? 'پرداخت قبلاً تأیید شده بود و دوباره ثبت نشد.' : 'پرداخت با موفقیت انجام شد.';
            return [
                'ok'        => true,
                'reference' => $refId,
                'card'      => (string) ($res['json']['data']['card_pan'] ?? ''),
                'message'   => $note . ($refId !== '' ? ' کد رهگیری: ' . $refId : ''),
            ];
        }

        // خطای شبکه/سرور زرین‌پال ⇒ وضعیت پرداخت را «ناموفق» نکن؛ ممکن است پول کم شده باشد.
        // verify زرین‌پال idempotent است (دفعه‌ی بعد ۱۰۱ می‌دهد)، پس با یک بار دیگر تلاش مشخص می‌شود.
        if ($res['error'] !== '' || $res['status'] >= 500 || $res['status'] === 0) {
            return [
                'ok' => false, 'reference' => '', 'retryable' => true,
                'message' => 'ارتباط با زرین‌پال برقرار نشد (' . ($res['error'] ?: 'HTTP ' . $res['status']) . '). '
                           . 'اگر مبلغ از حساب شما کم شده، نگران نباشید: صفحه را دوباره باز کنید یا با پشتیبانی تماس بگیرید.',
            ];
        }

        $msg = self::zarinpalMessage(
            is_array($res['json']) ? $res['json'] : [],
            'تأیید پرداخت ناموفق بود (HTTP ' . $res['status'] . ')'
        );

        return ['ok' => false, 'reference' => '', 'message' => 'زرین‌پال: ' . $msg];
    }

    private static function verifyZibal(array $payment, array $input): array
    {
        $res = Http::postJson('https://gateway.zibal.ir/v1/verify', [
            'merchant' => self::merchantId(),
            'trackId'  => (string) $payment['authority'],
        ]);

        $result = (int) ($res['json']['result'] ?? 0);
        if ($result === 100 || $result === 201) {
            return [
                'ok'        => true,
                'reference' => (string) ($res['json']['refNumber'] ?? ($input['refNumber'] ?? '')),
                'card'      => (string) ($res['json']['cardNumber'] ?? ($input['cardNumber'] ?? '')),
                'message'   => 'پرداخت با موفقیت انجام شد.',
            ];
        }
        return ['ok' => false, 'reference' => '', 'message' => 'زیبال: ' . self::zibalMessage($result)];
    }

    private static function verifyIdpay(array $payment, array $input): array
    {
        $res = Http::postJson('https://api.idpay.ir/v1.1/payment/verify', [
            'id'       => (string) $payment['authority'],
            'order_id' => (string) $payment['id'],
        ], [
            'X-API-KEY: ' . self::merchantId(),
            'X-SANDBOX: ' . (self::sandbox() ? '1' : '0'),
        ]);

        $status = (int) ($res['json']['status'] ?? 0);
        if ($status === 100 || $status === 101) {
            return [
                'ok'        => true,
                'reference' => (string) ($res['json']['track_id'] ?? ''),
                'card'      => (string) ($res['json']['payment']['card_no'] ?? ''),
                'message'   => 'پرداخت با موفقیت انجام شد.',
            ];
        }
        return ['ok' => false, 'reference' => '', 'message' => 'آیدی‌پی: ' . (string) ($res['json']['error_message'] ?? 'تأیید ناموفق')];
    }

    private static function verifyPayir(array $payment, array $input): array
    {
        $res = Http::postJson('https://pay.ir/pg/verify', [
            'api'   => self::merchantId(),
            'token' => (string) $payment['authority'],
        ]);

        $status = (int) ($res['json']['status'] ?? 0);
        if ($status === 1) {
            return [
                'ok'        => true,
                'reference' => (string) ($res['json']['transId'] ?? ''),
                'card'      => (string) ($res['json']['cardNumber'] ?? ''),
                'message'   => 'پرداخت با موفقیت انجام شد.',
            ];
        }
        return ['ok' => false, 'reference' => '', 'message' => 'Pay.ir: ' . (string) ($res['json']['errorMessage'] ?? 'تأیید ناموفق')];
    }

    private static function verifyNextpay(array $payment, array $input): array
    {
        $res = Http::postForm('https://nextpay.org/nx/gateway/verify', [
            'api_key'  => self::merchantId(),
            'trans_id' => (string) $payment['authority'],
            'amount'   => self::gatewayAmount((int) $payment['amount_toman']),
            'currency' => 'IRR',
        ]);

        $code = (int) ($res['json']['code'] ?? 1);
        if ($code === 0) {
            return [
                'ok'        => true,
                'reference' => (string) ($res['json']['Shaparak_Ref_Id'] ?? ($input['trans_id'] ?? '')),
                'card'      => (string) ($res['json']['card_holder'] ?? ''),
                'message'   => 'پرداخت با موفقیت انجام شد.',
            ];
        }
        return ['ok' => false, 'reference' => '', 'message' => 'نکست‌پی: ' . (string) ($res['json']['message'] ?? 'تأیید ناموفق')];
    }

    /* ═══════════════ به‌روزرسانی وضعیت ═══════════════ */

    /**
     * فاکتورهای «در انتظار پرداخت»ِ رهاشده را بعد از چند ساعت منقضی می‌کند:
     * فاکتور لغو، کد تخفیف آزاد و ثبت‌نامِ پرداخت‌نشده لغو می‌شود تا کاربر بتواند دوباره ثبت‌نام کند.
     * پرداخت‌های دستی (کارت‌به‌کارت) منقضی نمی‌شوند چون منتظر تأیید مدیر هستند.
     */
    public static function expireStale(int $hours = 24): void
    {
        if (!self::ready()) return;
        try {
            $rows = Database::all(
                "SELECT * FROM payments WHERE status = 'pending' AND provider <> 'manual'
                 AND updated_at < (NOW() - INTERVAL " . max(1, $hours) . " HOUR) ORDER BY id ASC LIMIT 50"
            );
            foreach ($rows as $row) {
                // قبل از لغو، تلاش برای verify نهایی (اگر authority دارد یعنی به درگاه رفته)
                // ممکن است کاربر پول داده ولی تب را بسته باشد
                if ((string)($row['authority'] ?? '') !== '' && in_array((string)$row['provider'], ['zarinpal','zibal','idpay','payir','nextpay'], true)) {
                    try {
                        $verifyResult = self::verifyGateway($row);
                        if (!empty($verifyResult['ok'])) {
                            self::markStatus($row, 'paid', $verifyResult['message'] ?? 'پرداخت تأیید نهایی شد', (string)($verifyResult['reference'] ?? ''), (string)($verifyResult['card'] ?? ''));
                            continue; // لغو نکن
                        }
                    } catch (\Throwable) {
                        // verify خطا داد؛ ادامه می‌دهیم و لغو می‌کنیم
                    }
                }
                self::markStatus($row, 'canceled', 'فاکتور رهاشده منقضی شد');
                Discount::release((int) $row['id']);
                if ((int) $row['enrollment_id'] > 0) {
                    Database::query(
                        "UPDATE enrollments SET status = 'cancelled', decided_at = NOW() WHERE id = ? AND status = 'pending'",
                        [(int) $row['enrollment_id']]
                    );
                }
            }
        } catch (\Throwable) {
            // پاکسازی نباید صفحه را خراب کند
        }
    }

    /**
     * تأیید نهایی پرداخت با درگاه (بدون ورودی از کاربر - برای expireStale استفاده می‌شود)
     * @return array{ok:bool, message?:string, reference?:string, card?:string}
     */
    private static function verifyGateway(array $payment): array
    {
        $provider = (string) ($payment['provider'] ?? '');
        return match ($provider) {
            'zarinpal' => self::verifyZarinpal($payment, ['Status' => 'OK']),
            'zibal'    => self::verifyZibal($payment, []),
            'idpay'    => self::verifyIdpay($payment, []),
            'payir'    => self::verifyPayir($payment, []),
            'nextpay'  => self::verifyNextpay($payment, []),
            default    => ['ok' => false, 'message' => 'provider not supported for auto-verify'],
        };
    }

    /**
     * لغو فاکتورهای باز (در انتظار/ناموفق) یک ثبت‌نام و آزاد کردن کد تخفیفِ آن‌ها.
     * هنگام لغو ثبت‌نام صدا زده می‌شود.
     */
    public static function cancelOpenForEnrollment(int $enrollmentId, int $userId, int $courseId): void
    {
        if (!self::ready()) return;
        try {
            $rows = Database::all(
                "SELECT * FROM payments WHERE status IN ('pending','failed') AND (enrollment_id = ? OR (user_id = ? AND course_id = ?))",
                [$enrollmentId, $userId, $courseId]
            );
            foreach ($rows as $row) {
                self::markStatus($row, 'canceled', 'ثبت‌نام توسط کاربر لغو شد');
                Discount::release((int) $row['id']);
            }
        } catch (\Throwable) {
            // لغو ثبت‌نام نباید به‌خاطر خطای فاکتور شکست بخورد
        }
    }

    public static function markStatus(array $payment, string $status, string $message = '', string $reference = '', string $card = ''): void
    {
        if (!self::ready()) return;
        Database::query(
            'UPDATE payments
                SET status = ?, reference = ?, card_pan = ?, gateway_message = ?, paid_at = ?, updated_at = NOW()
              WHERE id = ?',
            [
                $status,
                mb_substr($reference, 0, 120),
                mb_substr($card, 0, 30),
                mb_substr($message, 0, 255),
                $status === 'paid' ? date('Y-m-d H:i:s') : null,
                (int) $payment['id'],
            ]
        );

        // پرداختِ موفقِ فاکتور شهریهٔ ماهانه → ردیف آن ماه «پرداخت‌شده» شود (چندبار صدا شود مشکلی ندارد)
        if ($status === 'paid' && (int) ($payment['tuition_id'] ?? 0) > 0) {
            try {
                Tuition::onPaymentPaid($payment);
            } catch (\Throwable $e) {
                error_log('[tuition] onPaymentPaid: ' . $e->getMessage());
            }
        }
    }

    private static function zibalMessage(int $code): string
    {
        return match ($code) {
            100 => 'با موفقیت انجام شد',
            102 => 'مرچنت یافت نشد',
            103 => 'مرچنت غیرفعال است',
            104 => 'مبلغ نامعتبر است',
            105 => 'درگاه غیرفعال است',
            106 => 'آدرس بازگشت نامعتبر است',
            201 => 'قبلاً تأیید شده است',
            202 => 'پرداخت انجام نشده است',
            default => 'کد خطای ' . $code,
        };
    }
}
