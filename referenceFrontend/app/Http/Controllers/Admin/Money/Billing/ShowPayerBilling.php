<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Billing;

use App\ApiClient\ApiClient;
use App\ApiClient\InvoiceLineType;
use App\ApiClient\PermissionKey;
use App\ApiClient\PlanTerm;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RenewalHoldReason;
use App\Http\Controllers\Admin\People\PersonSignIns;
use App\Http\Controllers\Portal\Payments\ShowPayments;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Services\Portal\PaymentProblems;
use App\Services\Portal\PortalRecurring;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/people/{personId}/billing`: one payer's billing whole, as the member's own Billing page shows
 * it (docs/design.md PAY-32, PAY-6, PAY-33, ADM-2, MIG-27, R636). The summary, from `readAccount`: their
 * billing day, the next charge with each of its lines, what is owed now, what of it is overdue and their
 * credit. Their saved card, the first of `listPersonPaymentMethods`, with the hints the payment company gave
 * and whether it runs out before the next renewal. Each thing billed to them, with its term, the last day
 * paid for, the next day it falls due, and whether it is invoiced and paid by hand or charged to the saved
 * method. Their recurring items, ended ones included (`listPersonRecurringItems`), their invoices
 * (`listPersonInvoices`) and their payments (`listPersonPayments`), each the newest page the member's page
 * reads, and their failed payments still open (`listPersonRecoveryCases`, kept to the open standings as the
 * portal's banner reads them), drawn only where one is open; each row a link to its record's admin page.
 * Where the recurring items, the invoices or the payments have more than that page, the card says so: the
 * invoices and the payments with a link to the admin's list of them for this person, drawn disabled for a
 * caller who may not list them, and the recurring items, which have no such list, in one line. Every figure is the server's. A list the API refuses is drawn in its card's place in the server's words,
 * and one answered not found, which the person's own read rules out as anyone but a caller who may not see
 * it, says that the caller can't see it ({@see self::listed()}); the rest of the tab stands. A membership offers Bill by invoice, one press, or Charge the saved
 * method, behind an "are you sure", and one whose renewal is on hold because its last term was refunded or
 * voided says so and offers Resume renewal, which asks a reauthentication; each is drawn disabled for a
 * person who may not run billing. A membership with free months left says how many, leading to its page,
 * where they are given and taken back, and what they do on its plan's term, read from the plan: each covers
 * one renewal, or each moves the renewal a month later, to the day the server says it renews (PAY-73).
 * It makes seven calls, the person, the account, the saved methods, the recurring items, the invoices, the
 * payments and the open cases, each once, and one more for each membership among the things, to read why its
 * renewal is on hold and how many free months it has left, and its plan where it has any left; a membership the caller may not read is drawn without them. The cards it adds have no
 * press: replacing or removing a card is the member's.
 */
final readonly class ShowPayerBilling
{
    /** The parts each press of a row redraws (public/assets/parts.js): what is billed, with the row's refusal, then the summary. */
    public const string BILLED = 'billedList billingSummary';

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  RefusalsForPeople  $refusals  A refusal of a list as a person reads it.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private AdminAnswers $pages,
        private RefusalsForPeople $refusals,
        private Factory $views,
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
     * The page.
     *
     * @param  string  $personId  The payer's id, from the path.
     */
    public function __invoke(string $personId): Response
    {
        $person = $this->api->readPerson($personId);
        if ($person instanceof Refusal) {
            return $this->pages->refusedPage($person, 'readPerson', 'Billing');
        }
        $account = $this->api->readAccount($personId);
        if ($account instanceof Refusal) {
            return $this->pages->refusedPage($account, 'readAccount', 'Billing');
        }
        /** @var array<string, ?list<RenewalHoldReason|string>> $holds */
        $holds = [];
        /** @var array<string, ?string> $tags The version tag of each membership as read, which its row's presses send back. */
        $tags = [];
        /** @var array<string, int> $freeMonths The free months each membership read has left, by its id. */
        $freeMonths = [];
        /** @var array<string, PlanTerm|string|null> $terms The plan's term of each membership with free months left, by its id; null where the plan could not be read. */
        $terms = [];
        // A membership is read only by someone who may read memberships: the page asks for nothing it
        // would be refused, and shows no hold reasons to anyone else, as before. Its row's presses then carry
        // no tag, and the server asks none of a caller not given the membership.
        $mayReadMemberships = $this->access->holds(PermissionKey::MembersMembershipView);
        foreach ($account->things as $thing) {
            if ($thing->type === InvoiceLineType::MembershipTerm && ! array_key_exists($thing->forId, $holds)) {
                $membership = $mayReadMemberships ? $this->api->readMembership($thing->forId) : null;
                $holds[$thing->forId] = $membership === null || $membership instanceof Refusal ? null : $membership->renewalHoldReasons;
                $tags[$thing->forId] = $membership === null || $membership instanceof Refusal ? null : $membership->etag;
                if ($membership !== null && ! $membership instanceof Refusal) {
                    $freeMonths[$thing->forId] = $membership->freeMonthsLeft;
                    if ($membership->freeMonthsLeft > 0) {
                        $plan = $this->api->readPlan($membership->plan->id);
                        $terms[$thing->forId] = $plan instanceof Refusal ? null : $plan->term;
                    }
                }
            }
        }
        $methods = $this->api->listPersonPaymentMethods($personId);
        $recurring = $this->api->listPersonRecurringItems($personId, null, PortalRecurring::LIST_LIMIT);
        $invoices = $this->api->listPersonInvoices($personId, null, ShowPayments::LIST_LIMIT);
        $payments = $this->api->listPersonPayments($personId, null, ShowPayments::LIST_LIMIT);
        $cases = $this->api->listPersonRecoveryCases($personId, null, ShowPayments::LIST_LIMIT, PaymentProblems::standings());

        return new Response($this->views->make('admin.money.billing.payer', [
            'person' => $person,
            'account' => $account,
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
            'mayListInvoices' => $this->access->holds(PermissionKey::MoneyInvoiceList),
            'invoicesRefused' => $this->listed($invoices, 'listPersonInvoices', 'invoices'),
            'payments' => $payments instanceof Refusal ? [] : $payments->items,
            'morePayments' => ! $payments instanceof Refusal && $payments->nextCursor !== null,
            'mayListPayments' => $this->access->holds(PermissionKey::MoneyPaymentList),
            'paymentsRefused' => $this->listed($payments, 'listPersonPayments', 'payments'),
            'cases' => $cases instanceof Refusal ? [] : $cases->items,
            'casesRefused' => $this->listed($cases, 'listPersonRecoveryCases', 'failed payments'),
            'mayRun' => $this->access->holds(PermissionKey::MoneyBillingRun),
            'currentPerson' => $this->access,
            'maySuspend' => $this->access->holds(PermissionKey::MembersPersonSuspend),
            'mayResetSecondFactor' => $this->access->holds(PermissionKey::MembersSecondFactorReset),
            'signInsRevocable' => PersonSignIns::revocableBy($this->access, $person->id),
            'mayMerge' => $this->access->holds(PermissionKey::MembersPersonList) && ($this->access->holds(PermissionKey::MembersPersonMerge) || $this->access->holds(PermissionKey::MembersPersonMergeWithSignIn)),
        ])->render());
    }

    /**
     * What a card draws in place of a list the API refused: null where it was answered; the sentence that
     * the caller can't see it, where it was answered not found, since the person was read, so only a caller
     * who may not see their money is answered so; otherwise the server's refusal as a person reads it.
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

        return $shown->code === RefusalCode::NotFound->value ? 'You can\'t see their '.$what.'.' : $shown;
    }
}
