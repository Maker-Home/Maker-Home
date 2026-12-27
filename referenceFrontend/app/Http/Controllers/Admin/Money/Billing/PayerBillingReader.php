<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Billing;

use App\ApiClient\AccountInclude;
use App\ApiClient\ApiPool;
use App\ApiClient\BillingAccountSummary;
use App\ApiClient\BillingThingList;
use App\ApiClient\InvoiceLineType;
use App\ApiClient\LedgerInvoiceList;
use App\ApiClient\LedgerPaymentList;
use App\ApiClient\LedgerPayoutOrderList;
use App\ApiClient\Membership;
use App\ApiClient\PaymentsSavedMethodList;
use App\ApiClient\PendingCall;
use App\ApiClient\Person;
use App\ApiClient\Plan;
use App\ApiClient\PlanTerm;
use App\ApiClient\RecoveryCaseDetailList;
use App\ApiClient\RecurringItemList;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RenewalHoldReason;
use App\Contracts\PooledReader;
use App\Http\Controllers\Admin\People\PersonPageRecord;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\IncludeStatus;
use App\Support\Admin\Lists\Steps;
use App\Support\Admin\MembershipWords;
use App\Support\Admin\PersonSections;
use App\Support\Admin\Relationships;
use App\Support\Api\ShownRefusal;
use App\Support\Ids;
use App\Support\Portal\MembershipChoices;
use Illuminate\Http\Request;

/**
 * The reads of the Billing section of a person's page (PAY-32), once the person is read
 * ({@see PersonPageRecord}). The account comes with the first page of its saved methods, invoices and
 * payments included, and beside it a page of the person's recovery cases and a page of the orders to pay
 * their credit out, each only where the caller may list them. Each membership the account names as billed
 * is taken from the person's read where it carries it, since that holds the memberships that cover the
 * person, and read alone otherwise, as one the person pays for and is not covered by (a child's), only where
 * the caller may read memberships; the plan of a membership with free months left is read for its term.
 * Nothing is asked that the caller would be refused, and a caller the account is refused has nothing more
 * read. The recurring items are the page's one read of them, included with the person, which the Overview
 * draws too. It is bound for the request, and opening it forgets what an earlier opening asked.
 */
final class PayerBillingReader implements PooledReader
{
    /** The parts each press of a row redraws (public/assets/parts.js): what is billed, with the row's refusal, then the Balance card. */
    public const string BILLED = 'billedList personBalance';

    /** The parts Pay out credit and Create an invoice, in the Balance card's head, name: the Balance card, then what is billed. Each save leads on to the page of what it made. */
    public const string ACTS = 'personBalance billedList';

    /** The query's name of the recovery cases' cursor. */
    public const string CASES_CURSOR = 'casesCursor';

    /** The query's name of the cursor of the orders to pay credit out. */
    public const string PAYOUTS_CURSOR = 'payoutsCursor';

    /** The cursor of the page of recovery cases; null for the first. */
    private ?string $casesCursor = null;

    /** The cursor of the page of orders to pay credit out; null for the first. */
    private ?string $payoutsCursor = null;

    /** @var ?PendingCall<RecoveryCaseDetailList> A page of every case; null until asked, or where the caller may not list them. */
    private ?PendingCall $allCases = null;

    /** @var ?PendingCall<LedgerPayoutOrderList> A page of the orders to pay credit out; null until asked, or where the caller may not list them. */
    private ?PendingCall $payouts = null;

    /** Whether the first round was asked since the page opened. */
    private bool $asked = false;

    /** @var ?PendingCall<BillingAccountSummary> The account; null until asked. */
    private ?PendingCall $account = null;

    /** The extra items, as the person's read included them; null where the caller may not be given them. */
    private RecurringItemList|ShownRefusal|null $recurring = null;

    /** Whether the reads that wait on the account were asked. */
    private bool $afterAccount = false;

    /** @var array<string, Membership|PendingCall<Membership>|null> Each membership billed, by its id: as the person's read carries it, or its read alone; null where the caller may not read memberships. */
    private array $memberships = [];

    /** @var array<string, PendingCall<Plan>> The plan of each membership with free months left, by the membership's id. */
    private array $plans = [];

