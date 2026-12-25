<?php

declare(strict_types=1);

namespace Tests\Feature\Billing;

use App\Contracts\Memberships\MembershipRepository;
use App\Contracts\Recovery\RecoveryCaseRepository;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Enums\Memberships\PlanTerm;
use App\Enums\Payments\PaymentsChargeOrigin;
use App\Http\Requests\Billing\ListBillingRunsRequest;
use App\Http\Requests\Billing\ListUpcomingRenewalsRequest;
use App\Jobs\Billing\ChargeAccount;
use App\Models\Ledger\Invoice;
use App\Models\Memberships\Membership;
use App\Models\Memberships\Plan;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Services\Billing\BillingSchedule;
use App\Services\Billing\DueAccounts;
use App\Services\Billing\MembershipDueItems;
use App\Services\Billing\MembershipTermPaid;
use App\Services\Billing\RenewalCases;
use App\Services\Ledger\PaidLineHandlers;
use App\Services\Memberships\PlanService;
use App\Support\Billing\BillingRun;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\LineTerm;
use App\Support\Ledger\NewInvoice;
use App\Support\Ledger\PricedLine;
use App\Support\Memberships\Money;
use App\Support\Memberships\NewMembership;
use App\Support\Memberships\NewPlan;
use App\Support\Payments\ChargeFollowUps;
use App\Support\Refusal;
use App\Support\Stubs\DueItemSources;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Payments\PaymentsTestCase;
use Tests\Support\FakeActorContext;
use Tests\Support\Stubs\FakeRecoveryCaseRepository;
use Tests\Support\Stubs\SampleDueItemSource;

/**
 * The base of the billing schedule's tests, on the payments part's base, with a fake payment plugin, the price
 * quote's fake and the fake of the cases of failed payments.
 *
 * The ledger's base sets every part's handler of a paid line aside; this one puts the membership's back, the one
 * under test. The jobs that bill each account are worked here as the worker would, each as a job, and only those
 * of this test's payers.
 */
abstract class BillingTestCase extends PaymentsTestCase
{
    /** The hour of the day the tests bill at, after the setting's hour. */
    protected const int HOUR = 10;

    protected FakeRecoveryCaseRepository $cases;

    protected InstalledPlugin $plugin;

