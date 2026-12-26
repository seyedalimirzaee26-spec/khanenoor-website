<?php
declare(strict_types=1);

use App\Controllers\AdminAttendanceController;
use App\Controllers\AdminBlogController;
use App\Controllers\AdminController;
use App\Controllers\AdminCourseController;
use App\Controllers\AdminDiscountController;
use App\Controllers\AdminEnrollmentController;
use App\Controllers\AdminExportController;
use App\Controllers\AdminGradeController;
use App\Controllers\AdminPaymentController;
use App\Controllers\AdminSmsController;
use App\Controllers\AdminUserController;
use App\Controllers\AuthController;
use App\Controllers\AuthorBlogController;
use App\Controllers\BlogController;
use App\Controllers\CourseController;
use App\Controllers\HomeController;
use App\Controllers\MemorialController;
use App\Controllers\PaymentController;
use App\Controllers\SitemapController;
use App\Controllers\StudentController;
use App\Controllers\TeamController;
use App\Controllers\TeacherDirectoryController;
use App\Controllers\TeacherExamController;
use App\Controllers\TeacherPanelController;

/** @var App\Core\Router $router */

/* ───────────── هدایت زیردامنه‌ی اختصاصی وبلاگ ───────────── */
if (is_blog_subdomain()) {
    $router->get('/', [BlogController::class, 'index']);
    $router->get('/feed.xml', [BlogController::class, 'feed']);
    $router->get('/rss', [BlogController::class, 'feed']);
    $router->get('/category/{slug}', [BlogController::class, 'category']);
    $router->get('/tag/{slug}', [BlogController::class, 'tag']);
    $router->get('/post/{slug}', [BlogController::class, 'show']);
    $router->post('/post/{slug}/comment', [BlogController::class, 'commentSubmit']);
}

/* ───────────── وبلاگ (مسیر استاندارد /blog) ───────────── */
$router->get('/blog', [BlogController::class, 'index']);
$router->get('/blog/feed.xml', [BlogController::class, 'feed']);
$router->get('/blog/rss', [BlogController::class, 'feed']);
$router->get('/blog/category/{slug}', [BlogController::class, 'category']);
$router->get('/blog/tag/{slug}', [BlogController::class, 'tag']);
$router->get('/blog/{slug}', [BlogController::class, 'show']);
$router->post('/blog/{slug}/comment', [BlogController::class, 'commentSubmit']);

/* ───────────── عمومی ───────────── */
$router->get('/', [HomeController::class, 'index']);
$router->get('/courses', [CourseController::class, 'index']);
$router->get('/courses/{slug}', [CourseController::class, 'show']);
$router->post('/courses/{slug}/enroll', [CourseController::class, 'enroll'], ['student']);
$router->get('/teachers', [TeacherDirectoryController::class, 'index']);
$router->get('/teachers/{slug}', [TeacherDirectoryController::class, 'show']);
$router->get('/about', [HomeController::class, 'about']);
$router->get('/contact', [HomeController::class, 'contact']);
$router->post('/contact', [HomeController::class, 'contactSend']);
$router->get('/faq', [HomeController::class, 'faq']);
$router->get('/terms', [HomeController::class, 'terms']);
$router->get('/team', [TeamController::class, 'index']);
$router->get('/memorial', [MemorialController::class, 'index']);
$router->get('/memorial/{slug}', [MemorialController::class, 'show']);
$router->get('/sitemap.xml', [SitemapController::class, 'index']);

