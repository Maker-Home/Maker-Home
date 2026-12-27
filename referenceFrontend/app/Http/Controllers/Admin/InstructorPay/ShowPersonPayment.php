<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\InstructorPay;

use App\ApiClient\AccountingRecordType;
use App\ApiClient\ApiPool;
use App\ApiClient\PersonEarning;
use App\ApiClient\PersonEarningList;
use App\ApiClient\PersonPayment;
use App\ApiClient\PersonPaymentInclude;
use App\ApiClient\Refusal;
use App\Services\Admin\AccountingPlugin;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\RecordPostings;
use App\Support\Api\WholeList;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/instructor-pay/payments/{personPaymentId}`: a person payment, from a row of the Paid tab, with
 * the lines it covers, its void where it has one and, for a person who may read the postings to the
 * books, its posting line, with Retry where it offers one (INS-6, PAY-15, QBO-6).
 *
 * It reads the payment once, then its posting with the books' name. A modal shows it, with Close; it is a
 * page of its own with script off.
 */
final readonly class ShowPersonPayment
{
    /**
     * @param  AdminResponses  $pages  The page when the API refuses.
     * @param  RecordPostings  $postings  The payment's posting.
     * @param  AccountingPlugin  $books  The books' name.
     */
    public function __construct(
        private ApiPool $pool,
        private AdminResponses $pages,
        private Factory $views,
        private RecordPostings $postings,
        private AccountingPlugin $books,
    ) {}

    /**
     * The page.
     *
     * @param  string  $personPaymentId  The payment, from the path.
     */
    public function __invoke(string $personPaymentId): Response
    {
        $unopened = $this->pages->unlessRoleGrants('readPersonPayment', InstructorPayTabs::TITLE);
        if ($unopened !== null) {
            return $unopened;
        }
        $payment = $this->pool->readPersonPayment($personPaymentId, PersonPaymentInclude::Earnings->value)->answer();
        if ($payment instanceof Refusal) {
            return $this->pages->refusedPage($payment, 'readPersonPayment', InstructorPayTabs::TITLE);
        }
        $earnings = self::earnings($this->pool, $payment);
        if ($earnings instanceof Refusal) {
            return $this->pages->refusedPage($earnings, 'listPersonPaymentEarnings', InstructorPayTabs::TITLE);
        }

        $asked = $this->postings->ask(AccountingRecordType::PersonPayment, $payment->id);
        if ($asked !== null) {
            $this->books->ask();
        }

        return new Response($this->views->make('admin.instructorPay.payment', [
            'payment' => $payment,
            'earnings' => $earnings,
            'posting' => RecordPostings::getResult($asked),
            'booksName' => $asked === null ? AccountingPlugin::BOOKS : $this->books->name(),
        ])->render());
    }

    /**
     * Every line a person payment covers, the oldest first: the first page its read includes and each page after it,
     * since its page and its void name each one; none where the read gave no such include.
     *
     * @param  ApiPool  $pool  Reads a later page.
     * @param  PersonPayment  $payment  The payment, read with `earnings`.
     * @return list<PersonEarning>|Refusal
     */
    public static function earnings(ApiPool $pool, PersonPayment $payment): array|Refusal
    {
        $first = $payment->included?->earnings;

        return $first === null ? [] : WholeList::after($first, static fn (string $cursor): PersonEarningList|Refusal => $pool->listPersonPaymentEarnings($payment->id, $cursor)->answer(), static fn (PersonEarningList $page): array => [$page->items, $page->nextCursor]);
    }
}
