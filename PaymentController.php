<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Catalog;
use App\Core\Controller;
use App\Core\Database;
use App\Core\Payment;

/**
 * بازگشت از درگاه، پرداخت دستی (کارت‌به‌کارت) و پرداخت آزمایشی.
 */
final class PaymentController extends Controller
{
    /** بازگشت از درگاه (GET یا POST بسته به درگاه) */
    public function callback(): void
    {
        $input = array_merge($_GET, $_POST);
        $result = Payment::callback($input);
        $payment = $result['payment'] ?? null;

        if ($result['ok'] && $payment) {
            if (!empty($result['already_paid'])) {
                flash('info', 'این پرداخت قبلاً تأیید شده است.');
                redirect(auth_check() ? '/panel/courses' : '/courses');
            }
            $this->finalize($payment);
            flash('success', 'پرداخت شما با موفقیت ثبت شد. 🌿');
            redirect('/panel/courses');
        }

        if ($payment) {
            flash('danger', $result['message'] ?? 'پرداخت انجام نشد.');
        } else {
            flash('danger', $result['message'] ?? 'بازگشت نامعتبر از درگاه.');
        }

        redirect(auth_check() ? '/panel/courses' : '/courses');
    }

    /** صفحه‌ی راهنمای واریز کارت‌به‌کارت */
    public function manual(string $id): void
    {
        $payment = $this->ownPayment($id);
        $course = Database::one('SELECT * FROM courses WHERE id = ?', [$payment['course_id']]);

        $this->render('payment/manual', [
            'title'   => 'پرداخت شهریه',
            'payment' => $payment,
            'course'  => $course,
        ], 'panel');
    }

    /** صفحه‌ی درگاه آزمایشی */
    public function test(string $id): void
    {
        $payment = $this->ownPayment($id);
        if ($payment['status'] === 'paid') {
            flash('info', 'این پرداخت قبلاً تأیید شده است.');
            redirect('/panel/courses');
        }
        $course = Database::one('SELECT * FROM courses WHERE id = ?', [$payment['course_id']]);

        $this->render('payment/test', [
            'title'   => 'درگاه آزمایشی',
            'payment' => $payment,
            'course'  => $course,
        ], 'panel');
    }

    /** تأیید پرداخت آزمایشی */
    public function testConfirm(string $id): void
    {
        $payment = $this->ownPayment($id);

        // تأیید آزمایشی فقط برای فاکتورِ آزمایشی و فقط وقتی درگاه سایت روی «آزمایشی» است
        if ((string) $payment['provider'] !== 'test' || Payment::provider() !== 'test') {
            $this->fail('درگاه آزمایشی برای این پرداخت فعال نیست.', '/panel/courses');
        }

        $result = Payment::callback(['trans_id' => $payment['authority']], true);

        if ($result['ok'] && !empty($result['already_paid'])) {
            $this->ok('این پرداخت قبلاً تأیید شده است.', '/panel/courses');
        }
        if ($result['ok'] && !empty($result['payment'])) {
            $this->finalize($result['payment']);
            $this->ok('پرداخت آزمایشی تأیید شد و ثبت‌نام فعال شد.', '/panel/courses');
        }

        $this->fail($result['message'] ?? 'تأیید آزمایشی انجام نشد.', '/panel/courses');
    }

    /** تلاش دوباره برای پرداخت یک فاکتور در انتظار */
    public function retry(string $id): void
    {
        $payment = $this->ownPayment($id);

        if ($payment['status'] === 'paid') {
            $this->ok('این پرداخت قبلاً انجام شده است.', '/panel/courses');
        }
        if (!in_array($payment['status'], ['pending', 'failed'], true)) {
            $this->fail('این پرداخت قابل ادامه نیست؛ از صفحه‌ی دوره دوباره ثبت‌نام کنید.', '/panel/courses');
        }

        // اگر مدیر در این فاصله درگاه را عوض کرده باشد (مثلاً از زرین‌پال به درگاه جدید)،
        // فاکتور تازه با درگاه فعلی ساخته می‌شود تا پرداخت قبلی مانع نشود.
        if ((string) $payment['provider'] !== Payment::provider()) {
            $newId = Payment::create([
                'user_id'       => (int) $payment['user_id'],
                'course_id'     => (int) $payment['course_id'],
                'enrollment_id' => (int) ($payment['enrollment_id'] ?? 0),
                'amount_toman'  => (int) $payment['amount_toman'],
                'original_toman'=> (int) ($payment['original_toman'] ?? $payment['amount_toman']),
                'discount_code' => (string) ($payment['discount_code'] ?? ''),
                'discount_toman'=> (int) ($payment['discount_toman'] ?? 0),
                'tuition_id'    => (int) ($payment['tuition_id'] ?? 0),
                'provider'      => Payment::provider(),
                'description'   => (string) $payment['description'],
            ]);
            Payment::markStatus($payment, 'canceled', 'فاکتور تازه با درگاه جدید ساخته شد');
            $payment = Payment::find($newId) ?? $payment;
        }

        $start = Payment::start((int) $payment['id']);
        if (!$start['ok']) {
            $this->fail($start['message'], '/panel/courses');
        }

        header('Location: ' . $start['redirect'], true, 302);
        exit;
    }