/* ───────────── احراز هویت ───────────── */
$router->get('/login', [AuthController::class, 'loginForm']);
$router->post('/login', [AuthController::class, 'login']);
$router->get('/forgot-password', [AuthController::class, 'forgotPasswordForm']);
$router->post('/forgot-password/send-code', [AuthController::class, 'forgotPasswordSendCode']);
$router->get('/forgot-password/verify', [AuthController::class, 'forgotPasswordVerifyForm']);
$router->post('/forgot-password/verify', [AuthController::class, 'forgotPasswordVerify']);
$router->get('/forgot-password/reset', [AuthController::class, 'forgotPasswordResetForm']);
$router->post('/forgot-password/reset', [AuthController::class, 'forgotPasswordReset']);
$router->get('/register', [AuthController::class, 'registerForm']);
$router->post('/register', [AuthController::class, 'register']);
$router->post('/register/send-code', [AuthController::class, 'sendCode']);
$router->get('/register/verify', [AuthController::class, 'verifyForm']);
$router->post('/register/verify', [AuthController::class, 'verifySubmit']);
$router->get('/register/details', [AuthController::class, 'detailsForm']);
$router->post('/logout', [AuthController::class, 'logout'], ['student', 'teacher', 'admin']);

/* ───────────── پرداخت ───────────── */
$router->get('/payment/callback', [PaymentController::class, 'callback']);
$router->post('/payment/callback', [PaymentController::class, 'callback']);
$router->get('/payment/manual/{id}', [PaymentController::class, 'manual'], ['student', 'admin']);
$router->get('/payment/test/{id}', [PaymentController::class, 'test'], ['student', 'admin']);
$router->post('/payment/test/{id}', [PaymentController::class, 'testConfirm'], ['student', 'admin']);
$router->post('/payment/{id}/retry', [PaymentController::class, 'retry'], ['student', 'admin']);

/* ───────────── پنل قرآن‌آموز ───────────── */
$router->get('/panel', [StudentController::class, 'dashboard'], ['student']);
$router->get('/panel/courses', [StudentController::class, 'courses'], ['student']);
$router->get('/panel/courses/{id}/attendance', [StudentController::class, 'courseAttendance'], ['student']);
$router->post('/panel/courses/{id}/cancel', [StudentController::class, 'cancelEnrollment'], ['student']);
$router->get('/panel/schedule', [StudentController::class, 'schedule'], ['student']);
$router->get('/panel/exams', [StudentController::class, 'exams'], ['student']);
$router->get('/panel/notifications', [StudentController::class, 'notifications'], ['student']);
$router->post('/panel/notifications/read', [StudentController::class, 'readAll'], ['student']);
$router->post('/panel/spotlight/ack', [StudentController::class, 'spotlightAck'], ['student']);
$router->get('/panel/profile', [StudentController::class, 'profile'], ['student']);
$router->post('/panel/profile', [StudentController::class, 'profileUpdate'], ['student']);
$router->post('/panel/password', [StudentController::class, 'passwordUpdate'], ['student']);

/* ───────────── پنل نویسنده / وبلاگ من ───────────── */
// ── وبلاگ برای نویسندگان مجاز ──
$router->get('/author/blog', [AuthorBlogController::class, 'index'], ['student', 'teacher', 'admin']);
$router->get('/author/blog/create', [AuthorBlogController::class, 'create'], ['student', 'teacher', 'admin']);
$router->post('/author/blog', [AuthorBlogController::class, 'store'], ['student', 'teacher', 'admin']);
$router->get('/author/blog/{id}/edit', [AuthorBlogController::class, 'edit'], ['student', 'teacher', 'admin']);
$router->post('/author/blog/{id}', [AuthorBlogController::class, 'update'], ['student', 'teacher', 'admin']);
$router->post('/author/blog/{id}/delete', [AuthorBlogController::class, 'destroy'], ['student', 'teacher', 'admin']);
$router->get('/panel/blog', [AuthorBlogController::class, 'index'], ['student', 'teacher', 'admin']);
$router->get('/panel/blog/create', [AuthorBlogController::class, 'create'], ['student', 'teacher', 'admin']);
$router->post('/panel/blog', [AuthorBlogController::class, 'store'], ['student', 'teacher', 'admin']);
$router->post('/panel/blog/upload-image', [AuthorBlogController::class, 'uploadImage'], ['student', 'teacher', 'admin']);
$router->get('/panel/blog/{id}/edit', [AuthorBlogController::class, 'edit'], ['student', 'teacher', 'admin']);
$router->post('/panel/blog/{id}', [AuthorBlogController::class, 'update'], ['student', 'teacher', 'admin']);
$router->post('/panel/blog/{id}/delete', [AuthorBlogController::class, 'destroy'], ['student', 'teacher', 'admin']);

