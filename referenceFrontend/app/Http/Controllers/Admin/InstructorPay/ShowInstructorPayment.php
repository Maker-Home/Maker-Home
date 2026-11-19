<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\InstructorPay;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/instructorPay/payments/{instructorPaymentId}`: a payment to an instructor, from a row of the
 * Paid tab (docs/design.md INS-6, readInstructorPayment): how and when it was paid, its reference, its
 * amount, the lines it covers (Class, Worked from, Amount), its note, who recorded it and, where it was
 * voided, who voided it and why. It reads the payment once. A modal shows it, with Close; it is a page of
 * its own with script off.
 */
final readonly class ShowInstructorPayment
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  string  $instructorPaymentId  The payment, from the path.
     */
    public function __invoke(string $instructorPaymentId): Response
    {
        $unopened = $this->pages->unlessRoleGives(PermissionKey::MoneyInstructorPayView, InstructorPayTabs::TITLE);
        if ($unopened !== null) {
            return $unopened;
        }
        $payment = $this->api->readInstructorPayment($instructorPaymentId);
        if ($payment instanceof Refusal) {
            return $this->pages->refusedPage($payment, 'readInstructorPayment', InstructorPayTabs::TITLE);
        }

        return new Response($this->views->make('admin.instructorPay.payment', ['payment' => $payment])->render());
    }
}
