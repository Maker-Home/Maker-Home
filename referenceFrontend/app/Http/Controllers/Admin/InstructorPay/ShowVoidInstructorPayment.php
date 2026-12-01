<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\InstructorPay;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/instructorPay/payments/{instructorPaymentId}/void`: Void, from a row of the Paid tab
 * (docs/design.md INS-6, voidInstructorPayment), offered to a person who may manage instructor pay: the
 * payment's instructor, amount and lines as the server answers them, and the reason, which is needed. The
 * payment is kept, marked void, and its lines are owed again. It keeps the filter and the page of the tab
 * it was opened from (`personId`, `paidFrom`, `paidUntil`, `cursor`), so Void goes back to them. It reads the payment once. A modal
 * shows it; it is a page of its own with script off.
 */
final readonly class ShowVoidInstructorPayment
{
    /** The form's name on its page. */
    public const string FORM = 'voidInstructorPayment';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  IdempotencyKeys  $keys  The key the form carries.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiPool $pool,
        private IdempotencyKeys $keys,
        private AdminAnswers $pages,
        private Factory $views,
    ) {}

    /**
     * The filter and the page of the Paid tab a request carries, in its query or its form.
     *
     * @param  Request  $request  The request.
     * @return array<string, string>
     */
    public static function keptOf(Request $request): array
    {
        $kept = [];
        foreach ([PaidList::INSTRUCTOR, PaidList::PAID_FROM, PaidList::PAID_UNTIL, 'cursor'] as $field) {
            $value = FormInput::query($request, $field) ?? FormInput::filled($request, $field);
            if ($value !== null) {
                $kept[$field] = $value;
            }
        }

        return $kept;
    }

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the tab's filter and page in its query.
     * @param  string  $instructorPaymentId  The payment, from the path.
     */
    public function __invoke(Request $request, string $instructorPaymentId): Response
    {
        $unopened = $this->pages->unlessRoleGives('voidInstructorPayment', InstructorPayTabs::TITLE);
        if ($unopened !== null) {
            return $unopened;
        }
        $payment = $this->pool->readInstructorPayment($instructorPaymentId)->answer();
        if ($payment instanceof Refusal) {
            return $this->pages->refusedPage($payment, 'readInstructorPayment', InstructorPayTabs::TITLE);
        }

        return new Response($this->views->make('admin.instructorPay.void', [
            'payment' => $payment,
            'kept' => self::keptOf($request),
            'idempotencyKey' => $this->keys->forForm($request, self::FORM),
        ])->render());
    }
}
