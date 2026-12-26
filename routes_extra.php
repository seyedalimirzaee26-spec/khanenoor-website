<?php
declare(strict_types=1);

use App\Controllers\AdminCertificateController as AdminCert;
use App\Controllers\AdminDisciplineController as AdminDisc;
use App\Controllers\AdminEnrollmentReportController as AdminEnrollReport;
use App\Controllers\AdminTuitionController as AdminTuition;
use App\Controllers\BlogController;
use App\Controllers\CertificateController as Cert;
use App\Controllers\ImpersonationController as Imp;
use App\Controllers\TuitionController as Tuition;

/** @var App\Core\Router $router */

/**
 * مسیرهای تکمیلی — بعد از routes.php بارگذاری می‌شود (index.php).
 *
 * ۱) کنترلرها و ویوهای «گواهی»، «شهریه»، «انضباط» و «ورود به‌جای کاربر» روی سرور بودند
 *    ولی در routes.php ثبت نشده بودند، پس همه‌ی آدرس‌هایشان ۴۰۴ می‌داد.
 *    (اگر بعداً routes.php کامل را آپلود کردید، این بخش را می‌توانید حذف کنید؛ مسیر تکراری بی‌ضرر است.)
 * ۲) رفع ۴۰۴ مقاله‌های وبلاگ روی زیردامنه (/slug) — حتماً آخرین مسیر باشد.
 */

/* ───────────── گواهی — عمومی (استعلام) ───────────── */
$router->get('/verify', [Cert::class, 'verifyForm']);
$router->get('/verify/{code}', [Cert::class, 'verifyShow']);
$router->post('/verify/{code}', [Cert::class, 'verifyCheck']);

/* ───────────── گواهی — قرآن‌آموز ───────────── */
$router->get('/panel/certificates', [Cert::class, 'index'], ['student']);
$router->post('/panel/certificates/{id}/identity', [Cert::class, 'identity'], ['student']);
$router->get('/panel/certificates/{id}/print', [Cert::class, 'printOwn'], ['student']);
$router->get('/panel/courses/{id}/certificate', [Cert::class, 'claimForm'], ['student']);
$router->post('/panel/courses/{id}/certificate', [Cert::class, 'claim'], ['student']);
$router->post('/panel/courses/{id}/certificate-request', [Cert::class, 'requestSubmit'], ['student']);
$router->post('/panel/courses/{id}/certificate-check', [Cert::class, 'requestCheck'], ['student']);
$router->post('/panel/guide-seen', [Cert::class, 'guideSeen'], ['student']);

/* ───────────── شهریه — قرآن‌آموز ───────────── */
$router->post('/panel/tuition/{id}/pay', [Tuition::class, 'pay'], ['student']);

/* ───────────── گواهی — مدیر (مسیرهای ثابت قبل از {id}) ───────────── */
$router->get('/admin/certificates', [AdminCert::class, 'index'], ['admin']);
$router->get('/admin/certificates/create', [AdminCert::class, 'create'], ['admin']);
$router->post('/admin/certificates', [AdminCert::class, 'store'], ['admin']);
$router->get('/admin/certificates/import', [AdminCert::class, 'importForm'], ['admin']);
$router->get('/admin/certificates/import-sample', [AdminCert::class, 'importSample'], ['admin']);
$router->post('/admin/certificates/import', [AdminCert::class, 'importStore'], ['admin']);
$router->get('/admin/certificates/print', [AdminCert::class, 'printMany'], ['admin']);
$router->post('/admin/certificates/issue-eligible', [AdminCert::class, 'issueEligible'], ['admin']);
$router->post('/admin/certificates/ai-test', [AdminCert::class, 'aiTest'], ['admin']);
$router->post('/admin/certificates/settings', [AdminCert::class, 'settingsSave'], ['admin']);
$router->post('/admin/certificates/issue/{id}', [AdminCert::class, 'issueEnrollment'], ['admin']);
$router->get('/admin/certificates/requests/{id}/image', [AdminCert::class, 'requestImage'], ['admin']);
$router->post('/admin/certificates/requests/{id}/approve', [AdminCert::class, 'requestApprove'], ['admin']);
$router->post('/admin/certificates/requests/{id}/reject', [AdminCert::class, 'requestReject'], ['admin']);
$router->post('/admin/certificates/requests/{id}/delete-image', [AdminCert::class, 'requestDeleteImage'], ['admin']);
$router->get('/admin/certificates/{id}/print', [AdminCert::class, 'printOne'], ['admin']);
$router->get('/admin/certificates/{id}/edit', [AdminCert::class, 'edit'], ['admin']);
$router->post('/admin/certificates/{id}/revoke', [AdminCert::class, 'revoke'], ['admin']);
$router->post('/admin/certificates/{id}/restore', [AdminCert::class, 'restore'], ['admin']);
$router->post('/admin/certificates/{id}/delete', [AdminCert::class, 'delete'], ['admin']);
$router->post('/admin/certificates/{id}', [AdminCert::class, 'update'], ['admin']);

/* ───────────── شهریه — مدیر ───────────── */
$router->get('/admin/tuition', [AdminTuition::class, 'index'], ['admin']);
$router->get('/admin/tuition/export', [AdminTuition::class, 'export'], ['admin']);
$router->post('/admin/tuition/create', [AdminTuition::class, 'create'], ['admin']);
$router->post('/admin/tuition/{id}/mark-paid', [AdminTuition::class, 'markPaid'], ['admin']);
$router->post('/admin/tuition/{id}/unpay', [AdminTuition::class, 'unpay'], ['admin']);
$router->post('/admin/tuition/{id}/extend', [AdminTuition::class, 'extend'], ['admin']);
$router->post('/admin/tuition/{id}/waive', [AdminTuition::class, 'waive'], ['admin']);
$router->post('/admin/tuition/{id}/note', [AdminTuition::class, 'note'], ['admin']);

/* ───────────── نمره‌ی انضباط — مدیر ───────────── */
$router->get('/admin/discipline', [AdminDisc::class, 'index'], ['admin']);
$router->get('/admin/discipline/export', [AdminDisc::class, 'export'], ['admin']);

/* ───────────── گزارش گروهی ثبت‌نام‌ها (به تفکیک دوره) — مدیر ───────────── */
$router->get('/admin/enrollments/report', [AdminEnrollReport::class, 'index'], ['admin']);
$router->get('/admin/enrollments/report/export', [AdminEnrollReport::class, 'export'], ['admin']);

/* ───────────── ورود مدیر به‌جای کاربر ───────────── */
$router->post('/admin/users/{id}/impersonate', [Imp::class, 'start'], ['admin']);
$router->post('/impersonate/stop', [Imp::class, 'stop']);

/* ───────────── مقاله‌های وبلاگ روی زیردامنه (/slug) — باید آخر باشد ───────────── */
if (is_blog_subdomain()) {
    $router->get('/{slug}', [BlogController::class, 'show']);
}