/* ───────────── پنل استاد ───────────── */
$router->get('/teacher', [TeacherPanelController::class, 'dashboard'], ['teacher']);
$router->get('/teacher/courses', [TeacherPanelController::class, 'courses'], ['teacher']);
$router->get('/teacher/courses/{id}', [TeacherPanelController::class, 'course'], ['teacher']);
$router->get('/teacher/students', [TeacherPanelController::class, 'students'], ['teacher']);
$router->get('/teacher/sessions', [TeacherPanelController::class, 'sessions'], ['teacher']);
$router->post('/teacher/sessions', [TeacherPanelController::class, 'sessionCreate'], ['teacher']);
$router->post('/teacher/sessions/bulk', [TeacherPanelController::class, 'sessionBulk'], ['teacher']);
$router->post('/teacher/sessions/{id}/delete', [TeacherPanelController::class, 'sessionDelete'], ['teacher']);
$router->get('/teacher/attendance', [TeacherPanelController::class, 'attendanceIndex'], ['teacher']);
$router->get('/teacher/attendance/{id}', [TeacherPanelController::class, 'attendanceForm'], ['teacher']);
$router->post('/teacher/attendance/{id}', [TeacherPanelController::class, 'attendanceSave'], ['teacher']);
$router->post('/teacher/announce', [TeacherPanelController::class, 'announce'], ['teacher']);
$router->get('/teacher/notifications', [TeacherPanelController::class, 'notifications'], ['teacher']);
$router->post('/teacher/notifications/read', [TeacherPanelController::class, 'readAll'], ['teacher']);
$router->get('/teacher/reports', [TeacherPanelController::class, 'reports'], ['teacher']);
$router->get('/teacher/exams', [TeacherExamController::class, 'index'], ['teacher']);
$router->get('/teacher/exams/create', [TeacherExamController::class, 'create'], ['teacher']);
$router->post('/teacher/exams', [TeacherExamController::class, 'store'], ['teacher']);
$router->get('/teacher/exams/{id}', [TeacherExamController::class, 'show'], ['teacher']);
$router->post('/teacher/exams/{id}', [TeacherExamController::class, 'saveScores'], ['teacher']);
$router->get('/teacher/exams/{id}/edit', [TeacherExamController::class, 'edit'], ['teacher']);
$router->post('/teacher/exams/{id}/update', [TeacherExamController::class, 'update'], ['teacher']);
$router->post('/teacher/exams/{id}/publish', [TeacherExamController::class, 'publish'], ['teacher']);
$router->post('/teacher/exams/{id}/delete', [TeacherExamController::class, 'delete'], ['teacher']);
$router->get('/teacher/blog', [AuthorBlogController::class, 'index'], ['teacher']);
$router->get('/teacher/profile', [TeacherPanelController::class, 'profile'], ['teacher']);
$router->post('/teacher/profile', [TeacherPanelController::class, 'profileUpdate'], ['teacher']);
$router->post('/teacher/password', [TeacherPanelController::class, 'passwordUpdate'], ['teacher']);

/* ───────────── پنل مدیر — کاربران و استادان ───────────── */
$router->get('/admin', [AdminController::class, 'dashboard'], ['admin']);
$router->get('/admin/users', [AdminUserController::class, 'index'], ['admin']);
$router->get('/admin/users/create', [AdminUserController::class, 'create'], ['admin']);
$router->post('/admin/users', [AdminUserController::class, 'store'], ['admin']);
$router->get('/admin/users/{id}/edit', [AdminUserController::class, 'edit'], ['admin']);
$router->post('/admin/users/{id}', [AdminUserController::class, 'update'], ['admin']);
$router->post('/admin/users/{id}/password', [AdminUserController::class, 'resetPassword'], ['admin']);
$router->post('/admin/users/{id}/delete', [AdminUserController::class, 'delete'], ['admin']);