    /** @var list<string> The public ids of this test's payers, whose accounts' jobs it works. */
    private array $payers = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->make(PaidLineHandlers::class)->register(InvoiceLineType::MembershipTerm, fn (): MembershipTermPaid => $this->app->make(MembershipTermPaid::class));
        $this->app->make(ChargeFollowUps::class)->add(PaymentsChargeOrigin::Renewal, function (Charge $charge): void {
            $this->app->make(RenewalCases::class)->told($charge);
        });
        $this->cases = new FakeRecoveryCaseRepository;
        $this->swap(RecoveryCaseRepository::class, $this->cases);
        $this->plugin = $this->fakePlugin();
    }

    /**
     * Call an operation, forgetting the billing tag's form requests after it.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  ?array<string, mixed>  $body  The JSON body; null sends none.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    #[\Override]
    protected function callOperation(string $method, string $uri, ?array $body = null, array $headers = []): TestResponse
    {
        $response = parent::callOperation($method, $uri, $body, $headers);
        foreach ([ListUpcomingRenewalsRequest::class, ListBillingRunsRequest::class] as $formRequest) {
            $this->app->forgetInstance($formRequest);
        }

        return $response;
    }

    /**
     * Move the clock to a day at the hour the tests bill at, in the organization's time zone.
     *
     * @param  string  $day  The day, `Y-m-d`.
     */
    protected function onDay(string $day): void
    {
        $this->travelTo(CarbonImmutable::parse($day.' '.self::HOUR.':00:00', 'UTC'));
    }

    /**
     * Move the clock to the next 15th of a month, at the hour the tests bill at, and answer it: a day
     * every month has, so a term a month before it ends the day before it.
     */
    protected function billingToday(): string
    {
        $day = CarbonImmutable::now()->addDay();
        while ((int) $day->format('d') !== 15) {
            $day = $day->addDay();
        }
        $this->onDay($day->format('Y-m-d'));

        return $day->format('Y-m-d');
    }

    /**
     * The next day on or after a day that is the 31st of its month.
     *
     * @param  string  $from  The day, `Y-m-d`.
     */
    protected static function next31st(string $from): string
    {
        $day = CarbonImmutable::parse($from);
        while ((int) $day->format('d') !== 31) {
            $day = $day->addDay();
        }

        return $day->format('Y-m-d');
    }

    /**
     * A plan for one person.
     *
     * @param  PlanTerm  $term  Monthly or yearly.
     * @param  int  $price  Its price, in minor units.
     */
    protected function planOf(PlanTerm $term = PlanTerm::Monthly, int $price = 2500): Plan
    {
        $plan = $this->app->make(PlanService::class)->create(new NewPlan(
            name: 'Sample Plan '.$this->ids->next()->value,
            price: new Money($price, self::CURRENCY),
            term: $term,
            peopleCovered: 1,
            gracePeriodSeconds: 7 * Plan::SECONDS_A_DAY,
            needsApproval: false,
            publicCanBuy: true,
        ));
        $this->assertInstanceOf(Plan::class, $plan);

        return $plan;
    }

    /**
     * A payer, with a saved card at the fake company whose charges end as a word chooses, or none.
     *
     * @param  ?string  $word  How its charges end; null for no saved method.
     * @param  ?string  $name  Their name; a made-up one when null.
     */
    protected function payer(?string $word = 'succeeded', ?string $name = null): Person
    {
        $payer = $this->people->person(name: $name);
        if ($word !== null) {
            $this->savedFake($payer, $this->plugin, $word);
        }
        $this->payers[] = $payer->public_id;

        return $payer;
    }

    /**
     * A membership the payer holds, its first term paid here as a join would pay it: invoiced and paid
     * in full, so the membership's own handler records the span and begins the billing day.
     *
     * @param  Person  $payer  Who holds it and pays.
     * @param  Plan  $plan  The plan.
     * @param  string  $from  The first term's first day, `Y-m-d`.
     * @param  string  $through  Its last day, `Y-m-d`.
     */
    protected function paidMembership(Person $payer, Plan $plan, string $from, string $through): Membership
    {
        $membership = $this->app->make(MembershipRepository::class)->create(new NewMembership($payer, $plan));
        $this->assertInstanceOf(Membership::class, $membership);
        $this->firstTerm($payer, $membership, $from, $through, $plan->price_amount);

        return $membership;
    }

    /**
     * Invoice and pay a membership's term by hand, as a join does.
     *
     * @param  Person  $payer  The payer.
     * @param  Membership  $membership  The membership.
     * @param  string  $from  The first day, `Y-m-d`.
     * @param  string  $through  The last day, `Y-m-d`.
     * @param  int  $amount  The price, in minor units.
     */
    protected function firstTerm(Person $payer, Membership $membership, string $from, string $through, int $amount): Invoice
    {
        $invoice = $this->ledger()->raise(new NewInvoice($payer, LedgerInvoiceType::Joining, [
            new PricedLine(new DueItem(InvoiceLineType::MembershipTerm, $membership->public_id, 'First term', new Money($amount, self::CURRENCY), new LineTerm($from, $through))),
        ], $from));
        $this->assertInstanceOf(Invoice::class, $invoice);
        $this->ledgerRows->pay($invoice);

        return $invoice;
    }

    /**
     * Register the fake source of services, for a tote billed beside dues, in place of the holdings' own
     * source: the schedule is tested by itself here, the membership's source with it.
     */
    protected function totes(): SampleDueItemSource
    {
        $source = new SampleDueItemSource;
        $sources = new DueItemSources;
        $sources->add('memberships', [InvoiceLineType::MembershipTerm], fn (): MembershipDueItems => $this->app->make(MembershipDueItems::class));
        $sources->add('sampleTotes', [InvoiceLineType::ItemTerm], static fn (): SampleDueItemSource => $source);
        $this->swap(DueItemSources::class, $sources);
        $this->app->forgetInstance(BillingSchedule::class);

        return $source;
    }

    /**
     * Run the hour's job as the scheduler does, then work the jobs it pushed for this test's payers as the
     * worker would, then the charges they ordered. Jobs it pushed for any other test's payers are taken
     * off unworked.
     *
     * @return int How many of this test's accounts were billed.
     */
    protected function runHour(): int
    {
        $this->actors->actingAs(FakeActorContext::job('scheduledJob:billing.chargeDueAccounts'), fn (): int => $this->app->make(DueAccounts::class)->pushDue());
        $billed = 0;
        foreach (DB::table('jobs')->where('payload', 'like', '%ChargeAccount%')->orderBy('id')->get(['id', 'payload']) as $row) {
            $payload = json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR);
            $command = unserialize((string) ($payload['data']['command'] ?? ''), ['allowed_classes' => [ChargeAccount::class]]);
            DB::table('jobs')->where('id', $row->id)->delete();
            if ($command instanceof ChargeAccount && in_array($command->payerPersonId, $this->payers, true)) {
                $this->actors->actingAs(FakeActorContext::job('queuedJob:billing'), fn (): mixed => $this->app->call([$command, 'handle']));
                $billed++;
            }
        }
        $this->work();

        return $billed;
    }

    /**
     * Bill one payer for a day through the schedule, as the job does.
     *
     * @param  Person  $payer  The payer.
     * @param  string  $day  The day, `Y-m-d`.
     */
    protected function bill(Person $payer, string $day): BillingRun|Refusal
    {
        return $this->actors->actingAs(FakeActorContext::job('queuedJob:billing'), fn (): BillingRun|Refusal => $this->app->make(BillingSchedule::class)->run($payer, $day));
    }

    /**
     * The renewal invoices of a payer, the oldest first.
     *
     * @param  Person  $payer  The payer.
     * @return list<Invoice>
     */
    protected function renewals(Person $payer): array
    {
        return array_values($this->stored(Invoice::class)->where('payer_person_id', $payer->id)->where('type', LedgerInvoiceType::Renewal->value)->orderBy('id')->get()->all());
    }

    /**
     * Every renewal the list of renewals expected gives a caller for some days, read page by page to the last.
     *
     * @param  array<string, string>  $days  The days, as the list takes them: `from` and `until`, or `datePreset`.
     * @param  array<string, string>  $headers  The caller's headers.
     * @return list<array<string, mixed>>
     */
    protected function upcomingRenewals(array $days, array $headers): array
    {
        $items = [];
        $cursor = null;
        do {
            $page = $this->callOperation('GET', '/api/v1/upcomingRenewals?'.http_build_query([...$days, 'limit' => 200, 'cursor' => $cursor]), headers: $headers)->assertStatus(200);
            /** @var list<array<string, mixed>> $rows */
            $rows = (array) $page->json('items');
            $items = [...$items, ...$rows];
            $cursor = $page->json('nextCursor');
        } while (is_string($cursor));

        return $items;
    }
}
