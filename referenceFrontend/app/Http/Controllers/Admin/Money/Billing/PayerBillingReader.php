<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Billing;

use App\ApiClient\AccountInclude;
use App\ApiClient\ApiPool;
use App\ApiClient\BillingAccountSummary;
use App\ApiClient\InvoiceLineType;
use App\ApiClient\LedgerInvoiceList;
use App\ApiClient\LedgerPaymentList;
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
use App\Http\Controllers\Portal\Payments\ShowPayments;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Services\Portal\PaymentProblems;
use App\Support\Admin\IncludeStatus;
use App\Support\Admin\MembershipWords;
use App\Support\Admin\Relationships;
use App\Support\Api\ShownRefusal;
use App\Support\Portal\MembershipChoices;

/**
 * The reads of the Billing section of a person's page (App\Http\Controllers\Admin\People\ShowPerson), once
 * the person is read ({@see PersonPageRecord}). First, together, the account (`readAccount`) with the first
 * page of its saved methods, invoices and payments included, and the open cases where the caller may list
 * them. Then, once the account is given and only then, each membership billed to the person, which the
 * account names, where the caller may read memberships: taken from the person's read where it carries it,
 * since it holds the memberships that cover the person, and read alone otherwise, as one the person pays for
 * and is not covered by (a child's); with the plan of a membership taken from the read that has free months
 * left ({@see self::askAfterAccount()}). Then the plan of each membership read alone that has free months
 * left ({@see self::askPlans()}). A caller the account is refused, or whose read of it fails, has nothing
 * more read. The recurring items are the page's one read of them, included with the person, which the
 * Overview draws too.
 *
 * It is bound for the request, and opening it forgets what an earlier opening asked.
 */
final class PayerBillingReader implements PooledReader
{
    /** The parts each press of a row redraws (public/assets/parts.js): what is billed, with the row's refusal, then the summary in the person page's At a glance column. */
    public const string BILLED = 'billedList personSummary';

    /** Whether the first round was asked since the page opened. */
    private bool $asked = false;

    /** @var ?PendingCall<BillingAccountSummary> The account; null where it was not asked. */
    private ?PendingCall $account = null;

    /** @var ?PendingCall<RecoveryCaseDetailList> The open cases; null where they were not asked. */
    private ?PendingCall $cases = null;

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
     * Forget what was asked before.
     */
    public function open(): void
    {
        $this->asked = $this->afterAccount = false;
        $this->account = $this->cases = $this->recurring = null;
        $this->memberships = [];
        $this->plans = [];
    }

    /**
     * Ask, once, for the account with the first pages of its lists, and for the open cases where the
     * caller may list them, where the person was read.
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
        if ($this->access->mayCallAs('listPersonRecoveryCases', Relationships::toPerson($person, $this->access))) {
            $this->cases = $this->pool->listPersonRecoveryCases($person->id, limit: ShowPayments::LIST_LIMIT, standing: PaymentProblems::standings());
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
        foreach ($account->things as $thing) {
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
     * @return array{holds: array<string, ?list<RenewalHoldReason|string>>, tags: array<string, ?string>, freeMonths: array<string, int>, firstTerms: array<string, string>, terms: array<string, PlanTerm|string|null>, method: mixed, methodsRefused: ShownRefusal|string|null, recurring: list<mixed>, moreRecurring: bool, recurringRefused: ShownRefusal|string|null, invoices: list<mixed>, moreInvoices: bool, invoicesRefused: ShownRefusal|string|null, payments: list<mixed>, morePayments: bool, paymentsRefused: ShownRefusal|string|null, cases: list<mixed>, casesRefused: ShownRefusal|string|null}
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
        $methods = $this->included($account, AccountInclude::PaymentMethods, $account->included?->paymentMethods, 'saved card');
        $invoices = $this->included($account, AccountInclude::Invoices, $account->included?->invoices, 'invoices');
        $payments = $this->included($account, AccountInclude::Payments, $account->included?->payments, 'payments');
        $recurring = $this->recurring ?? 'You can\'t see their recurring items.';
        $cases = $this->cases?->answer();

        return [
            'holds' => $holds,
            'tags' => $tags,
            'freeMonths' => $freeMonths,
            'firstTerms' => $firstTerms,
            'terms' => $terms,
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
            'cases' => $cases instanceof RecoveryCaseDetailList ? $cases->items : [],
            'casesRefused' => $cases === null ? 'You can\'t see their failed payments.' : $this->listed($cases, 'listPersonRecoveryCases', 'failed payments'),
        ];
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
     * What a card draws in place of a list the API refused: null where it was answered; the sentence that
     * the caller can't see it, where it was answered not found or refused at the records, since the person
     * was read, so only a caller who may not see their money is answered so; otherwise the server's refusal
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
