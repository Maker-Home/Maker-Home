<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Billing;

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
use App\Services\Portal\PortalRecurring;
use App\Support\Api\ShownRefusal;

/**
 * The reads of the Billing section of a person's page (App\Http\Controllers\Admin\People\ShowPerson), in three rounds once the person is read
 * ({@see PersonPageRecord}). First the account (`readAccount`), alone. Then, once the account is given and
 * only then, together, the saved methods, the recurring items, the invoices, the payments and the open
 * cases, with each membership billed to the person, which the account names, where the caller may read
 * memberships ({@see self::askAfterAccount()}): a caller the account is refused, or whose read of it
 * fails, has none of them read. Then the plan of each membership that has free months left
 * ({@see self::askPlans()}). The recurring items are the page's one read of them, where the Overview
 * asked it, and asked here only where it did not.
 *
 * It is bound for the request, and opening it forgets what an earlier opening asked.
 */
final class PayerBillingReader implements PooledReader
{
    /** The parts each press of a row redraws (public/assets/parts.js): what is billed, with the row's refusal, then the summary. */
    public const string BILLED = 'billedList billingSummary';

    /** Whether the first round was asked since the page opened. */
    private bool $asked = false;

    /** @var ?PendingCall<BillingAccountSummary> The account; null where it was not asked. */
    private ?PendingCall $account = null;

    /** @var array{methods: PendingCall<PaymentsSavedMethodList>, recurring: PendingCall<RecurringItemList>, invoices: PendingCall<LedgerInvoiceList>, payments: PendingCall<LedgerPaymentList>, cases: PendingCall<RecoveryCaseDetailList>}|null The lists; null where they were not asked. */
    private ?array $lists = null;

