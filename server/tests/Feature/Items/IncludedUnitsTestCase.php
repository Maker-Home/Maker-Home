<?php

declare(strict_types=1);

namespace Tests\Feature\Items;

use App\Contracts\Memberships\MembershipRepository;
use App\Enums\Items\IncludedUnitType;
use App\Enums\Memberships\MembershipWriter;
use App\Jobs\Items\CoverIncludedItems;
use App\Jobs\Items\SendRecurringItemNotice;
use App\Models\Items\Item;
use App\Models\Items\RecurringItem;
use App\Models\Items\RecurringItemPeriod;
use App\Models\Memberships\Membership;
use App\Models\Memberships\Plan;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Services\Items\Items;
use App\Services\Items\RecurringItemReader;
use App\Support\Items\IncludedUnitInput;
use App\Support\Items\ItemChange;
use App\Support\Items\ItemTaken;
use App\Support\Memberships\NewMembership;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;

/**
 * The base of the tests of units included with a plan (docs/design.md SVC-11): the holdings' base with the
 * clock stopped, an item that includes units with a plan, members and a family on that plan, a take, the
 * hourly job run as the scheduler runs it, and the notices it queued.
 */
abstract class IncludedUnitsTestCase extends RecurringItemsTestCase
{
    /** The day the clock first stood at, `Y-m-d`, which every day of the test is counted from. */
    private string $firstDay;

    /** The highest id of the job queue when the test started: the jobs above it are the test's own. */
    private int $jobsBefore;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        $this->firstDay = $this->fixture->day(0);
        $this->jobsBefore = (int) DB::table('jobs')->max('id');
    }

    /**
     * An item with numbered units, offered by the year, that includes some of them with a plan.
     *
     * @param  Plan  $plan  The plan.
     * @param  int  $included  How many it includes.
     * @param  int  $units  How many units it has.
     */
    protected function including(Plan $plan, int $included, int $units = 6): Item
    {
        $item = $this->items->item(yearly: 6000, monthly: 600);
        for ($made = 0; $made < $units; $made++) {
            $this->items->unit($item);
        }
        $this->setIncluded($item, [$plan->public_id => $included]);

        return $item;
    }

    /**
     * Set an item's included units whole, through the items part.
     *
     * @param  Item  $item  The item.
     * @param  array<string, int>  $rows  The units, by the public id of the plan that includes them.
     */
    protected function setIncluded(Item $item, array $rows): void
    {
        $inputs = [];
        foreach ($rows as $planId => $units) {
            $inputs[] = new IncludedUnitInput(IncludedUnitType::Plan, $planId, $units);
        }
        $changed = $this->app->make(Items::class)->change($item, new ItemChange(includedUnits: $inputs));
        $this->assertNotInstanceOf(Refusal::class, $changed);
    }

    /**
     * A member in good standing on a plan, paid from ten days ago to twenty days on, with a saved method.
     *
     * @param  Plan  $plan  The plan.
     * @return array{0: Person, 1: Membership}
     */
    protected function onPlan(Plan $plan): array
    {
        $person = $this->people->withSignIn();
        $membership = $this->fixture->inGoodStanding($plan, $person);
        $this->savedFake($person, $this->plugin);

        return [$person, $membership];
    }

    /**
     * A household of a payer, an adult and a minor on a plan, paid from ten days ago to twenty days on, the
     * payer with a saved method.
     *
     * @param  Plan  $plan  The plan, for several people.
     * @return array{membership: Membership, household: Household, payer: Person, adult: Person}
     */
    protected function family(Plan $plan): array
    {
        $household = $this->people->household();
        $memberships = $this->app->make(MembershipRepository::class);
        $membership = $memberships->create(new NewMembership($household['payer'], $plan, household: $household['household']));
        $this->assertInstanceOf(Membership::class, $membership);
        $this->paidAgain($membership, 20);
        $this->savedFake($household['payer'], $this->plugin);

        return ['membership' => $membership, 'household' => $household['household'], 'payer' => $household['payer'], 'adult' => $household['adult']];
    }

    /**
     * Record a membership paid on to a day, from the day after its last paid day, or from ten days ago.
     *
     * @param  Membership  $membership  The membership.
     * @param  int  $through  Its new last paid day, in days from the day the clock first stood at.
     * @param  ?int  $from  Its first day, in days from then; ten days ago when null for a first span.
     */
    protected function paidAgain(Membership $membership, int $through, ?int $from = null): void
    {
        $period = $this->app->make(MembershipRepository::class)->recordPeriod($membership, $this->dayOf($from ?? -10), $this->dayOf($through), MembershipWriter::Payment);
        $this->assertNotInstanceOf(Refusal::class, $period);
    }

    /**
     * A person's own take of an item by the year.
     *
     * @param  Person  $holder  Who takes it.
     * @param  Item  $item  The item.
     */
    protected function take(Person $holder, Item $item): ItemTaken
    {
        return $this->holdings->taken($holder, $this->yearly($item));
    }

    /**
     * A holding's spans, the oldest first.
     *
     * @param  RecurringItem  $holding  The holding.
     * @return list<RecurringItemPeriod>
     */
    protected function periodsOf(RecurringItem $holding): array
    {
        return array_values($this->stored(RecurringItemPeriod::class)->where('recurring_item_id', $holding->id)->orderBy('starts_on')->orderBy('id')->get()->all());
    }

    /**
     * A holding's last paid day.
     *
     * @param  RecurringItem  $holding  The holding.
     */
    protected function paidThroughOf(RecurringItem $holding): ?string
    {
        return $this->app->make(RecurringItemReader::class)->view($holding)->details->paidThrough;
    }

    /**
     * Move the clock to a day counted from the day it first stood at, at noon.
     *
     * @param  int  $days  How many days on.
     */
    protected function onDay(int $days): void
    {
        $this->travelTo(CarbonImmutable::parse($this->dayOf($days))->setTime(12, 0));
    }

    /**
     * A day counted from the day the clock first stood at, `Y-m-d`.
     *
     * @param  int  $days  How many days on; a negative count goes back.
     */
    protected function dayOf(int $days): string
    {
        return CarbonImmutable::parse($this->firstDay)->addDays($days)->format('Y-m-d');
    }

    /**
     * Run the hourly job, as the scheduler does.
     */
    protected function cover(): void
    {
        $this->actors->actingAs(FakeActorContext::job('scheduledJob:coverIncludedItems'), fn (): mixed => $this->app->call([new CoverIncludedItems, 'handle']));
    }

    /**
     * Remove the jobs this test has queued so far, so that what it looks for next is only what is queued
     * after this. The jobs other tests left are not the test's and stay.
     */
    protected function forgetQueuedJobs(): void
    {
        DB::table('jobs')->where('id', '>', $this->jobsBefore)->delete();
    }

    /**
     * The notices queued about one holding, by key, in the order they were pushed.
     *
     * @param  string  $holdingId  The holding's public id.
     * @return list<string>
     */
    protected function queued(string $holdingId): array
    {
        $keys = [];
        foreach (DB::table('jobs')->orderBy('id')->get() as $job) {
            $command = json_decode((string) $job->payload, true, 512, JSON_THROW_ON_ERROR)['data']['command'] ?? '';
            $sent = is_string($command) ? unserialize($command, ['allowed_classes' => [SendRecurringItemNotice::class]]) : null;
            if ($sent instanceof SendRecurringItemNotice && $sent->holdingId === $holdingId) {
                $keys[] = $sent->notice;
            }
        }

        return $keys;
    }
}