    /**
     * @param  PersonPageRecord  $record  The person, read in the page's first round.
     * @param  CurrentPerson  $access  What the caller may do.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  RefusalsForPeople  $refusals  A refusal of a list as a person reads it.
     */
    public function __construct(
        private readonly PersonPageRecord $record,
        private readonly CurrentPerson $access,
        private readonly ApiPool $pool,
        private readonly RefusalsForPeople $refusals,
    ) {}

    /**
     * The form of a membership's row, as its refusal names it.
     *
     * @param  string  $membershipId  The membership's id.
     */
    public static function formFor(string $membershipId): string
    {
        return 'renewal'.$membershipId;
    }

    /**
     * Where a press made on a page opened from the Billing section of a person's page goes back to: that
     * section's tab, where the way back is the person's page, which an address of a list carries with no
     * fragment; the way back as given otherwise.
     *
     * @param  Steps  $steps  The page's way back, as its list or the page it was opened from gives it.
     */
    public static function toBilling(Steps $steps): Steps
    {
        $path = parse_url($steps->back, PHP_URL_PATH);
        if (! is_string($path) || preg_match('#^/admin/people/'.Ids::PATTERN.'$#', $path) !== 1 || str_contains($steps->back, '#')) {
            return $steps;
        }

        return new Steps($steps->back.'#'.PersonSections::BILLING, $steps->previous, $steps->previousName, $steps->next, $steps->nextName, $steps->place, $steps->inList, $steps->fromList, $steps->backTo);
    }

    /**
     * Take the cursors the page's address carries, and forget what was asked before.
     *
     * @param  Request  $request  The page's request, with the cursor of the recovery cases and of the orders to pay credit out.
     */
    public function open(Request $request): void
    {
        $this->casesCursor = FormInput::query($request, self::CASES_CURSOR);
        $this->payoutsCursor = FormInput::query($request, self::PAYOUTS_CURSOR);
        $this->asked = $this->afterAccount = false;
        $this->account = $this->allCases = $this->payouts = $this->recurring = null;
        $this->memberships = [];
        $this->plans = [];
    }

    /**
     * Ask, once, for the account with the first pages of its lists; for a page of every case of a failed
     * payment where the caller may list them; and for a page of the orders to pay credit out where the caller
     * may list them; where the person was read.
     */
    #[\Override]
    public function ask(): void
    {
        $person = $this->record->person();
        if ($this->asked || ! $person instanceof Person) {
            return;
        }
        $this->asked = true;
        $this->account = $this->pool->readAccount($person->id, implode(',', array_map(static fn (AccountInclude $include): string => $include->value, AccountInclude::cases())));
        $relationships = Relationships::toPerson($person, $this->access);
        if ($this->access->mayCallAs('listPersonRecoveryCases', $relationships)) {
            $this->allCases = $this->pool->listPersonRecoveryCases($person->id, $this->casesCursor, returnTotalSize: true);
        }
        if ($this->access->mayCallAs('listPersonCreditPayoutOrders', $relationships)) {
            $this->payouts = $this->pool->listPersonCreditPayoutOrders($person->id, $this->payoutsCursor, returnTotalSize: true);
        }
    }

    /**
     * The account as the API answers it, or its refusal; null where the person was not read.
     */
    public function account(): BillingAccountSummary|Refusal|null
    {
        $this->ask();

        return $this->account?->answer();
    }

