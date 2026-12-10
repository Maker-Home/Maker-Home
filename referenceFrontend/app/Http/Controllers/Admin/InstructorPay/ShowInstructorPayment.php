<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\InstructorPay;

use App\ApiClient\AccountingRecordType;
use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Services\Admin\AccountingPlugin;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\RecordPostings;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/instructorPay/payments/{instructorPaymentId}`: a payment to an instructor, from a row of the
 * Paid tab (docs/design.md INS-6, readInstructorPayment): how and when it was paid, its reference, its
 * amount, the lines it covers (Class, Worked from, Amount), its note, who recorded it and, where it was
 * voided, who voided it and why; and, for a person who may read the postings to the books (PAY-15, QBO-6),
 * its posting line, with Retry where it offers one, a step of the modal ({@see RecordPostings}). It reads the
 * payment once, then its posting with the books' name. A modal shows it, with Close; it is a page of its
 * own with script off.
 */
final readonly class ShowInstructorPayment
{
    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     * @param  RecordPostings  $postings  The payment's posting.
     * @param  AccountingPlugin  $books  The books' name.
     */
    public function __construct(
        private ApiPool $pool,
        private AdminAnswers $pages,
        private Factory $views,
        private RecordPostings $postings,
        private AccountingPlugin $books,
    ) {}

    /**
     * The page.
     *
     * @param  string  $instructorPaymentId  The payment, from the path.
     */
    public function __invoke(string $instructorPaymentId): Response
    {
        $unopened = $this->pages->unlessRoleGives('readInstructorPayment', InstructorPayTabs::TITLE);
        if ($unopened !== null) {
            return $unopened;
        }
        $payment = $this->pool->readInstructorPayment($instructorPaymentId)->answer();
        if ($payment instanceof Refusal) {
            return $this->pages->refusedPage($payment, 'readInstructorPayment', InstructorPayTabs::TITLE);
        }

        $asked = $this->postings->ask(AccountingRecordType::InstructorPayment, $payment->id);
        if ($asked !== null) {
            $this->books->ask();
        }

        return new Response($this->views->make('admin.instructorPay.payment', [
            'payment' => $payment,
            'posting' => RecordPostings::answer($asked),
            'booksName' => $asked === null ? AccountingPlugin::BOOKS : $this->books->name(),
        ])->render());
    }
}
