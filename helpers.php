<?php
declare(strict_types=1);

use App\Core\Auth;
use App\Core\Csrf;
use App\Core\Database;
use App\Core\Flash;

/* ═══════════════════ تنظیمات و مسیرها ═══════════════════ */

function config(?string $key = null, mixed $default = null): mixed
{
    $cfg = $GLOBALS['app_config'] ?? [];
    if ($key === null) return $cfg;
    $value = $cfg;
    foreach (explode('.', $key) as $part) {
        if (!is_array($value) || !array_key_exists($part, $value)) return $default;
        $value = $value[$part];
    }
    return $value;
}

function base_path(): string
{
    static $base = null;
    if ($base !== null) return $base;

    $configured = trim((string) config('base_url', ''));
    if ($configured !== '') {
        $path = parse_url($configured, PHP_URL_PATH);
        $base = rtrim((string) $path, '/');
        return $base;
    }
    $script = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '');
    $dir = rtrim(str_replace('/index.php', '', $script), '/');
    $base = ($dir === '.' || $dir === '/') ? '' : $dir;
    return $base;
}

function url(string $path = '/'): string
{
    if (preg_match('~^https?://~', $path)) return $path;
    return base_path() . '/' . ltrim($path, '/');
}

function absolute_url(string $path = '/'): string
{
    $configured = trim((string) config('base_url', ''));
    if ($configured !== '') {
        return rtrim($configured, '/') . '/' . ltrim($path, '/');
    }
    // اگر base_url تنظیم نشده، از SERVER_NAME استفاده می‌کنیم (نه Host header که قابل تزریق است)
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $host = (string) ($_SERVER['SERVER_NAME'] ?? ($_SERVER['HTTP_HOST'] ?? 'localhost'));
    // جلوگیری از تزریق Host header: فقط اگر SERVER_NAME معتبر باشد
    if (!preg_match('/^[a-zA-Z0-9.\-]+$/', $host)) {
        $host = 'localhost';
    }
    return ($https ? 'https' : 'http') . '://' . $host . url($path);
}

/** http یا https بودن درخواست فعلی (با احترام به base_url تنظیم‌شده). */
function request_scheme(): string
{
    $configured = trim((string) config('base_url', ''));
    if ($configured !== '' && str_starts_with($configured, 'https://')) return 'https';
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
        || (($_SERVER['SERVER_PORT'] ?? '') === '443');
    return $https ? 'https' : 'http';
}

/** میزبان سایت اصلی (مثلاً khanenoor.ir)، حتی وقتی روی blog.khanenoor.ir هستیم. */
function main_host(): string
{
    $cur = mb_strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
    $cur = (string) preg_replace('~:\d+$~', '', $cur);
    if ($cur === '') return '';

    $sub = blog_subdomain();
    if ($sub !== '' && $cur === $sub) {
        $labels = explode('.', $cur);
        array_shift($labels);
        if (count($labels) >= 2) return implode('.', $labels);
    }
    if (str_starts_with($cur, 'blog.')) return substr($cur, 5);
    return $cur;
}

/**
 * آدرس یک صفحه‌ی «سایت اصلی».
 * روی دامنه‌ی اصلی مثل url() رفتار می‌کند؛ ولی روی زیردامنه‌ی وبلاگ آدرس کامل دامنه‌ی اصلی را می‌دهد
 * تا دکمه‌های «بازگشت به سایت»، منو، لوگو و پنل کاربر را دوباره به وبلاگ برنگردانند.
 */
function site_url(string $path = '/'): string
{
    if (preg_match('~^https?://~', $path)) return $path;
    if (!is_blog_subdomain()) return url($path);

    $configured = rtrim(trim((string) config('base_url', '')), '/');
    if ($configured !== '') {
        $cfgHost = mb_strtolower((string) parse_url($configured, PHP_URL_HOST));
        $curHost = mb_strtolower((string) preg_replace('~:\d+$~', '', (string) ($_SERVER['HTTP_HOST'] ?? '')));
        if ($cfgHost !== '' && $cfgHost !== $curHost) {
            return $configured . '/' . ltrim($path, '/');
        }
    }
    $host = main_host();
    if ($host === '') return url($path);
    return request_scheme() . '://' . $host . '/' . ltrim($path, '/');
}

function client_ip(): string
{
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    return mb_substr($ip, 0, 45);
}

function server_ip(): string
{
    foreach (['SERVER_ADDR', 'LOCAL_ADDR'] as $key) {
        $ip = (string) ($_SERVER[$key] ?? '');
        if ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP)) return $ip;
    }
    $host = (string) gethostbyname((string) gethostname());
    return filter_var($host, FILTER_VALIDATE_IP) ? $host : 'نامشخص';
}

function asset(string $path): string
{
    $file = APP_ROOT . '/assets/' . ltrim($path, '/');
    $v = is_file($file) ? substr((string) filemtime($file), -6) : '1';
    return url('/assets/' . ltrim($path, '/')) . '?v=' . $v;
}

function upload_url(?string $path): ?string
{
    // فایل‌های آپلودشده همیشه از دامنه‌ی اصلی سرو می‌شوند (سریع‌تر و با پشتیبانی کامل از پخش ویدیو)
    return $path ? site_url('/uploads/' . ltrim($path, '/')) : null;
}

function current_path(): string
{
    $uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
    $uri = rawurldecode($uri);
    $base = base_path();
    if ($base !== '' && str_starts_with($uri, $base)) {
        $uri = substr($uri, strlen($base));
    }
    $uri = '/' . trim($uri, '/');
    return $uri === '//' ? '/' : $uri;
}

function redirect(string $path, int $code = 302): never
{
    header('Location: ' . url($path), true, $code);
    exit;
}

function back(string $fallback = '/'): never
{
    $ref = $_SERVER['HTTP_REFERER'] ?? '';
    $host = $_SERVER['HTTP_HOST'] ?? '';
    if ($ref && $host) {
        $refHost = (string) parse_url($ref, PHP_URL_HOST);
        if ($refHost !== '' && mb_strtolower($refHost) === mb_strtolower((string) preg_replace('~:\d+$~', '', $host))) {
            header('Location: ' . $ref);
            exit;
        }
    }
    redirect($fallback);
}

function is_post(): bool
{
    return ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
}

/* ═══════════════════ خروجی و امنیت ═══════════════════ */

