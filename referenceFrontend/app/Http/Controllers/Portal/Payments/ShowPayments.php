<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Payments;

use App\ApiClient\AccountInclude;
use App\ApiClient\ApiClient;
use App\ApiClient\ApiPool;
use App\ApiClient\BillingAccountSummary;
use App\ApiClient\CurrentToken;
use App\ApiClient\LedgerInvoice;
use App\ApiClient\LedgerInvoiceState;
use App\ApiClient\Membership;
use App\ApiClient\MembershipPlanChange;
use App\ApiClient\PaymentPluginUse;
use App\ApiClient\PlanChangeState;
use App\ApiClient\Refusal;
use App\ApiClient\ReimbursementRequest;
use App\ApiClient\ReimbursementRequestList;
use App\ApiClient\ReimbursementRequestState;
use App\Http\Controllers\Portal\Membership\CancelPlanChange;
use App\Http\Controllers\Portal\Membership\ReactivateMembership;
use App\Http\Controllers\Portal\Reimbursements\ShowAskReimbursement;
use App\Http\Controllers\Portal\Reimbursements\WithdrawReimbursement;
use App\Http\Controllers\Portal\Store\RecurringPage;
use App\Services\Api\RefusalsForPeople;
use App\Services\Checkout\CheckoutStarts;
use App\Services\Checkout\OfferedPlugins;
use App\Services\Checkout\PaymentChoice;
use App\Services\Portal\PlanPeopleSection;
use App\Services\Portal\PortalPerson;
use App\Services\Portal\PortalRecurring;
use App\Services\Portal\PortalResponses;
use App\Support\Admin\FormFaults;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\RecordTags;
use App\Support\Api\ShownRefusal;
use App\Support\Portal\FreeMonthWords;
use App\Support\Portal\MembershipChoices;
use App\Support\Portal\PortalRefusals;
use App\Support\Portal\StatusWords;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /portal/payments`: the member's own Billing page (docs/design.md POR-6, PAY-36, PAY-16, MEM-9): first
 * their membership, from their own record (`readPerson`), with its standing, its plan and its last paid day or
 * the day it ends, how many free months it has left with what they do on its plan's term, read from the plan
 * (`readPlan`) only where it has any (PAY-73), and what it offers in its state: Change plan and Cancel
 * membership for one that renews, Keep membership for one canceled ({@see ReactivateMembership}), Cancel change
 * for a change of plan scheduled ({@see CancelPlanChange}), drawn disabled for a person the membership is not
 * theirs to change, Join
 * again for one that lapsed or ended, Become a member for a person with none; and for the payer of a plan that
 * covers more than one person, the people on the plan, with Add a person, Send again and Remove
 * ({@see PlanPeopleSection}). Then what they owe, what is overdue and in credit, and the next charge with its
 * lines, from `readAccount`; each invoice still owed on, with Pay by the saved card and Pay with a new card; the
 * invoices and the payments, the receipts, and the saved card, each the first page of its list included in
 * the account's read (`invoices`, `payments`, `paymentMethods`), with Replace and Remove, or Save a card where none is saved. Each
 * form that starts a checkout draws the ways to pay the server offers for it ({@see PaymentChoice}): for
 * recurring charges, of plugins that save, for Save a card and Replace the card; for the invoice's
 * `checkoutUse` for Pay with a new card, and for recurring charges while its box saves the card. A
 * membership that is canceled is said to be charged no more, with the day it ends (MEM-9), and a change of plan
 * scheduled for the next billing day is named, with its day, as the record gives it (MEM-7). Each list reads its
 * newest page. A read the API refuses says so where it would stand, and the rest is drawn. The sentence that
 * says what was done is drawn at the top, and the API's refusal of a form in the card of that form.
 *
 * Last, the section Reimbursements (PAY-74, PAY-78): the person's own reimbursement requests
 * (`listPersonReimbursementRequests`), the newest page, each with its amount, what it was for, its class where it
 * names one, its way, where it stands and the treasurer's reason, and Withdraw behind the kit's "are you sure"
 * beside one that waits ({@see WithdrawReimbursement}); then Ask for a reimbursement, opening its form in the
 * modal ({@see ShowAskReimbursement}), drawn disabled with the kit's sentence for a person who may not ask.
 * Withdraw and a request sent redraw the section ({@see self::REIMBURSEMENTS}).
 *
 * Remove the card acts in place (public/assets/parts.js), redrawing the saved card and the invoices to pay,
 * whose buttons follow it ({@see self::METHOD}); Keep membership and Cancel change redraw the membership's card
 * and What you owe ({@see self::MEMBERSHIP}); End and Stop on the card Recurring redraw it and What you owe
 * ({@see self::RECURRING}). Save a card, Replace the card and each way to pay start a
 * checkout or a charge, so each is a page of its own and never acts in place. Each form that pays carries a key
 * of its own ({@see self::savedMethodPayForm()}, {@see self::newCardPayForm()}), so the key kept after an unsure
 * refusal comes back to that form alone.
 */
final readonly class ShowPayments
{
    /** The page's title. */
    public const string TITLE = 'Billing';

    /** The name the forms that pay an invoice begin with, for a refusal shown above the list. */
    public const string PAY_FORM = 'payInvoice';

    /** The name of the forms that cancel and keep the membership, and cancel a change of plan, for a refusal shown in its card. */
    public const string MEMBERSHIP_FORM = 'membership';

    /** The name of the forms of the saved card, for a refusal shown in its card. */
    public const string METHOD_FORM = 'paymentMethod';

    /** The parts Remove the card redraws: the saved card, with its refusal, and the invoices to pay, whose ways to pay follow whether a card is saved. */
    public const string METHOD = 'savedCard toPay';

    /** The parts Keep membership and Cancel change redraw: the membership's card, with its refusal, and What you owe, which says when a canceled membership ends. */
    public const string MEMBERSHIP = 'membershipCard paymentsOwedCard';

    /** The part Withdraw and Ask for a reimbursement redraw: the person's reimbursement requests, with a refusal. */
    public const string REIMBURSEMENTS = 'billingReimbursements';

    /** What the button that opens the form asking for a reimbursement reads. */
    public const string ASK_FOR_REIMBURSEMENT = 'Ask for a reimbursement';

    /** How many reimbursement requests are read. */
    public const int REIMBURSEMENTS_SHOWN = 25;

    /** The parts End and Stop redraw: the card Recurring, with its refusal, and What you owe, whose next charge holds what recurs. */
    public const string RECURRING = RecurringPage::PART.' paymentsOwedCard';

    /**
     * The name of one invoice's Pay with your saved card, as its refusal names it, so its idempotency key is its own.
     *
     * @param  string  $invoiceId  The invoice's id.
     */
    public static function savedMethodPayForm(string $invoiceId): string
    {
        return self::PAY_FORM.'-savedMethod-'.$invoiceId;
    }

    /**
     * The name of one invoice's Pay with a new card, as its refusal names it, so its idempotency key is its own.
     *
     * @param  string  $invoiceId  The invoice's id.
     */
    public static function newCardPayForm(string $invoiceId): string
    {
        return self::PAY_FORM.'-newCard-'.$invoiceId;
    }

    /**
     * The refusal of any form that pays an invoice, which To pay draws at its top.
     *
     * @param  FormFaults  $faults  What the last form left.
     */
    public static function payRefusal(FormFaults $faults): ?ShownRefusal
    {
        return $faults->form !== null && str_starts_with($faults->form, self::PAY_FORM.'-') ? $faults->refusal : null;
    }

    /** How many invoices and payments are read. */
    public const int LIST_LIMIT = 50;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  PortalRecurring  $recurring  The person's recurring items, which the card Recurring draws.
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Whose payments these are.
     * @param  PortalResponses  $responses  The page when the API refuses who is calling.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  IdempotencyKeys  $keys  The key each form sends once.
     * @param  Session  $session  What the last form left.
     * @param  Factory  $views  Blade.
     * @param  PlanPeopleSection  $planPeople  The people on the plan, for its payer.
     * @param  CheckoutStarts  $starts  The ways to pay each form that starts a checkout offers.
     * @param  UrlGenerator  $urls  Where a reimbursement request's Withdraw goes.
     */
    public function __construct(
        private PortalRecurring $recurring,
        private ApiPool $pool,
        private ApiClient $api,
        private PortalPerson $person,
        private PortalResponses $responses,
        private RefusalsForPeople $refusals,
        private IdempotencyKeys $keys,
        private Session $session,
        private Factory $views,
        private PlanPeopleSection $planPeople,
        private CheckoutStarts $starts,
        private UrlGenerator $urls,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, for the keys of a form refused.
     */
    public function __invoke(Request $request): Response
    {
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->responses->refusedPage($token ?? PortalRefusals::unreadable(), 'readCurrentToken', self::TITLE);
        }
        $personId = $token->person->id;
        // The person's record with their recurring items, and the account with its invoices, payments and
        // saved methods, together with the organization.
        $this->recurring->askWithRecord();
        $this->person->ask();
        $askedAccount = $this->pool->readAccount($personId, implode(',', [AccountInclude::PaymentMethods->value, AccountInclude::Invoices->value, AccountInclude::Payments->value]));
        $askedReimbursements = $this->pool->listPersonReimbursementRequests($personId, limit: self::REIMBURSEMENTS_SHOWN);
        $account = $askedAccount->answer();
        $invoices = self::included($account, $account instanceof Refusal ? null : $account->included?->invoices);
        $payments = self::included($account, $account instanceof Refusal ? null : $account->included?->payments);
        $methods = self::included($account, $account instanceof Refusal ? null : $account->included?->paymentMethods);
        $invoiceItems = $invoices instanceof Refusal ? [] : $invoices->items;
        $method = $methods instanceof Refusal ? null : ($methods->items[0] ?? null);
        $memberships = $this->person->memberships();
        $told = is_array($memberships) ? StatusWords::told($memberships) : null;
        $toPay = array_values(array_filter($invoiceItems, self::owedOn(...)));
        $plan = $told !== null && $told->freeMonthsLeft > 0 ? $this->pool->readPlan($told->plan->id)->answer() : null;
        $offered = $this->starts->offered($this->api);

        return new Response($this->views->make('portal.payments.show', [
            'account' => $account instanceof Refusal ? null : $account,
            'accountRefused' => $account instanceof Refusal ? $this->refusals->forPerson($account, 'readAccount') : null,
            'invoices' => $invoiceItems,
            'toPay' => $toPay,
            'invoicesRefused' => $invoices instanceof Refusal ? $this->refusals->forPerson($invoices, 'readAccount') : null,
            'payments' => $payments instanceof Refusal ? [] : $payments->items,
            'paymentsRefused' => $payments instanceof Refusal ? $this->refusals->forPerson($payments, 'readAccount') : null,
            'method' => $method,
            'dues' => $method === null ? [] : $this->dues($toPay),
            'methodsRefused' => $methods instanceof Refusal ? $this->refusals->forPerson($methods, 'readAccount') : null,
            'membership' => $told,
            'standing' => StatusWords::sentence($told),
            'freeMonths' => $told === null || $told->freeMonthsLeft === 0 ? null : FreeMonthWords::left($told->freeMonthsLeft, $plan === null || $plan instanceof Refusal ? null : $plan->term,
                $account instanceof Refusal ? null : FreeMonthWords::renewsOn($account->things, $told->id), 'your'),
            'membershipRefused' => $memberships instanceof Refusal ? $this->refusals->forPerson($memberships, 'readPerson') : null,
            'planPeople' => $this->planPeople->values($request, $told, true),
            'canceled' => $told !== null && MembershipChoices::isCanceled($told) ? $told : null,
            'scheduledPlan' => self::scheduledPlan($told),
            // Whether the membership is the person's own, as its holder or its household's payer, who removes a change that waits on it.
            'ownMembership' => $told !== null && $told->person->id === $personId,
            'faults' => FormFaults::fromSession($this->session),
            'payKeys' => $this->payKeys($request, $toPay),
            'methodKey' => $this->keys->forForm($request, self::METHOD_FORM),
            'methodChoice' => $methods instanceof Refusal ? PaymentChoice::none() : $offered->choice(PaymentPluginUse::RecurringCharges, true),
            'payChoices' => $this->payChoices($offered, $toPay, $methods instanceof Refusal ? false : $method === null),
            'reimbursements' => $this->reimbursements($request, $askedReimbursements->answer()),
        ])->render());
    }

    /**
     * The person's own reimbursement requests, as the section draws them, each with where its Withdraw goes and
     * the version tag that goes with it while it waits.
     *
     * @param  Request  $request  The request, for the version tag a form drew.
     * @param  ReimbursementRequestList|Refusal  $listed  The person's requests.
     * @return array{requests: list<array{request: ReimbursementRequest, withdraw: ?string, etag: ?string}>, refused: ?ShownRefusal}
     */
    private function reimbursements(Request $request, ReimbursementRequestList|Refusal $listed): array
    {
        $requests = [];
        foreach ($listed instanceof Refusal ? [] : array_reverse($listed->items) as $asked) {
            $waits = $asked->state === ReimbursementRequestState::Waiting;
            $requests[] = [
                'request' => $asked,
                'withdraw' => $waits ? $this->urls->route('portal.payments.reimbursements.withdraw', ['reimbursementRequestId' => $asked->id]) : null,
                'etag' => $waits ? RecordTags::forForm($request, WithdrawReimbursement::form($asked->id), $asked->etag) : null,
            ];
        }

        return ['requests' => $requests, 'refused' => $listed instanceof Refusal ? $this->refusals->forPerson($listed, 'listPersonReimbursementRequests') : null];
    }

    /**
     * One list of the account as its read gave it: the first page; the account's refusal where the account
     * was refused; `unexpected` where the list was offered and not given, or the person may not be given it,
     * which on their own account does not happen.
     *
     * @template T of object
     *
     * @param  BillingAccountSummary|Refusal  $account  The account as read.
     * @param  T|null  $given  What the read gave of it.
     * @return T|Refusal
     */
    private static function included(BillingAccountSummary|Refusal $account, ?object $given): object
    {
        if ($account instanceof Refusal) {
            return $account;
        }

        return $given ?? PortalRefusals::unreadable();
    }

    /**
     * Each invoice still owed on as read alone, which says what of the member's credit comes off paying it
     * with the saved card and what the card is charged (PAY-32), by the invoice's id; an invoice whose read
     * was refused is left out, and its button names what is owed.
     *
     * @param  list<LedgerInvoice>  $toPay  The invoices still owed on.
     * @return array<string, LedgerInvoice>
     */
    private function dues(array $toPay): array
    {
        $dues = [];
        foreach ($toPay as $invoice) {
            $read = $this->pool->readInvoice($invoice->id)->answer();
            if ($read instanceof LedgerInvoice && $read->amountDue !== null && $read->creditApplied !== null) {
                $dues[$invoice->id] = $read;
            }
        }

        return $dues;
    }

    /**
     * The ways to pay of each invoice's Pay with a new card, by the invoice's id: those offered for its
     * `checkoutUse`, and, where the form offers to save the card, those offered for recurring charges that
     * save, shown while its box is ticked.
     *
     * @param  OfferedPlugins  $offered  The plugins offered, read once for each use.
     * @param  list<LedgerInvoice>  $toPay  The invoices still owed on.
     * @param  bool  $offersSave  Whether the form offers to save the card: no card is saved, as the read says.
     * @return array<string, PaymentChoice>
     */
    private function payChoices(OfferedPlugins $offered, array $toPay, bool $offersSave): array
    {
        $choices = [];
        foreach ($toPay as $invoice) {
            $choices[$invoice->id] = $offersSave ? $offered->choiceWithSave($invoice->checkoutUse, PayWithNewCard::SAVE_FIELD) : $offered->choice($invoice->checkoutUse);
        }

        return $choices;
    }

    /**
     * The idempotency key of each form that pays an invoice, its own, by the invoice's id.
     *
     * @param  Request  $request  The request, for the key of a form refused.
     * @param  list<LedgerInvoice>  $toPay  The invoices still owed on.
     * @return array<string, array{savedMethod: string, newCard: string}>
     */
    private function payKeys(Request $request, array $toPay): array
    {
        $keys = [];
        foreach ($toPay as $invoice) {
            $keys[$invoice->id] = ['savedMethod' => $this->keys->forForm($request, self::savedMethodPayForm($invoice->id)), 'newCard' => $this->keys->forForm($request, self::newCardPayForm($invoice->id))];
        }

        return $keys;
    }

    /**
     * The change of plan the membership has scheduled for the next billing day; null for none, and where the
     * record cannot be read.
     *
     * @param  ?Membership  $membership  The membership told, as read.
     */
    private static function scheduledPlan(?Membership $membership): ?MembershipPlanChange
    {
        $change = $membership?->pendingPlanChange;

        return $change !== null && $change->state === PlanChangeState::Scheduled ? $change : null;
    }

    /**
     * Whether something is still owed on an invoice, so it can be paid.
     *
     * @param  LedgerInvoice  $invoice  The invoice.
     */
    public static function owedOn(LedgerInvoice $invoice): bool
    {
        return in_array($invoice->state, [LedgerInvoiceState::Open, LedgerInvoiceState::PartPaid], true) && $invoice->owed->amount > 0;
    }
}