    /**
     * Once the account is given, take each membership the account names among the things billed, where the
     * caller may read memberships: from the person's read where it carries it, otherwise asked alone; and
     * ask for the plan of each taken from the read that has free months left. The page asks nothing it
     * would be refused, and shows no hold reasons to anyone else. Where the account was not given, nothing
     * is asked. It sends nothing.
     *
     * @param  RecurringItemList|ShownRefusal|null  $recurring  The extra items as the person's read included them, which the Overview draws too; null where the caller may not be given them.
     */
    public function askAfterAccount(RecurringItemList|ShownRefusal|null $recurring): void
    {
        $account = $this->account();
        $person = $this->record->person();
        if (! $account instanceof BillingAccountSummary || ! $person instanceof Person || $this->afterAccount) {
            return;
        }
        $this->afterAccount = true;
        $this->recurring = $recurring;
        $mayRead = $this->access->mayCall('readMembership');
        $held = [];
        foreach ($person->memberships ?? [] as $membership) {
            $held[$membership->id] = $membership;
        }
        foreach ($account->included?->things->items ?? [] as $thing) {
            if ($thing->type !== InvoiceLineType::MembershipTerm || array_key_exists($thing->forId, $this->memberships)) {
                continue;
            }
            $membership = $mayRead ? ($held[$thing->forId] ?? $this->pool->readMembership($thing->forId)) : null;
            $this->memberships[$thing->forId] = $membership;
            if ($membership instanceof Membership && $membership->freeMonthsLeft > 0) {
                $this->plans[$thing->forId] = $this->pool->readPlan($membership->plan->id);
            }
        }
    }

    /**
     * Ask, once, for the plan of each membership read alone that has free months left. It sends nothing.
     */
    public function askPlans(): void
    {
        foreach ($this->memberships as $membershipId => $asked) {
            $membership = $asked instanceof PendingCall ? $asked->answer() : null;
            if ($membership instanceof Membership && $membership->freeMonthsLeft > 0 && ! isset($this->plans[$membershipId])) {
                $this->plans[$membershipId] = $this->pool->readPlan($membership->plan->id);
            }
        }
    }

    /**
     * What the section draws from these reads, by the names its view takes, once the account was given.
     *
     * @return array{holds: array<string, ?list<RenewalHoldReason|string>>, tags: array<string, ?string>, freeMonths: array<string, int>, firstTerms: array<string, string>, terms: array<string, PlanTerm|string|null>, things: list<mixed>, moreThings: bool, thingsRefused: ShownRefusal|string|null, method: mixed, methodsRefused: ShownRefusal|string|null, recurring: list<mixed>, moreRecurring: bool, recurringRefused: ShownRefusal|string|null, invoices: list<mixed>, moreInvoices: bool, invoicesRefused: ShownRefusal|string|null, payments: list<mixed>, morePayments: bool, paymentsRefused: ShownRefusal|string|null, recoveryCases: RecoveryCaseDetailList|ShownRefusal|string|null, casesCursor: ?string, payoutOrders: LedgerPayoutOrderList|ShownRefusal|string|null, payoutsCursor: ?string, inCredit: bool}
     */
    public function shown(): array
    {
        $holds = [];
        $tags = [];
        $freeMonths = [];
        $firstTerms = [];
        $terms = [];
        foreach ($this->memberships as $membershipId => $asked) {
            $membership = $asked instanceof PendingCall ? $asked->answer() : $asked;
            $read = $membership instanceof Membership ? $membership : null;
            $holds[$membershipId] = $read?->renewalHoldReasons;
            $tags[$membershipId] = $read?->etag;
            if ($read !== null) {
                $freeMonths[$membershipId] = $read->freeMonthsLeft;
                if (MembershipChoices::firstTermWaits($read)) {
                    $firstTerms[$membershipId] = MembershipWords::paidThrough($read);
                }
            }
            if (isset($this->plans[$membershipId])) {
                $plan = $this->plans[$membershipId]->answer();
                $terms[$membershipId] = $plan instanceof Refusal ? null : $plan->term;
            }
        }
        $account = $this->account();
        if (! $account instanceof BillingAccountSummary) {
            throw new \LogicException('The section is drawn once the account is given.');
        }
        $things = $this->included($account, AccountInclude::Things, $account->included?->things, 'things billed');
        $methods = $this->included($account, AccountInclude::PaymentMethods, $account->included?->paymentMethods, 'saved card');
        $invoices = $this->included($account, AccountInclude::Invoices, $account->included?->invoices, 'invoices');
        $payments = $this->included($account, AccountInclude::Payments, $account->included?->payments, 'payments');
        $recurring = $this->recurring ?? 'You can\'t see their recurring items.';

        return [
            'holds' => $holds,
            'tags' => $tags,
            'freeMonths' => $freeMonths,
            'firstTerms' => $firstTerms,
            'terms' => $terms,
            'things' => $things instanceof BillingThingList ? $things->items : [],
            'moreThings' => $things instanceof BillingThingList && $things->nextCursor !== null,
            'thingsRefused' => $things instanceof BillingThingList ? null : $things,
            'method' => $methods instanceof PaymentsSavedMethodList ? ($methods->items[0] ?? null) : null,
            'methodsRefused' => $methods instanceof PaymentsSavedMethodList ? null : $methods,
            'recurring' => $recurring instanceof RecurringItemList ? $recurring->items : [],
            'moreRecurring' => $recurring instanceof RecurringItemList && $recurring->nextCursor !== null,
            'recurringRefused' => $recurring instanceof RecurringItemList ? null : $recurring,
            'invoices' => $invoices instanceof LedgerInvoiceList ? $invoices->items : [],
            'moreInvoices' => $invoices instanceof LedgerInvoiceList && $invoices->nextCursor !== null,
            'invoicesRefused' => $invoices instanceof LedgerInvoiceList ? null : $invoices,
            'payments' => $payments instanceof LedgerPaymentList ? $payments->items : [],
            'morePayments' => $payments instanceof LedgerPaymentList && $payments->nextCursor !== null,
            'paymentsRefused' => $payments instanceof LedgerPaymentList ? null : $payments,
            'recoveryCases' => $this->paged($this->allCases?->answer(), 'listPersonRecoveryCases', 'recovery cases'),
            'casesCursor' => $this->casesCursor,
            'payoutOrders' => $this->paged($this->payouts?->answer(), 'listPersonCreditPayoutOrders', 'credit paid out'),
            'payoutsCursor' => $this->payoutsCursor,
            'inCredit' => $account->inCredit->amount > 0,
        ];
    }