    /** @var array<string, ?PendingCall<Membership>> Each membership billed, by its id; null where the caller may not read memberships. */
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
        $this->asked = false;
        $this->account = null;
        $this->lists = null;
        $this->memberships = [];
        $this->plans = [];
    }

    /**
     * Ask, once, for the account, where the person was read.
     */
    #[\Override]
    public function ask(): void
    {
        $person = $this->record->person();
        if ($this->asked || ! $person instanceof Person) {
            return;
        }
        $this->asked = true;
        $this->account = $this->pool->readAccount($person->id);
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
     * Ask, once the account is given, for the five lists and for each membership the account names among
     * the things billed, where the caller may read memberships: the page asks nothing it would be refused,
     * and shows no hold reasons to anyone else. Where the account was not given, nothing is asked. It sends
     * nothing.
     *
     * @param  ?PendingCall<RecurringItemList>  $recurring  The page's read of the recurring items where another section asked it, which is not asked twice; null where none did.
     */
    public function askAfterAccount(?PendingCall $recurring = null): void
    {
        $account = $this->account();
        $person = $this->record->person();
        if (! $account instanceof BillingAccountSummary || ! $person instanceof Person || $this->lists !== null) {
            return;
        }
        $this->askLists($person->id, $recurring);
        $mayRead = $this->access->mayCall('readMembership');
        foreach ($account->things as $thing) {
            if ($thing->type === InvoiceLineType::MembershipTerm && ! array_key_exists($thing->forId, $this->memberships)) {
                $this->memberships[$thing->forId] = $mayRead ? $this->pool->readMembership($thing->forId) : null;
            }
        }
    }

    /**
     * Ask, once, for the plan of each membership read that has free months left. It sends nothing.
     */
    public function askPlans(): void
    {
        if ($this->plans !== []) {
            return;
        }
        foreach ($this->memberships as $membershipId => $asked) {
            $membership = $asked?->answer();
            if ($membership instanceof Membership && $membership->freeMonthsLeft > 0) {
                $this->plans[$membershipId] = $this->pool->readPlan($membership->plan->id);
            }
        }
    }

    /**
     * What the section draws from these reads, by the names its view takes, once the account was given.
     *
     * @return array{holds: array<string, ?list<RenewalHoldReason|string>>, tags: array<string, ?string>, freeMonths: array<string, int>, terms: array<string, PlanTerm|string|null>, method: mixed, methodsRefused: ShownRefusal|string|null, recurring: list<mixed>, moreRecurring: bool, recurringRefused: ShownRefusal|string|null, invoices: list<mixed>, moreInvoices: bool, invoicesRefused: ShownRefusal|string|null, payments: list<mixed>, morePayments: bool, paymentsRefused: ShownRefusal|string|null, cases: list<mixed>, casesRefused: ShownRefusal|string|null}
     */
    public function shown(): array
    {
        $holds = [];
        $tags = [];
        $freeMonths = [];
        $terms = [];
        foreach ($this->memberships as $membershipId => $asked) {
            $membership = $asked?->answer();
            $read = $membership instanceof Membership ? $membership : null;
            $holds[$membershipId] = $read?->renewalHoldReasons;
            $tags[$membershipId] = $read?->etag;
            if ($read !== null) {
                $freeMonths[$membershipId] = $read->freeMonthsLeft;
            }
            if (isset($this->plans[$membershipId])) {
                $plan = $this->plans[$membershipId]->answer();
                $terms[$membershipId] = $plan instanceof Refusal ? null : $plan->term;
            }
        }
        $lists = $this->lists ?? throw new \LogicException('The lists are asked for once the account is given.');
        $methods = $lists['methods']->answer();
        $recurring = $lists['recurring']->answer();
        $invoices = $lists['invoices']->answer();
        $payments = $lists['payments']->answer();
        $cases = $lists['cases']->answer();

        return [
            'holds' => $holds,
            'tags' => $tags,
            'freeMonths' => $freeMonths,
            'terms' => $terms,
            'method' => $methods instanceof Refusal ? null : ($methods->items[0] ?? null),
            'methodsRefused' => $this->listed($methods, 'listPersonPaymentMethods', 'saved card'),
            'recurring' => $recurring instanceof Refusal ? [] : $recurring->items,
            'moreRecurring' => ! $recurring instanceof Refusal && $recurring->nextCursor !== null,
            'recurringRefused' => $this->listed($recurring, 'listPersonRecurringItems', 'recurring items'),
            'invoices' => $invoices instanceof Refusal ? [] : $invoices->items,
            'moreInvoices' => ! $invoices instanceof Refusal && $invoices->nextCursor !== null,
            'invoicesRefused' => $this->listed($invoices, 'listPersonInvoices', 'invoices'),
            'payments' => $payments instanceof Refusal ? [] : $payments->items,
            'morePayments' => ! $payments instanceof Refusal && $payments->nextCursor !== null,
            'paymentsRefused' => $this->listed($payments, 'listPersonPayments', 'payments'),
            'cases' => $cases instanceof Refusal ? [] : $cases->items,
            'casesRefused' => $this->listed($cases, 'listPersonRecoveryCases', 'failed payments'),
        ];
    }

    /**
     * Add the five lists of the section to the request's pool.
     *
     * @param  string  $personId  The payer's id.
     * @param  ?PendingCall<RecurringItemList>  $recurring  The recurring items already asked; null where they were not.
     */
    private function askLists(string $personId, ?PendingCall $recurring): void
    {
        $this->lists = [
            'methods' => $this->pool->listPersonPaymentMethods($personId),
            'recurring' => $recurring ?? $this->pool->listPersonRecurringItems($personId, null, PortalRecurring::LIST_LIMIT),
            'invoices' => $this->pool->listPersonInvoices($personId, null, ShowPayments::LIST_LIMIT),
            'payments' => $this->pool->listPersonPayments($personId, null, ShowPayments::LIST_LIMIT),
            'cases' => $this->pool->listPersonRecoveryCases($personId, limit: ShowPayments::LIST_LIMIT, standing: PaymentProblems::standings()),
        ];
    }

    /**
     * What a card draws in place of a list the API refused: null where it was answered; the sentence that
     * the caller can't see it, where it was answered not found or refused at the records, since the person
     * was read, so only a caller who may not see their money is answered so; otherwise the server's refusal
     * as a person reads it.
     *
     * @param  object  $answer  The list's answer, or its refusal.
     * @param  string  $operation  The operation that was called, for the log.
     * @param  string  $what  What the list holds, as the sentence names it: "invoices", "saved card".
     */
    private function listed(object $answer, string $operation, string $what): ShownRefusal|string|null
    {
        if (! $answer instanceof Refusal) {
            return null;
        }
        $shown = $this->refusals->forPerson($answer, $operation);

        return in_array($shown->knownCode(), [RefusalCode::NotFound, RefusalCode::PermissionMissing], true) ? 'You can\'t see their '.$what.'.' : $shown;
    }
}