$router->get('/admin/teachers', [AdminUserController::class, 'teachers'], ['admin']);
$router->get('/admin/teachers/create', [AdminUserController::class, 'teacherCreate'], ['admin']);
$router->post('/admin/teachers', [AdminUserController::class, 'teacherStore'], ['admin']);
$router->get('/admin/teachers/{id}/edit', [AdminUserController::class, 'teacherEdit'], ['admin']);
$router->post('/admin/teachers/{id}', [AdminUserController::class, 'teacherUpdate'], ['admin']);
$router->post('/admin/teachers/{id}/password', [AdminUserController::class, 'teacherResetPassword'], ['admin']);

/* ───────────── پنل مدیر — وبلاگ ───────────── */
$router->get('/admin/blog', [AdminBlogController::class, 'index'], ['admin']);
$router->get('/admin/blog/create', [AdminBlogController::class, 'create'], ['admin']);
$router->post('/admin/blog', [AdminBlogController::class, 'store'], ['admin']);
// ⚠ ترتیب مهم است: مسیرهای ثابت (categories) باید قبل از مسیرهای {id} بیایند، وگرنه «categories» به‌عنوان id گرفته می‌شود.
$router->get('/admin/blog/categories', [AdminBlogController::class, 'categories'], ['admin']);
$router->post('/admin/blog/categories', [AdminBlogController::class, 'categoryStore'], ['admin']);
$router->post('/admin/blog/categories/{id}', [AdminBlogController::class, 'categoryUpdate'], ['admin']);
$router->post('/admin/blog/categories/{id}/delete', [AdminBlogController::class, 'categoryDelete'], ['admin']);

$router->get('/admin/blog/{id}/edit', [AdminBlogController::class, 'edit'], ['admin']);
$router->post('/admin/blog/{id}', [AdminBlogController::class, 'update'], ['admin']);
$router->post('/admin/blog/{id}/status', [AdminBlogController::class, 'status'], ['admin']);
$router->post('/admin/blog/{id}/delete', [AdminBlogController::class, 'destroy'], ['admin']);

$router->get('/admin/blog/comments', [AdminBlogController::class, 'comments'], ['admin']);
$router->post('/admin/blog/comments/{id}/status', [AdminBlogController::class, 'commentStatus'], ['admin']);
$router->post('/admin/blog/comments/{id}/reply', [AdminBlogController::class, 'commentReply'], ['admin']);
$router->post('/admin/blog/comments/{id}/delete', [AdminBlogController::class, 'commentDelete'], ['admin']);

$router->get('/admin/blog/authors', [AdminBlogController::class, 'authors'], ['admin']);
$router->post('/admin/blog/authors/toggle', [AdminBlogController::class, 'toggleAuthor'], ['admin']);

/* ───────────── پنل مدیر — دوره‌ها و دسته‌ها ───────────── */
$router->get('/admin/categories', [AdminCourseController::class, 'categories'], ['admin']);
$router->post('/admin/categories', [AdminCourseController::class, 'categoryStore'], ['admin']);
$router->post('/admin/categories/{id}', [AdminCourseController::class, 'categoryUpdate'], ['admin']);
$router->post('/admin/categories/{id}/delete', [AdminCourseController::class, 'categoryDelete'], ['admin']);