    /**
     * A page of a list a card of the section pages through: as answered; null where the caller may not list
     * it, which the card says in the kit's sentence; otherwise what {@see self::listed()} draws for its refusal.
     *
     * @template T of object
     *
     * @param  T|Refusal|null  $answer  The page as the API answered it; null where it is not asked.
     * @param  string  $operation  The operation that was called, for the log.
     * @param  string  $what  What the list holds, as the sentence names it: "recovery cases".
     * @return T|ShownRefusal|string|null
     */
    private function paged(?object $answer, string $operation, string $what): object|string|null
    {
        return $answer instanceof Refusal ? $this->listed($answer, $operation, $what) : $answer;
    }

    /**
     * One list of the account as its read included it: the first page; why it was not given, as a refusal
     * fit to show; or the sentence that the caller can't see it, where the read does not offer it to them.
     *
     * @template T of object
     *
     * @param  BillingAccountSummary  $account  The account as read.
     * @param  AccountInclude  $include  The include.
     * @param  T|null  $given  What the read gave of it.
     * @param  string  $what  What the list holds, as the sentence names it.
     * @return T|ShownRefusal|string
     */
    private function included(BillingAccountSummary $account, AccountInclude $include, ?object $given, string $what): object|string
    {
        if ($given !== null) {
            return $given;
        }
        $status = IncludeStatus::of($account->includable, $account->includeWaiting, $include);

        return $status === null ? 'You can\'t see their '.$what.'.' : $status->shown();
    }

    /**
     * What a card draws in place of a list the API refused: null for a list answered; the sentence that
     * the caller can't see it, for a list answered not found or refused at the records, since the person
     * is read, so only a caller who may not see their money is answered so; otherwise the server's refusal
     * as a person reads it.
     *
     * @param  object  $result  The list's answer, or its refusal.
     * @param  string  $operation  The operation that was called, for the log.
     * @param  string  $what  What the list holds, as the sentence names it: "invoices", "saved card".
     */
    private function listed(object $result, string $operation, string $what): ShownRefusal|string|null
    {
        if (! $result instanceof Refusal) {
            return null;
        }
        $shown = $this->refusals->forPerson($result, $operation);

        return in_array($shown->knownCode(), [RefusalCode::NotFound, RefusalCode::PermissionMissing], true) ? 'You can\'t see their '.$what.'.' : $shown;
    }
}
