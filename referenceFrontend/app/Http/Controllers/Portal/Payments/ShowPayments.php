<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Payments;

use App\ApiClient\ApiClient;
use App\ApiClient\CurrentToken;
use App\ApiClient\LedgerInvoice;
use App\ApiClient\LedgerInvoiceState;
use App\ApiClient\Membership;
use App\ApiClient\MembershipPlanChange;
use App\ApiClient\PlanChangeState;
use App\ApiClient\Refusal;
use App\Http\Controllers\Portal\Membership\ReactivateMembership;
use App\Services\Api\RefusalsForPeople;
use App\Services\Portal\PlanPeopleSection;
use App\Services\Portal\PortalAnswers;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\FormFaults;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Portal\MembershipChoices;
use App\Support\Portal\PortalRefusals;
use App\Support\Portal\StandingWords;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /portal/payments`: the member's own Billing page (docs/design.md POR-6, PAY-36, PAY-16, MEM-9): first
 * their membership, from their own record (`readPerson`), with its standing, its plan and its last paid day or
 * the day it ends, and what it offers in its state: Change plan and Cancel membership for one that renews,
 * Keep membership for one canceled ({@see ReactivateMembership}), Join
 * again for one that lapsed or ended, Become a member for a person with none; and for the payer of a plan that
 * covers more than one person, the people on the plan, with Add a person, Send again and Remove
 * ({@see PlanPeopleSection}). Then what they owe, what is overdue and in credit, and the next charge with its
 * lines, from `readAccount`; each invoice still owed on, with Pay by the saved card and Pay with a new card; the
 * invoices and the payments, the receipts, from `listPersonInvoices` and `listPersonPayments`; and the saved
 * card, from `listPersonPaymentMethods`, with Replace and Remove, or Save a card where none is saved. A
 * membership that is canceled is said to be charged no more, with the day it ends (MEM-9), and a change of plan
 * scheduled for the next billing day is named, with its day, as the record gives it (MEM-7). Each list reads its
 * newest page. A read the API refuses says so where it would stand, and the rest is drawn. The sentence that
 * says what was done, or the API's refusal of a form, is drawn at the top.
 */
final readonly class ShowPayments
{
    /** The page's title. */
    public const string TITLE = 'Billing';

    /** The name of the forms that pay an invoice, for a refusal shown above the list. */
    public const string PAY_FORM = 'payInvoice';

    /** The name of the forms that cancel and keep the membership, for a refusal shown at the top. */
    public const string MEMBERSHIP_FORM = 'membership';

    /** The name of the forms of the saved card, for a refusal shown in its card. */
    public const string METHOD_FORM = 'paymentMethod';

    /** How many invoices and payments are read. */
    public const int LIST_LIMIT = 50;

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Whose payments these are.
     * @param  PortalAnswers  $answers  The page when the API refuses who is calling.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  IdempotencyKeys  $keys  The key each form sends once.
     * @param  Session  $session  What the last form left.
     * @param  Factory  $views  Blade.
     * @param  PlanPeopleSection  $planPeople  The people on the plan, for its payer.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private PortalAnswers $answers,
        private RefusalsForPeople $refusals,
        private IdempotencyKeys $keys,
        private Session $session,
        private Factory $views,
        private PlanPeopleSection $planPeople,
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
            return $this->answers->refusedPage($token ?? PortalRefusals::unreadable(), 'readCurrentToken', self::TITLE);
        }
        $personId = $token->personId;
        $account = $this->api->readAccount($personId);
        $invoices = $this->api->listPersonInvoices($personId, null, self::LIST_LIMIT);
        $payments = $this->api->listPersonPayments($personId, null, self::LIST_LIMIT);
        $methods = $this->api->listPersonPaymentMethods($personId);
        $invoiceItems = $invoices instanceof Refusal ? [] : $invoices->items;
        $memberships = $this->person->memberships();
        $told = is_array($memberships) ? StandingWords::told($memberships) : null;

        return new Response($this->views->make('portal.payments.show', [
            'account' => $account instanceof Refusal ? null : $account,
            'accountRefused' => $account instanceof Refusal ? $this->refusals->forPerson($account, 'readAccount') : null,
            'invoices' => $invoiceItems,
            'toPay' => array_values(array_filter($invoiceItems, self::owedOn(...))),
            'invoicesRefused' => $invoices instanceof Refusal ? $this->refusals->forPerson($invoices, 'listPersonInvoices') : null,
            'payments' => $payments instanceof Refusal ? [] : $payments->items,
            'paymentsRefused' => $payments instanceof Refusal ? $this->refusals->forPerson($payments, 'listPersonPayments') : null,
            'method' => $methods instanceof Refusal ? null : ($methods->items[0] ?? null),
            'methodsRefused' => $methods instanceof Refusal ? $this->refusals->forPerson($methods, 'listPersonPaymentMethods') : null,
            'membership' => $told,
            'standing' => StandingWords::sentence($told),
            'membershipRefused' => $memberships instanceof Refusal ? $this->refusals->forPerson($memberships, 'readPerson') : null,
            'planPeople' => $this->planPeople->values($request, $told, true),
            'canceled' => $told !== null && MembershipChoices::isCanceled($told) ? $told : null,
            'scheduledPlan' => self::scheduledPlan($told),
            'faults' => FormFaults::fromSession($this->session),
            'payKey' => $this->keys->forForm($request, self::PAY_FORM),
            'methodKey' => $this->keys->forForm($request, self::METHOD_FORM),
        ])->render());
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