$router->get('/admin/courses', [AdminCourseController::class, 'index'], ['admin']);
$router->get('/admin/courses/create', [AdminCourseController::class, 'create'], ['admin']);
$router->post('/admin/courses', [AdminCourseController::class, 'store'], ['admin']);
$router->get('/admin/courses/{id}/edit', [AdminCourseController::class, 'edit'], ['admin']);
$router->post('/admin/courses/{id}', [AdminCourseController::class, 'update'], ['admin']);
$router->post('/admin/courses/{id}/status', [AdminCourseController::class, 'status'], ['admin']);
$router->post('/admin/courses/{id}/delete', [AdminCourseController::class, 'delete'], ['admin']);
$router->post('/admin/courses/{id}/force-delete', [AdminCourseController::class, 'forceDelete'], ['admin']);

$router->get('/admin/grades', [AdminGradeController::class, 'index'], ['admin']);

$router->get('/admin/discounts', [AdminDiscountController::class, 'index'], ['admin']);
$router->post('/admin/discounts', [AdminDiscountController::class, 'store'], ['admin']);
$router->post('/admin/discounts/{id}', [AdminDiscountController::class, 'update'], ['admin']);
$router->post('/admin/discounts/{id}/toggle', [AdminDiscountController::class, 'toggle'], ['admin']);
$router->post('/admin/discounts/{id}/delete', [AdminDiscountController::class, 'delete'], ['admin']);

$router->get('/admin/payments', [AdminPaymentController::class, 'index'], ['admin']);
$router->post('/admin/payments/{id}/mark-paid', [AdminPaymentController::class, 'markPaid'], ['admin']);
$router->post('/admin/payments/{id}/cancel', [AdminPaymentController::class, 'cancel'], ['admin']);
$router->post('/admin/payments/{id}/delete', [AdminPaymentController::class, 'destroy'], ['admin']);
$router->get('/admin/sms', [AdminSmsController::class, 'index'], ['admin']);
$router->post('/admin/sms/{id}/delete', [AdminSmsController::class, 'destroy'], ['admin']);
$router->post('/admin/sms/test', [AdminSmsController::class, 'sendTest'], ['admin']);
$router->post('/admin/sms/diagnose', [AdminSmsController::class, 'diagnose'], ['admin']);

$router->get('/admin/enrollments', [AdminEnrollmentController::class, 'index'], ['admin']);
$router->get('/admin/enrollments/create', [AdminEnrollmentController::class, 'create'], ['admin']);
$router->post('/admin/enrollments', [AdminEnrollmentController::class, 'store'], ['admin']);
$router->post('/admin/enrollments/{id}/decide', [AdminEnrollmentController::class, 'decide'], ['admin']);
$router->post('/admin/enrollments/{id}/delete', [AdminEnrollmentController::class, 'destroy'], ['admin']);

$router->get('/admin/attendance', [AdminAttendanceController::class, 'index'], ['admin']);
$router->get('/admin/attendance/{id}', [AdminAttendanceController::class, 'course'], ['admin']);
$router->get('/admin/reports', [AdminController::class, 'reports'], ['admin']);

/* خروجی اکسل */
$router->get('/admin/export/attendance', [AdminExportController::class, 'attendance'], ['admin']);
$router->get('/admin/export/payments', [AdminExportController::class, 'payments'], ['admin']);
$router->get('/admin/export/reports', [AdminExportController::class, 'reports'], ['admin']);
$router->get('/admin/messages', [AdminController::class, 'messages'], ['admin']);
$router->post('/admin/messages/{id}', [AdminController::class, 'messageHandled'], ['admin']);
$router->post('/admin/messages/{id}/delete', [AdminController::class, 'messageDelete'], ['admin']);
$router->get('/admin/settings', [AdminController::class, 'settings'], ['admin']);
$router->post('/admin/settings', [AdminController::class, 'settingsSave'], ['admin']);

/* اگر در حالت زیردامنه‌ی وبلاگ هستیم، نامک‌های ریشه هم به مقاله متصل شوند */
if (is_blog_subdomain()) {
    $router->get('/{slug}', [BlogController::class, 'show']);
    $router->post('/{slug}/comment', [BlogController::class, 'commentSubmit']);
}