function e(mixed $value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function csrf_field(): string
{
    return '<input type="hidden" name="_token" value="' . e(Csrf::token()) . '">';
}

function flash(string $type, string $message): void
{
    Flash::add($type, $message);
}

function old(string $key, mixed $default = ''): mixed
{
    return Flash::old($key, $default);
}

function auth_user(): ?array
{
    return Auth::user();
}

function auth_check(): bool
{
    return Auth::check();
}

function require_role(string|array $roles): array
{
    return Auth::requireRole((array) $roles);
}

/** آیا مدیر در حال کار به‌جای یک کاربر است؟ */
function is_impersonating(): bool
{
    return Auth::isImpersonating();
}

/** مدیرِ واقعی پشت نشست (id, full_name, role, status) یا null. */
function impersonator(): ?array
{
    return Auth::impersonator();
}

/* ═══════════════════ نمایش ═══════════════════ */

function view(string $template, array $data = [], string $layout = 'public'): string
{
    return \App\Core\View::render($template, $data, $layout);
}

/** یک قطعه‌ی نمایشی را به‌صورت رشته برمی‌گرداند (برای درج داخل قالب). */
function partial(string $template, array $data = []): string
{
    return \App\Core\View::capture($template, $data);
}

/* ═══════════════════ تنظیمات سایت ═══════════════════ */

function settings(bool $fresh = false): array
{
    static $cache = null;
    if ($fresh) $cache = null;
    if ($cache !== null) return $cache;
    $cache = [];
    try {
        foreach (Database::all('SELECT `key`, `value` FROM settings') as $row) {
            $cache[$row['key']] = $row['value'];
        }
    } catch (\Throwable) {
        $cache = [];
    }
    return $cache;
}

function setting(string $key, mixed $default = ''): mixed
{
    return settings()[$key] ?? $default;
}

/**
 * لینک نقشه‌ی نشانی مؤسسه (با کلیک روی نشانی باز می‌شود).
 * تا وقتی در پنل مدیر ذخیره نشده، لینک پیش‌فرض مؤسسه؛ اگر مدیر عمداً خالی بگذارد، لینکی نمایش داده نمی‌شود.
 * فقط آدرس https پذیرفته می‌شود.
 */
function map_url(): string
{
    $all = settings();
    $url = array_key_exists('contact_map_url', $all)
        ? trim((string) $all['contact_map_url'])
        : 'https://maps.app.goo.gl/xqvQSjkR1cAcXCNd8';
    return preg_match('~^https://[^\s<>"\']+$~i', $url) ? $url : '';
}

/* ═══════════════════ متن و اعداد ═══════════════════ */

function fa_num(string|int|float|null $value): string
{
    $digits = ['0','1','2','3','4','5','6','7','8','9'];
    $fa     = ['۰','۱','۲','۳','۴','۵','۶','۷','۸','۹'];
    return str_replace($digits, $fa, (string) $value);
}

function en_num(string $value): string
{
    $fa = ['۰','۱','۲','۳','۴','۵','۶','۷','۸','۹','٠','١','٢','٣','٤','٥','٦','٧','٨','٩'];
    $en = ['0','1','2','3','4','5','6','7','8','9','0','1','2','3','4','5','6','7','8','9'];
    return str_replace($fa, $en, $value);
}

function money(int|float|null $toman, bool $free = true): string
{
    $toman = (int) $toman;
    if ($toman === 0 && $free) return 'رایگان';
    return fa_num(number_format($toman)) . ' تومان';
}

function excerpt(?string $text, int $limit = 120): string
{
    $text = trim(preg_replace('/\s+/u', ' ', strip_tags((string) $text)));
    if (mb_strlen($text) <= $limit) return $text;
    return rtrim(mb_substr($text, 0, $limit)) . '…';
}

function initials(?string $name): string
{
    // عنوان‌های رایج حذف می‌شوند تا حرف اولِ نام واقعی نمایش داده شود
    static $titles = ['استاد', 'استادِ', 'مهندس', 'دکتر', 'حاج', 'حاجی', 'آقای', 'خانم', 'سید', 'سیده', 'شیخ', 'مربی'];
    $parts = array_values(array_filter(
        preg_split('/\s+/u', trim($name)) ?: [],
        static fn (string $w): bool => $w !== '' && !in_array($w, $titles, true)
    ));
    if (!$parts) $parts = preg_split('/\s+/u', trim($name)) ?: [''];
    $first = mb_substr($parts[0] ?? '', 0, 1);
    $last  = count($parts) > 1 ? mb_substr(end($parts), 0, 1) : '';
    return trim($first . ' ' . $last);
}

function normalize_phone(string $phone): string
{
    $phone = en_num(trim($phone));
    $phone = preg_replace('/[^0-9+]/', '', $phone) ?? '';
    if (str_starts_with($phone, '+98')) $phone = '0' . substr($phone, 3);
    elseif (str_starts_with($phone, '0098')) $phone = '0' . substr($phone, 4);
    elseif (str_starts_with($phone, '98') && strlen($phone) === 12) $phone = '0' . substr($phone, 2);
    elseif (strlen($phone) === 10 && str_starts_with($phone, '9')) $phone = '0' . $phone;
    return $phone;
}

function valid_phone(string $phone): bool
{
    return (bool) preg_match('/^09\d{9}$/', $phone);
}

/* ═══════════════════ تاریخ شمسی ═══════════════════ */

/**
 * میلادی → شمسی (بدون وابستگی خارجی)
 * @return array{0:int,1:int,2:int} [سال, ماه, روز]
 */
function g2j(int $gy, int $gm, int $gd): array
{
    $g_d_m = [0, 31, 59, 90, 120, 151, 181, 212, 243, 273, 304, 334];
    $gy2 = ($gm > 2) ? ($gy + 1) : $gy;
    $days = 355666 + (365 * $gy) + intdiv($gy2 + 3, 4) - intdiv($gy2 + 99, 100)
        + intdiv($gy2 + 399, 400) + $gd + $g_d_m[$gm - 1];
    $jy = -1595 + 33 * intdiv($days, 12053);
    $days %= 12053;
    $jy += 4 * intdiv($days, 1461);
    $days %= 1461;
    if ($days > 365) {
        $jy += intdiv($days - 1, 365);
        $days = ($days - 1) % 365;
    }
    if ($days < 186) {
        $jm = 1 + intdiv($days, 31);
        $jd = 1 + $days % 31;
    } else {
        $jm = 7 + intdiv($days - 186, 30);
        $jd = 1 + ($days - 186) % 30;
    }
    return [$jy, $jm, $jd];
}

/**
 * شمسی → میلادی
 * @return array{0:int,1:int,2:int} [سال, ماه, روز] میلادی
 */
function j2g(int $jy, int $jm, int $jd): array
{
    $jy += 1595;
    $days = -355668 + (365 * $jy) + (intdiv($jy, 33) * 8) + intdiv(($jy % 33) + 3, 4) + $jd
        + (($jm < 7) ? ($jm - 1) * 31 : (($jm - 7) * 30) + 186);
    $gy = 400 * intdiv($days, 146097);
    $days %= 146097;
    if ($days > 36524) {
        $gy += 100 * intdiv(--$days, 36524);
        $days %= 36524;
        if ($days >= 365) $days++;
    }
    $gy += 4 * intdiv($days, 1461);
    $days %= 1461;
    if ($days > 365) {
        $gy += intdiv($days - 1, 365);
        $days = ($days - 1) % 365;
    }
    $gd = $days + 1;
    $sal_a = [0, 31, ($gy % 4 === 0 && ($gy % 100 !== 0 || $gy % 400 === 0)) ? 29 : 28,
              31, 30, 31, 30, 31, 31, 30, 31, 30, 31];
    $gm = 0;
    while ($gm < 13 && $gd > $sal_a[$gm]) {
        $gd -= $sal_a[$gm];
        $gm++;
    }
    return [$gy, $gm, $gd];
}

/**
 * تبدیل یک تاریخ ورودی (شمسی یا میلادی یا آماده) به «Y-m-d» میلادی.
 * ورودی‌های پذیرفته‌شده: ۱۴۰۴/۰۸/۱۰ · 1404-8-10 · 2026-11-01 · «۱۴۰۴/۰۸/۱۰»
 */
function to_iso_date(?string $input): ?string
{
    $value = trim(en_num((string) $input));
    if ($value === '') return null;

    // YYYY/MM/DD یا YYYY-MM-DD
    if (preg_match('/^(\d{4})[\/\-.](\d{1,2})[\/\-.](\d{1,2})$/', $value, $m)) {
        $y = (int) $m[1];
        $mo = (int) $m[2];
        $d = (int) $m[3];
        if ($mo >= 1 && $mo <= 12 && $d >= 1 && $d <= 31) {
            // سال کمتر از ۱۷۰۰ ⇒ شمسی
            if ($y < 1700) {
                [$gy, $gm, $gd] = j2g($y, $mo, $d);
                // روز ناموجود (مثل ۳۱ مهر یا ۳۰ اسفندِ سال غیرکبیسه) به ماه بعد نمی‌لغزد:
                // برگشت به شمسی باید دقیقاً همان ورودی باشد
                if (g2j($gy, $gm, $gd) != [$y, $mo, $d]) return null;
            } else {
                [$gy, $gm, $gd] = [$y, $mo, $d];
            }
            if (checkdate($gm, $gd, $gy)) {
                return sprintf('%04d-%02d-%02d', $gy, $gm, $gd);
            }
        }
        return null;
    }

    $ts = strtotime($value);
    return $ts === false ? null : date('Y-m-d', $ts);
}

/**
 * زمان انتشار مقاله از فرم: تاریخ شمسی (published_date) + ساعت (published_time).
 * اگر فرم قدیمی (published_at) فرستاده شده باشد هم پذیرفته می‌شود.
 * خروجی: «Y-m-d H:i:s» میلادی یا null.
 */
function publish_input_to_datetime(): ?string
{
    $date = trim((string) ($_POST['published_date'] ?? ''));
    if ($date !== '') {
        $iso = to_iso_date($date);
        if ($iso === null) return null;
        $time = trim(en_num((string) ($_POST['published_time'] ?? '')));
        if (!preg_match('/^(\d{1,2}):(\d{2})/', $time, $m) || (int) $m[1] > 23 || (int) $m[2] > 59) {
            $m = [0, 8, 0]; // اگر ساعت خالی بود: ۸ صبح
        }
        return sprintf('%s %02d:%02d:00', $iso, (int) $m[1], (int) $m[2]);
    }
    $legacy = trim((string) ($_POST['published_at'] ?? ''));
    if ($legacy === '') return null;
    $ts = strtotime(str_replace('T', ' ', $legacy));
    return $ts === false ? null : date('Y-m-d H:i:s', $ts);
}

/** تاریخ میلادی «Y-m-d» → رشته‌ی شمسی «۱۴۰۴/۰۸/۱۰» (برای مقداردهی فیلدها) */
function jalali_input_value(?string $date): string
{
    if (!$date) return '';
    $ts = strtotime($date);
    if ($ts === false) return '';
    [$jy, $jm, $jd] = g2j((int) date('Y', $ts), (int) date('n', $ts), (int) date('j', $ts));
    return fa_num(sprintf('%04d/%02d/%02d', $jy, $jm, $jd));
}

function j_month_name(int $m): string
{
    return ['فروردین','اردیبهشت','خرداد','تیر','مرداد','شهریور','مهر','آبان','آذر','دی','بهمن','اسفند'][$m - 1] ?? '';
}

function j_day_name(int $timestamp): string
{
    return ['یکشنبه','دوشنبه','سه‌شنبه','چهارشنبه','پنجشنبه','جمعه','شنبه'][(int) date('w', $timestamp)];
}

/** «۱۴ آبان ۱۴۰۴» */

function j_date(?string $datetime, bool $withDay = false): string {
    return jdate($datetime, $withDay);
}
function jdate(?string $datetime, bool $withDay = false): string
{
    if (!$datetime) return '—';
    $ts = strtotime($datetime);
    if ($ts === false) return '—';
    [$jy, $jm, $jd] = g2j((int) date('Y', $ts), (int) date('n', $ts), (int) date('j', $ts));
    $out = fa_num($jd) . ' ' . j_month_name($jm) . ' ' . fa_num($jy);
    return $withDay ? j_day_name($ts) . '، ' . $out : $out;
}

/** «۱۴۰۴/۰۸/۰۱» */
function jdate_short(?string $datetime): string
{
    if (!$datetime) return '—';
    $ts = strtotime($datetime);
    if ($ts === false) return '—';
    [$jy, $jm, $jd] = g2j((int) date('Y', $ts), (int) date('n', $ts), (int) date('j', $ts));
    return fa_num(sprintf('%04d/%02d/%02d', $jy, $jm, $jd));
}

function jdatetime(?string $datetime, bool $withDay = false): string
{
    if (!$datetime) return '—';
    return jdate($datetime, $withDay) . '، ساعت ' . fa_num(date('H:i', strtotime($datetime)));
}

function jrelative(?string $datetime): string
{
    if (!$datetime) return '';
    $ts = strtotime(date('Y-m-d', strtotime($datetime)));
    $today = strtotime(date('Y-m-d'));
    $diff = (int) round(($ts - $today) / 86400);
    return match (true) {
        $diff === 0  => 'امروز',
        $diff === 1  => 'فردا',
        $diff === -1 => 'دیروز',
        $diff > 1 && $diff <= 7 => fa_num($diff) . ' روز آینده',
        default => '',
    };
}

function to_mysql_datetime(string $local, string $time = '00:00:00'): ?string
{
    $local = trim(en_num($local));
    if ($local === '') return null;

    // تاریخ تنها (شمسی یا میلادی) → با ساعت داده‌شده
    if (preg_match('/^\d{4}[\/\-.]\d{1,2}[\/\-.]\d{1,2}$/', $local)) {
        $iso = to_iso_date($local);
        return $iso ? $iso . ' ' . $time : null;
    }

    $ts = strtotime($local);
    return $ts ? date('Y-m-d H:i:s', $ts) : null;
}

/* ═══════════════════ برچسب‌های وضعیت ═══════════════════ */

function course_statuses(): array
{
    return [
        'draft'     => ['پیش‌نویس', 'neutral'],
        'published' => ['منتشرشده', 'success'],
        'soon'      => ['به‌زودی', 'info'],
        'closed'    => ['ظرفیت تکمیل', 'warning'],
        'archived'  => ['بایگانی', 'neutral'],
    ];
}

function enrollment_statuses(): array
{
    return [
        'pending'   => ['در انتظار تأیید', 'warning'],
        'active'    => ['فعال', 'success'],
        'waitlist'  => ['لیست انتظار', 'info'],
        'rejected'  => ['رد شده', 'danger'],
        'cancelled' => ['لغو شده', 'neutral'],
        'completed' => ['تکمیل شده', 'gold'],
    ];
}

function attendance_statuses(): array
{
    return [
        'present' => ['حاضر', 'success'],
        'absent'  => ['غایب', 'danger'],
        'late'    => ['تأخیر', 'warning'],
        'excused' => ['موجه', 'info'],
    ];
}

function levels(): array
{
    return ['beginner' => 'مقدماتی', 'intermediate' => 'متوسط', 'advanced' => 'پیشرفته'];
}

function deliveries(): array
{
    return ['online' => 'آنلاین', 'onsite' => 'حضوری', 'hybrid' => 'ترکیبی'];
}

function roles(): array
{
    return ['student' => 'قرآن‌آموز', 'teacher' => 'استاد', 'admin' => 'مدیر'];
}

function status_badge(string $map, string $status): string
{
    $all = match ($map) {
        'course'       => course_statuses(),
        'enrollment'   => enrollment_statuses(),
        'attendance'   => attendance_statuses(),
        'payment'      => \App\Core\Payment::statuses(),
        'blog'         => blog_statuses(),
        'blog_comment' => blog_comment_statuses(),
        default        => [],
    };
    [$label, $tone] = $all[$status] ?? [$status, 'neutral'];
    return '<span class="badge badge--' . e($tone) . '">' . e($label) . '</span>';
}

function old_status_badge(string $map, string $status): string
{
    $all = match ($map) {
        'course'     => course_statuses(),
        'enrollment' => enrollment_statuses(),
        'attendance' => attendance_statuses(),
        'payment'    => \App\Core\Payment::statuses(),
        default      => [],
    };
    [$label, $tone] = $all[$status] ?? [$status, 'neutral'];
    return '<span class="badge badge--' . e($tone) . '">' . e($label) . '</span>';
}


/* ═══════════════════ وبلاگ و زیردامنه ═══════════════════ */

function blog_statuses(): array
{
    return [
        'published' => ['منتشر شده', 'emerald'],
        'draft'     => ['پیش‌نویس', 'neutral'],
        'scheduled' => ['زمان‌بندی شده', 'gold'],
        'archived'  => ['بایگانی شده', 'muted'],
    ];
}

function blog_comment_statuses(): array
{
    return [
        'approved' => ['تأیید شده', 'emerald'],
        'pending'  => ['در انتظار بررسی', 'gold'],
        'rejected' => ['رد شده', 'danger'],
        'spam'     => ['اسپم', 'muted'],
    ];
}

/**
 * لقب نمایشی فرستنده‌ی نظر (کنار نام).
 * مهمان (بدون حساب) = «کاربر مهمان»؛ مدیر = «مدیریت خانه قرآن»؛ استاد = «استاد»؛ دانشجو = «قرآن‌آموز».
 * اگر کاربر دسترسی نویسندگی وبلاگ هم داشته باشد، فقط یک نماد مداد کنار لقب می‌آید (بدون اشاره‌ی مستقیم).
 * ردیف نظر باید ستون‌های user_id، user_role و user_can_post را داشته باشد (JOIN با users).
 * @return array{label:string, tone:string, pen:bool}
 */
function comment_role_badge(array $c): array
{
    $hasUser = !empty($c['user_id']) && isset($c['user_role']) && $c['user_role'] !== null;
    if (!$hasUser) return ['label' => 'کاربر مهمان', 'tone' => 'muted', 'pen' => false];

    $role = (string) $c['user_role'];
    [$label, $tone] = match ($role) {
        'admin'   => ['مدیریت خانه قرآن', 'gold'],
        'teacher' => ['استاد', 'emerald'],
        'student' => ['قرآن‌آموز', 'emerald'],
        default   => ['کاربر', 'muted'],
    };
    return ['label' => $label, 'tone' => $tone, 'pen' => !empty($c['user_can_post'])];
}

/** نام فرستنده برای نمایش (پسوند قدیمیِ «(مدیر)» که پیش‌تر به نام پاسخ‌های مدیر چسبانده می‌شد حذف می‌شود). */
function comment_display_name(array $c): string
{
    $name = (string) ($c['author_name'] ?? '');
    return trim((string) preg_replace('/\s*\(مدیر\)\s*$/u', '', $name));
}

/** نشان لقب فرستنده به‌صورت HTML آماده‌ی درج. */
function comment_role_badge_html(array $c): string
{
    $b = comment_role_badge($c);
    $pen = $b['pen']
        ? ' <span class="comment-pen" title="" aria-hidden="true">' . icon('edit', 'icon-xs') . '</span>'
        : '';
    return '<span class="badge badge--' . e($b['tone']) . ' badge--xs">' . e($b['label']) . $pen . '</span>';
}

function can_write_blog(?array $user = null): bool
{
    $u = $user ?? auth_user();
    if (!$u) return false;
    if (($u['role'] ?? '') === 'admin') return true;
    return !empty($u['can_post_blog']);
}

function blog_subdomain(): string
{
    $raw = trim((string) setting('blog_subdomain', ''));
    if ($raw === '') return '';
    $host = mb_strtolower($raw);
    $host = (string) preg_replace('~^[a-z]+://~i', '', $host);
    $host = (string) preg_split('~[/?#]~', $host)[0];
    $host = rtrim(trim($host), '.');
    $host = (string) preg_replace('~:\d+$~', '', $host);
    if (!preg_match('/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)+$/', $host)) {
        return '';
    }
    return $host;
}

function is_blog_subdomain(?string $customHost = null): bool
{
    $currentHost = mb_strtolower((string) ($customHost ?? $_SERVER['HTTP_HOST'] ?? ''));
    $currentHost = (string) preg_replace('~:\d+$~', '', $currentHost);
    if ($currentHost === '') return false;

    if (str_starts_with($currentHost, 'blog.')) {
        return true;
    }

    $sub = blog_subdomain();
    return $sub !== '' && $currentHost === $sub;
}

function blog_post_status_badge(string $status): string
{
    $all = blog_statuses();
    [$label, $tone] = $all[$status] ?? [$status, 'neutral'];
    return '<span class="badge badge--' . e($tone) . '">' . e($label) . '</span>';
}

function blog_comment_status_badge(string $status): string
{
    $all = blog_comment_statuses();
    [$label, $tone] = $all[$status] ?? [$status, 'neutral'];
    return '<span class="badge badge--' . e($tone) . '">' . e($label) . '</span>';
}

function blog_markdown(string $text): string
{
    return markdown_to_html($text);
}

function blog_url(string $path = '/'): string
{
    $sub = blog_subdomain();
    $path = '/' . ltrim($path, '/');
    $currentHost = mb_strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
    $currentHost = (string) preg_replace('~:\d+$~', '', $currentHost);

    if ($sub !== '') {
        if ($currentHost === $sub) {
            return url($path);
        }
        return request_scheme() . '://' . $sub . ($path === '/' ? '' : $path);
    }
    // زیردامنه‌ی وبلاگ در تنظیمات ثبت نشده، ولی همین الان روی blog.* هستیم: در همان میزبان بمان
    if (is_blog_subdomain()) {
        return url($path);
    }
    return url('/blog' . ($path === '/' ? '' : $path));
}

function blog_post_url(array|string $post): string
{
    $slug = is_array($post) ? ($post['slug'] ?? '') : $post;
    return blog_url('/' . ltrim($slug, '/'));
}

function blog_category_url(array|string $cat): string
{
    $slug = is_array($cat) ? ($cat['slug'] ?? '') : $cat;
    return blog_url('/category/' . ltrim($slug, '/'));
}

function blog_tag_url(string $tag): string
{
    return blog_url('/tag/' . rawurlencode(trim($tag)));
}

function reading_time(string $content): int
{
    $words = count(preg_split('/\s+/u', strip_tags($content), -1, PREG_SPLIT_NO_EMPTY) ?: []);
    return max(1, (int) ceil($words / 180));
}

function markdown_to_html(string $text): string
{
    $text = str_replace(["\r\n", "\r"], "\n", $text);

    // بلوک‌های آماده (HTML امن) در جایگزین موقت نگهداری می‌شوند و بعد از escape کردن متن، دوباره درج می‌شوند.
    // (نام جایگزین عمداً بدون «_» است تا با قاعده‌ی «_ایتالیک_» تداخل نکند)
    $blocks = [];
    $stash = static function (string $html) use (&$blocks): string {
        $idx = count($blocks);
        $blocks[$idx] = $html;
        return "%%BLK{$idx}%%";
    };

    // بلوک کد
    $text = preg_replace_callback('/```([a-zA-Z0-9_-]*)\n([\s\S]*?)```/u', function ($m) use ($stash) {
        $lang = htmlspecialchars($m[1] ?: 'text', ENT_QUOTES, 'UTF-8');
        $code = htmlspecialchars(trim($m[2]), ENT_QUOTES, 'UTF-8');
        return $stash('<pre class="code-block" data-lang="' . $lang . '"><code>' . $code . '</code></pre>');
    }, $text) ?? $text;

    // آیه‌ی قرآن
    $text = preg_replace_callback('/:::quran\s*([\s\S]*?):::/u', function ($m) use ($stash) {
        return $stash('<div class="quran-callout"><div class="quran-callout__icon">' . icon('quran', 'icon') . '</div><blockquote class="quran-verse">' . nl2br(trim(htmlspecialchars($m[1], ENT_QUOTES, 'UTF-8'))) . '</blockquote></div>');
    }, $text) ?? $text;

    // ویدیوی جاسازی‌شده در میان متن (یوتیوب/آپارات/ویمئو/mp4)
    // ویدیوی جاسازی‌شده در میان متن (یوتیوب/آپارات/ویمئو/mp4)
    // از data-attribute استفاده می‌شود تا از تداخل quotes جلوگیری شود
    $text = preg_replace_callback('/:::video\s*([\s\S]*?):::/u', function ($m) use ($stash) {
        $raw = trim($m[1]);
        $lines = preg_split('/\R/u', $raw, 2);
        $link = trim($lines[0] ?? '');
        $caption = trim($lines[1] ?? '');
        if ($link === '') return $stash('<div class="video-inline-error" style="color:#a93b34;padding:12px;border:1px solid #f0c0be;border-radius:8px">لینک ویدیو مشخص نشده است.</div>');

        $parsed = \App\Core\BlogMedia::parseLink($link);
        if ($parsed === null) {
            return $stash('<div class="video-inline-error" style="color:#a93b34;padding:12px;border:1px solid #f0c0be;border-radius:8px">لینک ویدیو شناخته نشد: ' . htmlspecialchars(mb_substr($link, 0, 100)) . '</div>');
        }

        if ($parsed['kind'] === 'embed') {
            $embedSrc = \App\Core\BlogMedia::embedSrc($parsed['provider'], $parsed['ext_id'] ?? '');
            $providerLabel = \App\Core\BlogMedia::providerLabel($parsed['provider']);
            $thumb = \App\Core\BlogMedia::thumb($parsed['provider'], $parsed['ext_id'] ?? '');
            $videoTitle = $caption !== '' ? $caption : $providerLabel;
            $captionHtml = $caption !== '' ? '<figcaption style="text-align:center;margin-top:8px;color:#666">' . htmlspecialchars($caption) . '</figcaption>' : '';

            // ساخت HTML با متغیرهای جداگانه برای جلوگیری از تداخل quote‌ها
            $html = '<figure class="video-inline" style="margin:20px 0">';
            $html .= '<div class="video-facade" data-video-src="' . htmlspecialchars($embedSrc) . '" data-video-title="' . htmlspecialchars($videoTitle) . '" style="position:relative;width:100%;padding-bottom:56.25%;background:#1a1a2e;border-radius:12px;overflow:hidden;cursor:pointer">';
            if ($thumb) {
                $html .= '<div style="position:absolute;inset:0;background-image:url(' . htmlspecialchars($thumb) . ');background-size:cover;background-position:center;display:flex;align-items:center;justify-content:center"></div>';
            } else {
                $html .= '<div style="position:absolute;inset:0;display:flex;align-items:center;justify-content:center;color:#fff;font-size:1rem;opacity:0.7"></div>';
            }
            $html .= '<div style="position:absolute;top:50%;left:50%;transform:translate(-50%,-50%);width:60px;height:60px;background:rgba(255,255,255,0.9);border-radius:50%;display:flex;align-items:center;justify-content:center">';
            $html .= '<svg viewBox="0 0 24 24" width="28" height="28" fill="#c0392b"><path d="M8 5.5v13a1 1 0 0 0 1.5.86l11-6.5a1 1 0 0 0 0-1.72l-11-6.5A1 1 0 0 0 8 5.5z"/></svg>';
            $html .= '</div>';
            $html .= '<div style="position:absolute;bottom:10px;right:12px;background:rgba(0,0,0,0.6);color:#fff;padding:3px 10px;border-radius:20px;font-size:0.75rem">' . htmlspecialchars($providerLabel) . '</div>';
            $html .= '</div>';
            $html .= $captionHtml . '</figure>';
            return $stash($html);
        }

        // ویدیوی مستقیم mp4/webm
        $captionHtml = $caption !== '' ? '<figcaption style="text-align:center;margin-top:8px;color:#666">' . htmlspecialchars($caption) . '</figcaption>' : '';
        return $stash('<figure class="video-inline" style="margin:20px 0">'
            . '<video controls preload="metadata" playsinline style="width:100%;max-height:500px;border-radius:12px" src="' . htmlspecialchars($parsed['url']) . '"></video>'
            . $captionHtml . '</figure>');
    }, $text) ?? $text;

    // کادرهای توضیحی
    $text = preg_replace_callback('/:::(info|warning|success|tip)\s*([\s\S]*?):::/u', function ($m) use ($stash) {
        $body = nl2br(trim(htmlspecialchars($m[2], ENT_QUOTES, 'UTF-8')));
        return $stash('<div class="callout callout--' . $m[1] . '">' . $body . '</div>');
    }, $text) ?? $text;

    // ⚠ امنیت: هر چیز دیگر (از جمله تگ‌های HTML که نویسنده تایپ کرده) escape می‌شود تا XSS ممکن نباشد.
    $text = htmlspecialchars($text, ENT_QUOTES, 'UTF-8');

    // Images و Links — قبل از قواعد bold/italic پردازش می‌شوند و تگ‌های ساخته‌شده (با آدرس داخلشان)
    // در جایگزین موقت نگهداری می‌شوند؛ تا «_» و «*» داخل آدرس (مثل my_photo_1.jpg) خراب نشود.
    // فقط آدرس http(s) یا مسیر داخلی (نه «//» که آدرس بدون پروتکل و خطر هدایت به سایت دیگر است).
    $text = preg_replace_callback('/!\[(.*?)\]\(((?:https?:\/\/|\/(?!\/))[^\s\)]+)\)/u', function ($m) use ($stash) {
        $tag = $stash('<img src="' . $m[2] . '" alt="' . $m[1] . '" loading="lazy">');
        return '<figure class="blog-image">' . $tag . '<figcaption>' . $m[1] . '</figcaption></figure>';
    }, $text) ?? $text;

    // لینک‌ها: فقط http(s) یا مسیر داخلی (نه //)
    $text = preg_replace_callback('/\[(.*?)\]\((https?:\/\/[^\s\)]+)\)/u', function ($m) use ($stash) {
        $href = $m[2];
        if (str_contains($href, '\\')) return $m[0]; // جلوگیری از /\evil.com
        $open = $stash('<a href="' . $href . '" target="_blank" rel="noopener noreferrer" class="blog-link">');
        return $open . $m[1] . ' ' . icon('arrow-left', 'icon-xs') . '</a>';
    }, $text) ?? $text;
    $text = preg_replace_callback('/\[(.*?)\]\((\/(?!\/)[^\s\)]+)\)/u', function ($m) use ($stash) {
        $href = $m[2];
        if (str_contains($href, '\\')) return $m[0];
        $open = $stash('<a href="' . $href . '" class="blog-link">');
        return $open . $m[1] . '</a>';
    }, $text) ?? $text;

    // Headings
    $text = preg_replace('/^#### (.*?)$/m', '<h4 class="blog-h4">$1</h4>', $text) ?? $text;
    $text = preg_replace('/^### (.*?)$/m', '<h3 class="blog-h3">$1</h3>', $text) ?? $text;
    $text = preg_replace('/^## (.*?)$/m', '<h2 class="blog-h2">$1</h2>', $text) ?? $text;
    $text = preg_replace('/^# (.*?)$/m', '<h2 class="blog-h2">$1</h2>', $text) ?? $text;

    // Blockquotes (علامت «>» بعد از escape به &gt; تبدیل شده است)
    $text = preg_replace('/^&gt; (.*?)$/m', '<blockquote class="blog-quote">$1</blockquote>', $text) ?? $text;

    // Horizontal Rule
    $text = preg_replace('/^(\-{3,}|\*{3,})$/m', '<hr class="blog-divider">', $text) ?? $text;

    // Inline Code (قبل از bold/italic پردازش شود تا `my_var_x` ایتالیک نشود)
    $text = preg_replace_callback('/`([^`\n]+)`/u', function ($m) use ($stash) {
        return $stash('<code class="inline-code">' . $m[1] . '</code>');
    }, $text) ?? $text;

    // Inline elements: Bold, Italic, Strikethrough
    // _ فقط در مرز کلمه ایتالیک است (جلوگیری از my_var_x)
    $text = preg_replace('/\*\*(.*?)\*\*/su', '<strong>$1</strong>', $text) ?? $text;
    $text = preg_replace('/__(.*?)__/su', '<strong>$1</strong>', $text) ?? $text;
    $text = preg_replace('/\*([^*\n]+)\*/su', '<em>$1</em>', $text) ?? $text;
    $text = preg_replace('/(?<!\w)_([^_\n]+)_(?!\w)/su', '<em>$1</em>', $text) ?? $text;
    $text = preg_replace('/~~(.*?)~~/su', '<del>$1</del>', $text) ?? $text;

    // Lists
    $text = preg_replace('/^[\*\-]\s+(.*?)$/m', '<li class="blog-li">$1</li>', $text) ?? $text;
    $text = preg_replace('/((?:<li class="blog-li">.*?<\/li>\s*)+)/su', '<ul class="blog-list">$1</ul>', $text) ?? $text;

    $text = preg_replace('/^\d+\.\s+(.*?)$/m', '<li class="blog-oli">$1</li>', $text) ?? $text;
    $text = preg_replace('/((?:<li class="blog-oli">.*?<\/li>\s*)+)/su', '<ol class="blog-olist">$1</ol>', $text) ?? $text;

    // Paragraphs
    $paragraphs = explode("\n\n", $text);
    $formatted = [];
    foreach ($paragraphs as $p) {
        $p = trim($p);
        if ($p === '') continue;
        if (preg_match('/^<(h[1-6]|ul|ol|pre|blockquote|div|hr|figure)/', $p) || preg_match('/^%%BLK\d+%%$/', $p)) {
            $formatted[] = $p;
        } else {
            $formatted[] = '<p class="blog-p">' . nl2br($p) . '</p>';
        }
    }
    $result = implode("\n", $formatted);

    // بازگردانی بلوک‌های آماده
    foreach ($blocks as $idx => $block) {
        $result = str_replace("%%BLK{$idx}%%", $block, $result);
    }

    return $result;
}
/* ═══════════════════ آیکون‌ها (SVG درون‌خطی) ═══════════════════ */

function icon(string $name, string $class = 'icon'): string
{
    $classes = array_filter(explode(' ', trim($class)));
    if (!in_array('icon', $classes, true)) {
        array_unshift($classes, 'icon');
    }
    $classStr = implode(' ', $classes);

    $size = 20;
    if (in_array('icon-xs', $classes, true)) $size = 14;
    elseif (in_array('icon-sm', $classes, true)) $size = 16;
    elseif (in_array('icon-lg', $classes, true)) $size = 32;
    elseif (in_array('icon-xl', $classes, true)) $size = 44;

    $paths = [
        'home'      => '<path d="M3 10.5 12 3l9 7.5"/><path d="M5 9.5V21h14V9.5"/>',
        'book'      => '<path d="M4 5a2 2 0 0 1 2-2h13v18H6a2 2 0 0 1-2-2z"/><path d="M8 7h7M8 11h7"/>',
        'book-open' => '<path d="M12 6.5C10.5 5 8.5 4.5 3 4.5v14c5.5 0 7.5.5 9 2 1.5-1.5 3.5-2 9-2v-14c-5.5 0-7.5.5-9 2z"/><path d="M12 6.5v14"/>',
        'users'     => '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>',
        'user'      => '<circle cx="12" cy="8" r="4"/><path d="M4 21v-1a6 6 0 0 1 6-6h4a6 6 0 0 1 6 6v1"/>',
        'calendar'  => '<rect x="3" y="4" width="18" height="17" rx="2"/><path d="M8 2v4M16 2v4M3 10h18"/>',
        'check'     => '<path d="m5 12 4.5 4.5L19 6.5"/>',
        'check-circle' => '<circle cx="12" cy="12" r="9"/><path d="m8 12 3 3 5-6"/>',
        'x'         => '<path d="M6 6l12 12M18 6 6 18"/>',
        'x-circle'  => '<circle cx="12" cy="12" r="9"/><path d="m9 9 6 6M15 9l-6 6"/>',
        'clock'     => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3.5 2"/>',
        'bell'      => '<path d="M18 8a6 6 0 1 0-12 0c0 7-3 8-3 8h18s-3-1-3-8"/><path d="M10.3 21a2 2 0 0 0 3.4 0"/>',
        'settings'  => '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.7 1.7 0 0 0 .3 1.9l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-1.9-.3 1.7 1.7 0 0 0-1 1.6V21a2 2 0 1 1-4 0v-.1a1.7 1.7 0 0 0-1.1-1.5 1.7 1.7 0 0 0-1.9.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0 .3-1.9 1.7 1.7 0 0 0-1.6-1H3a2 2 0 1 1 0-4h.1a1.7 1.7 0 0 0 1.5-1.1 1.7 1.7 0 0 0-.3-1.9l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 1.9.3H10a1.7 1.7 0 0 0 1-1.6V3a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 1 1.6 1.7 1.7 0 0 0 1.9-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.9V10a1.7 1.7 0 0 0 1.6 1H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.6 1z"/>',
        'logout'    => '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><path d="m16 17 5-5-5-5"/><path d="M21 12H9"/>',
        'plus'      => '<path d="M12 5v14M5 12h14"/>',
        'edit'      => '<path d="M12 20h9"/><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4z"/>',
        'trash'     => '<path d="M3 6h18"/><path d="M8 6V4a1 1 0 0 1 1-1h6a1 1 0 0 1 1 1v2"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6"/><path d="M10 11v6M14 11v6"/>',
        'search'    => '<circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/>',
        'arrow-left'=> '<path d="M19 12H5"/><path d="m11 18-6-6 6-6"/>',
        'arrow-right'=> '<path d="M5 12h14"/><path d="m13 6 6 6-6 6"/>',
        'chevron-left' => '<path d="m15 18-6-6 6-6"/>',
        'star'      => '<path d="m12 3 2.6 5.6 6.1.8-4.5 4.2 1.2 6L12 16.8 6.6 19.6l1.2-6L3.3 9.4l6.1-.8z"/>',
        'chart'     => '<path d="M3 3v18h18"/><path d="M7 15v3M12 9v9M17 5v13"/>',
        'message'   => '<path d="M21 15a2 2 0 0 1-2 2H8l-4 4V5a2 2 0 0 1 2-2h13a2 2 0 0 1 2 2z"/>',
        'phone'     => '<path d="M22 16.9v3a2 2 0 0 1-2.2 2 19.8 19.8 0 0 1-8.6-3.1 19.5 19.5 0 0 1-6-6A19.8 19.8 0 0 1 2.1 4.2 2 2 0 0 1 4.1 2h3a2 2 0 0 1 2 1.7c.1 1 .4 1.9.7 2.8a2 2 0 0 1-.4 2.1L8.1 9.9a16 16 0 0 0 6 6l1.3-1.3a2 2 0 0 1 2.1-.4c.9.3 1.8.6 2.8.7a2 2 0 0 1 1.7 2z"/>',
        'mail'      => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6"/>',
        'map'       => '<path d="M20 10c0 6-8 12-8 12s-8-6-8-12a8 8 0 0 1 16 0z"/><circle cx="12" cy="10" r="3"/>',
        'menu'      => '<path d="M4 6h16M4 12h16M4 18h16"/>',
        'grid'      => '<rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/>',
        'list'      => '<path d="M8 6h13M8 12h13M8 18h13M3 6h.01M3 12h.01M3 18h.01"/>',
        'video'     => '<rect x="2" y="6" width="14" height="12" rx="2"/><path d="m22 8-6 4 6 4z"/>',
        'file'      => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6M8 13h8M8 17h5"/>',
        'download'  => '<path d="M12 3v12"/><path d="m7 10 5 5 5-5"/><path d="M4 21h16"/>',
        'shield'    => '<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><path d="m9 12 2 2 4-4"/>',
        'info'      => '<circle cx="12" cy="12" r="9"/><path d="M12 11v5M12 8h.01"/>',
        'alert'     => '<path d="M10.3 3.9 1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0z"/><path d="M12 9v4M12 17h.01"/>',
        'moon'      => '<path d="M21 12.8A9 9 0 1 1 11.2 3a7 7 0 0 0 9.8 9.8z"/>',
        'quran'     => '<path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"/><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"/><path d="M9 7h7M9 11h7"/>',
        'ticket'    => '<path d="M3 9a2 2 0 0 0 2-2V6a1 1 0 0 1 1-1h12a1 1 0 0 1 1 1v1a2 2 0 0 0 0 4v1a1 1 0 0 1-1 1H6a1 1 0 0 1-1-1v-1a2 2 0 0 0-2-2z"/><path d="M13 5v14"/>',
        'percent'   => '<path d="M19 5 5 19"/><circle cx="6.5" cy="6.5" r="2.5"/><circle cx="17.5" cy="17.5" r="2.5"/>',
        'bookmark'  => '<path d="m19 21-7-5-7 5V5a2 2 0 0 1 2-2h10a2 2 0 0 1 2 2z"/>',
        'tag'       => '<path d="M20.59 13.41l-7.17 7.17a2 2 0 0 1-2.83 0L2 12V2h10l8.59 8.59a2 2 0 0 1 0 2.82z"/><line x1="7" y1="7" x2="7.01" y2="7"/>',
        'eye'       => '<path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/>',
        'share'     => '<circle cx="18" cy="5" r="3"/><circle cx="6" cy="12" r="3"/><circle cx="18" cy="19" r="3"/><line x1="8.59" y1="13.51" x2="15.42" y2="17.49"/><line x1="15.41" y1="6.51" x2="8.59" y2="10.49"/>',
        'message-square' => '<path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/>',
        'filter'    => '<polygon points="22 3 2 3 10 12.46 10 19 14 21 14 12.46 22 3"/>',
        'rss'       => '<path d="M4 11a9 9 0 0 1 9 9"/><path d="M4 4a16 16 0 0 1 16 16"/><circle cx="5" cy="19" r="1"/>',
        'sparkles'  => '<path d="m12 3-1.9 5.8a2 2 0 0 1-1.3 1.3L3 12l5.8 1.9a2 2 0 0 1 1.3 1.3L12 21l1.9-5.8a2 2 0 0 1 1.3-1.3L21 12l-5.8-1.9a2 2 0 0 1-1.3-1.3z"/>',
        'send'      => '<line x1="22" y1="2" x2="11" y2="13"/><polygon points="22 2 15 22 11 13 2 9 22 2"/>',
        'reply'     => '<polyline points="9 17 4 12 9 7"/><path d="M20 18v-2a4 4 0 0 0-4-4H4"/>',
        'pen-tool'  => '<path d="m12 19 7-7 3 3-7 7-3-3z"/><path d="m18 13-1.5-7.5L2 2l3.5 14.5L13 18l5-5z"/><path d="m2 2 7.586 7.586"/><circle cx="11" cy="11" r="2"/>',
        'external-link' => '<path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/><polyline points="15 3 21 3 21 9"/><line x1="10" y1="14" x2="21" y2="3"/>',
        'heart'     => '<path d="M20.84 4.61a5.5 5.5 0 0 0-7.78 0L12 5.67l-1.06-1.06a5.5 5.5 0 0 0-7.78 7.78l1.06 1.06L12 21.23l7.78-7.78 1.06-1.06a5.5 5.5 0 0 0 0-7.78z"/>',
        'icon-xs'   => '<svg class="icon-xs" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M5 12h14M12 5l7 7-7 7"/></svg>',
    ];
    $body = $paths[$name] ?? $paths['info'];
    return '<svg class="' . e($classStr) . '" width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $body . '</svg>';
}

/* ═══════════════════ کمکی‌های عمومی ═══════════════════ */

function paginate(int $total, int $perPage = 12): array
{
    $page = max(1, (int) ($_GET['page'] ?? 1));
    $pages = max(1, (int) ceil($total / $perPage));
    $page = min($page, $pages);
    return [
        'page'  => $page,
        'pages' => $pages,
        'total' => $total,
        'offset'=> ($page - 1) * $perPage,
        'limit' => $perPage,
    ];
}

function page_url(int $page): string
{
    $query = $_GET;
    $query['page'] = $page;
    return current_path() . '?' . http_build_query($query);
}

function audit(string $action, string $entityType = '', ?int $entityId = null, string $meta = ''): void
{
    try {
        // در حالت «ورود به‌جای کاربر»، عامل واقعی همیشه مدیر است و حساب میزبان در meta ثبت می‌شود
        $actor = Auth::impersonatorId() ?? Auth::id();
        if (Auth::isImpersonating()) {
            $suffix = ' [impersonating user#' . (int) Auth::id() . ']';
            $meta = mb_substr($meta, 0, 1000 - mb_strlen($suffix)) . $suffix;
        }
        Database::query(
            'INSERT INTO audit_logs (actor_id, action, entity_type, entity_id, meta, ip) VALUES (?,?,?,?,?,?)',
            [$actor, $action, $entityType, $entityId, mb_substr($meta, 0, 1000), $_SERVER['REMOTE_ADDR'] ?? '']
        );
    } catch (\Throwable) {
        // ثبت گزارش نباید عملیات اصلی را متوقف کند
    }
}

/**
 * ثبت اعلان برای یک کاربر.
 *
 * پارامترهای $type / $refKey / $meta اختیاری‌اند (فراخوانی‌های قدیمی بدون تغییر کار می‌کنند).
 * اعلان‌های دارای نوع مهم (grade, session, session_bulk, exam, announce) علاوه بر فهرست اعلان‌ها،
 * هنگام ورود قرآن‌آموز به‌صورت «کارت برجسته» نمایش داده می‌شوند (App\Core\Spotlight).
 *
 * $refKey: کلید یکتای موضوع (مثلاً «exam:12»). اگر اعلان قبلیِ همان موضوع هنوز به‌صورت کارت
 * نمایش داده نشده باشد، به‌جای ساختن اعلان تکراری همان به‌روز می‌شود.
 */
function notify_user(int $userId, string $title, string $body = '', string $href = '', string $type = 'general', ?string $refKey = null, array $meta = []): void
{
    $title = mb_substr($title, 0, 160);
    $body  = mb_substr($body, 0, 1000);
    $href  = mb_substr($href, 0, 255);

    if ($type !== 'general' && \App\Core\Spotlight::ensureSchema()) {
        try {
            $metaJson = $meta ? json_encode($meta, JSON_UNESCAPED_UNICODE) : null;
            $type = mb_substr($type, 0, 24);
            if ($refKey !== null) {
                $refKey = mb_substr($refKey, 0, 64);
                $existing = Database::value(
                    'SELECT id FROM notifications WHERE user_id = ? AND type = ? AND ref_key = ? AND popup_shown_at IS NULL ORDER BY id DESC LIMIT 1',
                    [$userId, $type, $refKey]
                );
                if ($existing) {
                    Database::query(
                        'UPDATE notifications SET title = ?, body = ?, href = ?, meta = ?, read_at = NULL, created_at = NOW() WHERE id = ?',
                        [$title, $body, $href, $metaJson, (int) $existing]
                    );
                    return;
                }
            }
            Database::query(
                'INSERT INTO notifications (user_id, title, body, href, type, ref_key, meta) VALUES (?,?,?,?,?,?,?)',
                [$userId, $title, $body, $href, $type, $refKey, $metaJson]
            );
            return;
        } catch (\Throwable) {
            // اگر ستون‌های جدید در دسترس نبود، اعلان ساده ثبت می‌شود (هیچ اعلانی گم نشود)
        }
    }

    Database::query(
        'INSERT INTO notifications (user_id, title, body, href) VALUES (?,?,?,?)',
        [$userId, $title, $body, $href]
    );
}

function notify_course(int $courseId, string $title, string $body = '', string $href = '', string $type = 'general', ?string $refKey = null, array $meta = []): void
{
    $students = Database::all(
        "SELECT user_id FROM enrollments WHERE course_id = ? AND status IN ('active','completed')",
        [$courseId]
    );
    foreach ($students as $s) {
        notify_user((int) $s['user_id'], $title, $body, $href, $type, $refKey, $meta);
    }
}

/** «۱۸» یا «۱۷٫۵» — نمره بدون صفر اضافه (برای متن اعلان‌ها) */
function fmt_score(float $n): string
{
    return fa_num(rtrim(rtrim(number_format($n, 1, '.', ''), '0'), '.'));
}

function unread_notifications(): int
{
    if (!auth_check()) return 0;
    static $count = null;
    if ($count === null) {
        $count = (int) Database::value(
            'SELECT COUNT(*) FROM notifications WHERE user_id = ? AND read_at IS NULL',
            [Auth::id()]
        );
    }
    return $count;
}

/* ═══════════════════ ورودی فرم ═══════════════════ */

function input(string $key, string $default = ''): string
{
    $value = $_POST[$key] ?? $default;
    return is_string($value) ? trim($value) : $default;
}

function input_int(string $key, int $default = 0): int
{
    $value = en_num((string) ($_POST[$key] ?? ''));
    return is_numeric($value) ? (int) $value : $default;
}

function input_bool(string $key): bool
{
    return isset($_POST[$key]) && $_POST[$key] !== '' && $_POST[$key] !== '0';
}

function query_int(string $key, int $default = 0): int
{
    $value = $_GET[$key] ?? null;
    if ($value === null || $value === '') return $default;
    return (int) en_num((string) $value);
}

function query_str(string $key, string $default = ''): string
{
    $value = $_GET[$key] ?? $default;
    return is_string($value) ? trim($value) : $default;
}

/* ═══════════════════ اسلاگ ═══════════════════ */

function slugify(string $text, int $maxLength = 160): string
{
    $text = trim(mb_strtolower($text));
    $text = preg_replace('/[\s_]+/u', '-', $text) ?? '';
    $text = preg_replace('/[^\p{L}\p{N}\-]+/u', '', $text) ?? '';
    $text = trim(preg_replace('/-+/', '-', $text) ?? '', '-');
    // محدودسازی طول برای جلوگیری از خطای strict mode
    if (mb_strlen($text) > $maxLength) {
        $text = mb_substr($text, 0, $maxLength);
        $text = rtrim($text, '-');
    }
    return $text !== '' ? $text : 'item';
}

function unique_slug(string $table, string $base, ?int $ignoreId = null): string
{
    $slug = slugify($base);
    $candidate = $slug;
    $i = 2;
    while (true) {
        $sql = "SELECT COUNT(*) FROM {$table} WHERE slug = ?";
        $params = [$candidate];
        if ($ignoreId) {
            $sql .= ' AND id <> ?';
            $params[] = $ignoreId;
        }
        if ((int) \App\Core\Database::value($sql, $params) === 0) return $candidate;
        $candidate = $slug . '-' . $i++;
    }
}

function role_home(?array $user = null): string
{
    $user = $user ?? auth_user();
    return match ($user['role'] ?? '') {
        'admin'   => '/admin',
        'teacher' => '/teacher',
        'student' => '/panel',
        default   => '/',
    };
}

/** اولین نفر لیست انتظار را در صورت وجود ظرفیت فعال می‌کند. */
function promote_waitlist(int $courseId): ?int
{
    // با قفل ردیف دوره، دو لغو هم‌زمان نمی‌توانند هر دو یک جای خالی را پر کنند
    $promote = static function () use ($courseId): ?array {
        $capacity = (int) \App\Core\Database::value('SELECT capacity FROM courses WHERE id = ? FOR UPDATE', [$courseId]);
        $active = (int) \App\Core\Database::value(
            "SELECT COUNT(*) FROM enrollments WHERE course_id = ? AND status IN ('active','completed')",
            [$courseId]
        );
        if ($active >= $capacity) return null;

        $next = \App\Core\Database::one(
            "SELECT id, user_id FROM enrollments WHERE course_id = ? AND status = 'waitlist' ORDER BY created_at ASC LIMIT 1 FOR UPDATE",
            [$courseId]
        );
        if (!$next) return null;

        \App\Core\Database::query("UPDATE enrollments SET status = 'active', decided_at = NOW() WHERE id = ?", [$next['id']]);
        return $next;
    };

    $next = \App\Core\Database::instance()->inTransaction()
        ? $promote()
        : \App\Core\Database::transaction($promote);
    if (!$next) return null;

    $courseTitle = (string) \App\Core\Database::value('SELECT title FROM courses WHERE id = ?', [$courseId]);
    notify_user((int) $next['user_id'], 'ظرفیت آزاد شد', 'ثبت‌نام شما در دوره‌ی «' . $courseTitle . '» فعال شد.', '/panel/courses');
    return (int) $next['id'];
}

/* ═══════════════════ بارگذاری فایل ═══════════════════ */

/**
 * پاک‌سازی EXIF و متادیتای حساس از تصویر (موقعیت GPS، مدل دوربین و غیره).
 */
function strip_image_exif(string $filePath, string $ext): void
{
    if (!function_exists('imagecreatefromjpeg')) return; // GD لازم است
    try {
        if ($ext === 'jpg' || $ext === 'jpeg') {
            $img = @imagecreatefromjpeg($filePath);
            if ($img) {
                @imagejpeg($img, $filePath, 90);
                @imagedestroy($img);
            }
        } elseif ($ext === 'png') {
            $img = @imagecreatefrompng($filePath);
            if ($img) {
                @imagepng($img, $filePath, 8);
                @imagedestroy($img);
            }
        } elseif ($ext === 'webp') {
            if (function_exists('imagecreatefromwebp')) {
                $img = @imagecreatefromwebp($filePath);
                if ($img) {
                    @imagewebp($img, $filePath, 85);
                    @imagedestroy($img);
                }
            }
        }
    } catch (\Throwable) {
        // اگر EXIF پاک نشد، تصویر همچنان قابل استفاده است
    }
}

/**
 * بارگذاری تصویر با اعتبارسنجی نوع و اندازه. مسیر نسبی داخل uploads را برمی‌گرداند.
 */
function handle_upload(string $field, string $folder, array &$errors, int $maxBytes = 2_000_000): ?string
{
    if (empty($_FILES[$field]) || ($_FILES[$field]['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    $file = $_FILES[$field];
    if ($file['error'] !== UPLOAD_ERR_OK) {
        $errors[] = 'بارگذاری تصویر انجام نشد (کد ' . $file['error'] . ').';
        return null;
    }
    if ($file['size'] > $maxBytes) {
        $errors[] = 'حجم تصویر نباید بیشتر از ۲ مگابایت باشد.';
        return null;
    }
    $info = @getimagesize($file['tmp_name']);
    $ext = match ($info['mime'] ?? '') {
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp',
        default      => null,
    };
    if ($ext === null) {
        $errors[] = 'فقط تصویر JPG، PNG یا WebP مجاز است.';
        return null;
    }
    $relative = $folder . '/' . bin2hex(random_bytes(8)) . '.' . $ext;
    $target = APP_ROOT . '/uploads/' . $relative;
    if (!is_dir(dirname($target))) @mkdir(dirname($target), 0775, true);
    if (!move_uploaded_file($file['tmp_name'], $target)) {
        $errors[] = 'ذخیره‌ی تصویر ممکن نشد؛ دسترسی پوشه‌ی uploads را بررسی کنید.';
        return null;
    }
    @chmod($target, 0644);
    // پاک‌سازی EXIF و متادیتاهای حساس از تصاویر آپلودشده
    strip_image_exif($target, $ext);
    return $relative;
}

function delete_upload(?string $relative): void
{
    if (!$relative) return;
    $path = APP_ROOT . '/uploads/' . ltrim($relative, '/');
    if (is_file($path) && str_starts_with(realpath($path) ?: '', realpath(APP_ROOT . '/uploads') ?: '~')) {
        @unlink($path);
    }
}
