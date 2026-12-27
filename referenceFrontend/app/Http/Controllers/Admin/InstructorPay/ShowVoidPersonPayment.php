<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\InstructorPay;

use App\ApiClient\ApiPool;
use App\ApiClient\PersonPaymentInclude;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/instructor-pay/payments/{personPaymentId}/void`: Void, from a row of the Paid tab, offered to
 * a person who may manage instructor pay: the payment's instructor, amount and lines as the server answers
 * them, and the reason, which is needed (INS-6).
 *
 * The payment is kept, marked void, and its lines are owed again. It keeps the filter and the page of the
 * tab it was opened from, so Void goes back to them. It reads the payment once. A modal shows it; it is a
 * page of its own with script off.
 */
final readonly class ShowVoidPersonPayment
{
    /** The form's name on its page. */
    public const string FORM = 'voidPersonPayment';

    /**
     * @param  IdempotencyKeys  $keys  The key the form carries.
     * @param  AdminResponses  $pages  The page when the API refuses.
     */
    public function __construct(
        private ApiPool $pool,
        private IdempotencyKeys $keys,
        private AdminResponses $pages,
        private Factory $views,
    ) {}

    /**
     * The filter and the page of the Paid tab a request carries, in its query or its form.
     *
     * @return array<string, string>
     */
    public static function keptOf(Request $request): array
    {
        $kept = [];
        foreach ([PaidList::PERSON, PaidList::PAID_FROM, PaidList::PAID_UNTIL, 'cursor'] as $field) {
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
     * @param  string  $personPaymentId  The payment, from the path.
     */
    public function __invoke(Request $request, string $personPaymentId): Response
    {
        $unopened = $this->pages->unlessRoleGrants('voidPersonPayment', InstructorPayTabs::TITLE);
        if ($unopened !== null) {
            return $unopened;
        }
        $payment = $this->pool->readPersonPayment($personPaymentId, PersonPaymentInclude::Earnings->value)->answer();
        if ($payment instanceof Refusal) {
            return $this->pages->refusedPage($payment, 'readPersonPayment', InstructorPayTabs::TITLE);
        }
        $earnings = ShowPersonPayment::earnings($this->pool, $payment);
        if ($earnings instanceof Refusal) {
            return $this->pages->refusedPage($earnings, 'listPersonPaymentEarnings', InstructorPayTabs::TITLE);
        }

        return new Response($this->views->make('admin.instructorPay.void', [
            'payment' => $payment,
            'earnings' => $earnings,
            'kept' => self::keptOf($request),
            'idempotencyKey' => $this->keys->forForm($request, self::FORM),
        ])->render());
    }
}
