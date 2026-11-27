<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Billing;

use App\ApiClient\ApiPool;
use App\ApiClient\BillingAccountSummary;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\People\PersonPageRecord;
use App\Http\Controllers\Admin\People\PersonSignIns;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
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
 * and one answered not found or refused at the records, which the person's own read rules out as anyone but
 * a caller who may not see it, says that the caller can't see it ({@see PayerBillingReader::listed()}); the rest of the tab stands. A membership offers Bill by invoice, one press, or Charge the saved
 * method, behind an "are you sure", and one whose renewal is on hold because its last term was refunded or
 * voided says so and offers Resume renewal, which asks a reauthentication; each is drawn disabled for a
 * person who may not run billing. A membership with free months left says how many, leading to its page,
 * where they are given and taken back, and what they do on its plan's term, read from the plan: each covers
 * one renewal, or each moves the renewal a month later, to the day the server says it renews (PAY-73).
 * It makes seven calls, the person, the account, the saved methods, the recurring items, the invoices, the
 * payments and the open cases, each once, and one more for each membership among the things, to read why its
 * renewal is on hold and how many free months it has left, and its plan where it has any left; a membership the caller may not read is drawn without them. The cards it adds have no
 * press: replacing or removing a card is the member's.
 *
 * The tab asks for its reads at once where they do not depend on each other (docs/codingStandards.md,
 * Pages): the read of who is calling first, alone; then the person with the organization; then the
 * account; then, only once the account is given, the five lists with the memberships the account names;
 * then the plans of those with free months left ({@see PayerBillingReader}).
 */
final readonly class ShowPayerBilling
{
    /** The parts each press of a row redraws (public/assets/parts.js): what is billed, with the row's refusal, then the summary. */
    public const string BILLED = 'billedList billingSummary';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  PersonPageRecord  $record  The person, read in the tab's first round.
     * @param  PayerBillingReader  $reader  The tab's reads.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  OrganizationTime  $time  The organization, read with the person.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiPool $pool,
        private PersonPageRecord $record,
        private PayerBillingReader $reader,
        private CurrentPerson $access,
        private AdminAnswers $pages,
        private OrganizationTime $time,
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
        // Who is calling, alone and first: every read after it needs it.
        $this->access->token();
        $this->record->open($personId);
        $this->record->ask();
        $this->time->ask();
        $this->pool->send();
        $person = $this->record->person();
        if ($person instanceof Refusal) {
            return $this->pages->refusedPage($person, 'readPerson', 'Billing');
        }
        $this->reader->open();
        $this->reader->ask();
        $this->pool->send();
        $account = $this->reader->account();
        if (! $account instanceof BillingAccountSummary) {
            return $this->pages->refusedPage($account ?? throw new \LogicException('The account was not asked for.'), 'readAccount', 'Billing');
        }
        $this->reader->askAfterAccount();
        $this->pool->send();
        $this->reader->askPlans();
        $this->pool->send();

        return new Response($this->views->make('admin.money.billing.payer', [
            'person' => $person,
            'account' => $account,
            ...$this->reader->shown(),
            'currentPerson' => $this->access,
            'signInsRevocable' => PersonSignIns::revocableBy($this->access, $person->id),
        ])->render());
    }
}