    /* ───────────── داخلی ───────────── */

    private function ownPayment(string $id): array
    {
        $payment = Payment::find((int) en_num($id));
        $user = auth_user();

        if (!$payment || (int) $payment['user_id'] !== (int) $user['id']) {
            $this->notFound('این پرداخت برای حساب شما ثبت نشده است.');
        }

        return $payment;
    }

    /** فعال‌سازی ثبت‌نام پس از پرداخت موفق */
    private function finalize(array $payment): void
    {
        $enrollmentId = (int) ($payment['enrollment_id'] ?? 0);
        $course = Database::one('SELECT * FROM courses WHERE id = ?', [$payment['course_id']]);

        if ($enrollmentId > 0) {
            $enrollment = Database::one('SELECT * FROM enrollments WHERE id = ?', [$enrollmentId]);
        } else {
            $enrollment = Database::one(
                'SELECT * FROM enrollments WHERE user_id = ? AND course_id = ?',
                [$payment['user_id'], $payment['course_id']]
            );
        }

        if (!$enrollment || !$course) {
            return;
        }

        // فقط ثبت‌نامِ در انتظار فعال می‌شود؛ ثبت‌نامِ لغوشده یا از قبل فعال دست نمی‌خورد
        if ($enrollment['status'] !== 'pending') {
            if ($enrollment['status'] === 'cancelled') {
                notify_user(
                    (int) $payment['user_id'],
                    'پرداخت برای ثبت‌نام لغوشده',
                    'پرداخت دوره‌ی «' . $course['title'] . '» ثبت شد، اما ثبت‌نام شما قبلاً لغو شده بود. لطفاً با مؤسسه تماس بگیرید.',
                    '/panel/courses'
                );
                audit('payment.paid_cancelled_enrollment', 'Payment', (int) $payment['id'], 'course=' . $course['id']);
            }
            return;
        }

        // «پس از پرداخت، ثبت‌نام خودکار فعال شود»؛ اگر خاموش باشد منتظر تأیید مؤسسه می‌ماند
        $autoActivate = (string) setting('payment_auto_activate', '1') === '1';

        // قفل ردیف دوره تا دو پرداختِ همزمان، بیش از ظرفیت وارد نشوند
        $status = Database::transaction(function () use ($course, $enrollment, $autoActivate) {
            Database::one('SELECT capacity FROM courses WHERE id = ? FOR UPDATE', [$course['id']]);
            $enrolled = Catalog::enrolledCount((int) $course['id']);

            $status = 'active';
            if ($enrolled >= (int) $course['capacity']) {
                $status = 'waitlist';
            } elseif (!$autoActivate) {
                $status = 'pending';
            }

            Database::query(
                "UPDATE enrollments SET status = ?, decided_at = NOW(), decided_by = NULL WHERE id = ? AND status = 'pending'",
                [$status, $enrollment['id']]
            );
            return $status;
        });

        $label = match ($status) {
            'active'   => 'فعال شد',
            'pending'  => 'در انتظار تأیید مؤسسه است',
            'waitlist' => 'به لیست انتظار رفت (ظرفیت تکمیل)',
            default    => 'ثبت شد',
        };

        notify_user(
            (int) $payment['user_id'],
            'پرداخت شهریه تأیید شد',
            'دوره‌ی «' . $course['title'] . '» — ثبت‌نام شما ' . $label . '.',
            '/panel/courses'
        );

        $teacherUserId = (int) Database::value('SELECT user_id FROM teachers WHERE id = ?', [$course['teacher_id']]);
        if ($teacherUserId) {
            notify_user(
                $teacherUserId,
                'ثبت‌نام پرداخت‌شده در دوره',
                'شهریه‌ی دوره‌ی «' . $course['title'] . '» پرداخت و ثبت‌نام ' . $label . '.',
                '/teacher/courses/' . $course['id']
            );
        }

        audit('payment.paid', 'Payment', (int) $payment['id'], 'course=' . $course['id'] . ' amount=' . $payment['amount_toman']);
    }
}
