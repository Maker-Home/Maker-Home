<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Payments;

use App\ApiClient\AccountingRecordType;
use App\ApiClient\ApiPool;
use App\ApiClient\LedgerPayment;
use App\ApiClient\LedgerPaymentMethod;
use App\ApiClient\LedgerRefund;
use App\ApiClient\Money;
use App\ApiClient\PaymentInclude;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Money\Billing\PayerBillingReader;
use App\Services\Admin\AccountingPlugin;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\RecordPostings;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\Lists\Stepping;
use App\Support\Admin\MoneyAmount;
use App\Support\Admin\MoneyWords;
use App\Support\Admin\PaymentIncludes;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/payments/{paymentId}`: one payment (PAY-5, PAY-10, PAY-11, PAY-24, W-15,
 * W-123, readPayment): who paid, how, how much and when; the charge that took it and the dispute of
 * that charge; the receipt, each line it paid on its invoice; each refund of it, with the dispute it
 * answers; each refund ordered and still to settle, which leads to its own page; and what of it is
 * credit. A payment that could not be applied waits for the treasurer's decision, and the page offers its two ways out: refund it to the
 * card from its credit, or keep it as credit the payer can spend ({@see ReleaseCredit}). A payment made
 * through the payment company is refunded in two steps ({@see ShowRefundForm}); money given back outside
 * the system is recorded ({@see ShowExternalRefundForm}). A payment whose dispute is open or lost offers
 * no refund, and says why (PAY-11). A payment the import brought is refunded here once its charge's id
 * at the payment company is given and matches ({@see SetProviderReference}); until then the page asks for
 * the id, and where the server refuses one, offers to refund it at the company and record that here. The
 * read names its dispute to a caller who may see disputes. For a person who may read the postings to the
 * books (PAY-15, QBO-6), the payment's posting line stands in its Status card and each refund's in its row,
 * each with Retry where it offers one. Each press of the page is answered in place.
 *
 * The payment has no field of its own, so its page stands under the record head with no Save: its acts
 * stand in More. Opened from the list of payments, whose address its link carries ({@see PaymentList}), it
 * steps through the list (readPaymentNeighbors). Opened from another page of the site, as a person's page
 * or an invoice, Back alone leads there, its address kept ({@see OpenedFrom}), to the Billing tab where that
 * is the person's page; opened any other way, Back alone leads to the list.
 */
final readonly class ShowPayment
{
    /** The release's form on the page, as its refusal names it. */
    public const string RELEASE_FORM = 'release';

    /** The form that gives the payment company's id for the charge of a payment the import brought. */
    public const string PROVIDER_REFERENCE_FORM = 'providerReference';

    /** The parts a press made in what waits on the payment redraws (public/assets/parts.js): every part, that one first. */
    public const string ACTS = 'paymentActs paymentHead paymentFacts';

    /** The parts a modal opened from the head redraws once it is saved: every part, the head first. */
    public const string HEAD = 'paymentHead paymentActs paymentFacts';

    /** What Back says where the page leads back to the list. */
    public const string BACK_TO = 'Payments';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  IdempotencyKeys  $keys  The key the release carries.
     * @param  AdminResponses  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     * @param  Stepping  $stepping  The way to step through the list the page was opened from.
     * @param  UrlGenerator  $urls  The list, for Back alone.
     * @param  RecordPostings  $postings  The postings of the payment and its refunds.
     * @param  AccountingPlugin  $books  The books' name.
     */
    public function __construct(
        private ApiPool $pool,
        private CurrentPerson $access,
        private IdempotencyKeys $keys,
        private AdminResponses $pages,
        private Factory $views,
        private Stepping $stepping,
        private UrlGenerator $urls,
        private RecordPostings $postings,
        private AccountingPlugin $books,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the address it was opened from in `from`.
     * @param  string  $paymentId  The payment's id, from the path.
     */
    public function __invoke(Request $request, string $paymentId): Response|RedirectResponse
    {
        $opened = OpenedFrom::redirect($request);
        if ($opened !== null) {
            return $opened;
        }
        $this->access->token();
        $payment = $this->pool->readPayment($paymentId, PaymentInclude::PaidLines->value.','.PaymentInclude::Refunds->value.','.PaymentInclude::OpenRefundOrders->value)->answer();
        if ($payment instanceof Refusal) {
            return $this->pages->refusedPage($payment, 'readPayment', 'Payment');
        }
        // The receipt names every line, and what is left to give back and which dispute stops a refund count every refund.
        $paidLines = PaymentIncludes::paidLines($this->pool, $payment);
        if ($paidLines instanceof Refusal) {
            return $this->pages->refusedPage($paidLines, 'listPaymentPaidLines', 'Payment');
        }
        $refunds = PaymentIncludes::refunds($this->pool, $payment);
        if ($refunds instanceof Refusal) {
            return $this->pages->refusedPage($refunds, 'listPaymentRefunds', 'Payment');
        }
        $openRefundOrders = PaymentIncludes::openRefundOrders($this->pool, $payment);
        if ($openRefundOrders instanceof Refusal) {
            return $this->pages->refusedPage($openRefundOrders, 'listRefundOrders', 'Payment');
        }
        $askedPosting = $this->postings->ask(AccountingRecordType::Payment, $payment->id);
        $askedRefunds = [];
        foreach ($refunds as $refund) {
            $askedRefunds[$refund->id] = $this->postings->ask(AccountingRecordType::Refund, $refund->id);
        }
        if ($askedPosting !== null) {
            $this->books->ask();
        }
        $steps = $this->stepping->steps($request, PaymentList::ROUTE, PaymentList::OPERATION, $paymentId, 'admin.payments.show', 'paymentId');
        $disputes = self::disputesStoppingRefunds($payment, $refunds);
        $left = self::leftToGiveBack($payment);

        return new Response($this->views->make('admin.money.payments.show', [
            'payment' => $payment,
            'paidLines' => $paidLines,
            'refunds' => $refunds,
            'openRefundOrders' => $openRefundOrders,
            'disputes' => $disputes,
            'left' => $left,
            'refundable' => $disputes === [] && $left->amount > 0 && self::refundsHere($payment),
            'releaseKey' => $this->keys->forForm($request, self::RELEASE_FORM),
            'asksProviderReference' => $payment->broughtByImport && $payment->method === LedgerPaymentMethod::Plugin,
            'posting' => RecordPostings::getResult($askedPosting),
            'refundPostings' => array_map(RecordPostings::getResult(...), $askedRefunds),
            'booksName' => $askedPosting === null ? AccountingPlugin::BOOKS : $this->books->name(),
            'steps' => $steps ?? PayerBillingReader::toBilling(OpenedFrom::backAlone($request, $this->urls->route(PaymentList::ROUTE), self::BACK_TO)),
            'kept' => OpenedFrom::kept($request),
        ])->render());
    }

    /**
     * What is left of the payment to give back: what it was, less what its refunds gave back.
     *
     * @param  LedgerPayment  $payment  The payment.
     */
    public static function leftToGiveBack(LedgerPayment $payment): Money
    {
        $left = MoneyAmount::less($payment->amount, $payment->refunded);

        return $left->amount > 0 ? $left : new Money(0, $left->currency);
    }

    /**
     * The disputes of the payment that stop a refund of it (PAY-11): each its refunds name, which a lost
     * dispute or a chargeback recorded by hand does, then its charge's dispute where that is open or
     * lost. The read names the dispute only to a caller who may see disputes: for another, one not found
     * here is refused by the API itself, in its own words.
     *
     * @param  LedgerPayment  $payment  The payment, as read.
     * @param  list<LedgerRefund>  $refunds  Every refund of it.
     * @return list<string> Each dispute's id, once.
     */
    public static function disputesStoppingRefunds(LedgerPayment $payment, array $refunds): array
    {
        $found = [];
        foreach ($refunds as $refund) {
            if ($refund->disputeId !== null) {
                $found[] = $refund->disputeId;
            }
        }
        if ($payment->dispute !== null && MoneyWords::disputeStopsRefunds($payment->dispute->state)) {
            $found[] = $payment->dispute->id;
        }

        return array_values(array_unique($found));
    }

    /**
     * Whether the payment goes back through the payment company that took it: one made through a
     * payment plugin, the import's among them once its charge's id is given and matched (PAY-10). Cash, a
     * check and a transfer go back by hand.
     *
     * @param  LedgerPayment  $payment  The payment.
     */
    public static function refundsHere(LedgerPayment $payment): bool
    {
        return $payment->method === LedgerPaymentMethod::Plugin && (! $payment->broughtByImport || $payment->providerReference !== null);
    }
}
