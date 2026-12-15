<?php

declare(strict_types=1);

namespace Tests\Feature\Items;

use App\Contracts\Notifications\Notifier;
use App\Enums\Catalogue\Permission;
use App\Enums\Memberships\PlanTerm;
use App\Jobs\Items\AnnounceItemMoments;
use App\Jobs\Notifications\SendDueSequenceSteps;
use App\Models\Items\RecurringItem;
use App\Models\Items\RecurringItemPeriod;
use App\Models\Notifications\Message;
use App\Models\People\Person;
use App\Services\Items\RecurringItemNotices;
use App\Services\Items\RecurringItems;
use App\Services\Memberships\MembershipDays;
use App\Services\Notifications\CatalogueNotifier;
use App\Services\Notifications\SequenceStepSends;
use App\Support\ActedBy;
use App\Support\Billing\BillingDay;
use App\Support\Billing\Term;
use App\Support\Memberships\MembershipDetails;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;
use Tests\Support\Notifications\RecordingTransport;
use Tests\Support\Notifications\TransportOutbox;

/**
 * The sequence that tells a holder to clear a unit, and the messages about one holding (docs/design.md SVC-15,
 * NTF-4, MSG-8): it starts once for one last paid day when a holding with a unit is found expired or ended,
 * anchored to the unit's clear-by day; its steps go at once, a week before that day and on it; a renewal or a
 * confirmation that the unit is empty stops it; a holding renewed and later to be cleared again is told again;
 * and the messages about a holding are listed newest first to whoever may read it, and to nobody else.
 */
final class UnitToClearSequenceTest extends RecurringItemsTestCase
{
    public function test_an_expired_and_an_ended_holding_each_start_the_sequence_once_anchored_to_the_clear_by_day(): void
    {
        $item = $this->items->item();
        $term = $this->items->term($item, PlanTerm::Yearly);
        $expired = $this->holdings->brought($this->people->withSignIn(), $term, $this->items->unit($item), -20);
        $ended = $this->holdings->brought($this->people->withSignIn(), $term, $this->items->unit($item), -10);
        DB::transaction(fn (): RecurringItem => $this->app->make(RecurringItems::class)->end($ended));

        $this->announce();
        $this->announce();

        $days = $this->app->make(MembershipDays::class);
        $today = $days->today();
        foreach ([[$expired, -20 + 14 + 1 + 30], [$ended, 30]] as [$holding, $clearIn]) {
            $claims = $this->claimsOf($holding);
            $this->assertCount(1, $claims, 'Started once for one last paid day.');
            $anchor = DB::table('notification_step_sends')->where('sequence_key', RecurringItemNotices::UNIT_TO_CLEAR)->where('subject_id', $claims[0])->where('step', 0)->value('anchor_at');
            $this->assertEquals($days->startOf(MembershipDetails::addDays($today, $clearIn)), CarbonImmutable::parse((string) $anchor));
        }
    }

    public function test_the_holder_is_told_at_once_a_week_before_the_day_and_on_it(): void
    {
        $holder = $this->people->withSignIn();
        $item = $this->items->item();
        $this->holdings->brought($holder, $this->items->term($item, PlanTerm::Yearly), $this->items->unit($item), -20);
        $clearBy = MembershipDetails::addDays($this->app->make(MembershipDays::class)->today(), 25);
        $this->realNotifier();

        $this->announce();
        $this->runSteps();
        $atOnce = $this->toldTo($holder);
        $this->travelTo(CarbonImmutable::parse(MembershipDetails::addDays($clearBy, -8).' 12:00:00'));
        $this->runSteps();
        $notYet = $this->toldTo($holder);
        $this->travelTo(CarbonImmutable::parse(MembershipDetails::addDays($clearBy, -7).' 12:00:00'));
        $this->runSteps();
        $weekBefore = $this->toldTo($holder);
        $this->travelTo(CarbonImmutable::parse($clearBy.' 12:00:00'));
        $this->runSteps();

        $this->assertSame([1, 1, 2, 3], [$atOnce, $notYet, $weekBefore, $this->toldTo($holder)]);
    }

    public function test_a_renewal_or_a_confirmation_stops_it_and_a_holding_to_be_cleared_again_is_told_again(): void
    {
        $item = $this->items->item();
        $term = $this->items->term($item, PlanTerm::Yearly);
        $renewer = $this->people->withSignIn();
        $renewed = $this->holdings->brought($renewer, $term, $this->items->unit($item), -20);
        $emptied = $this->items->unit($item);
        $confirmed = $this->holdings->brought($this->people->withSignIn(), $term, $emptied, -20);
        $today = $this->app->make(MembershipDays::class)->today();
        $this->realNotifier();
        $this->announce();
        $this->runSteps();
        $this->assertSame(1, $this->toldTo($renewer));

        // Paid again for its next whole term, from its billing day, as a renewal records it.
        $renewal = new Term(new BillingDay((string) $renewed->refresh()->counted_from), $term->recurringTerm(), MembershipDetails::addDays($today, -19));
        DB::transaction(static fn (): bool => (new RecurringItemPeriod(['recurring_item_id' => $renewed->id, 'starts_on' => $renewal->firstDay, 'ends_on' => $renewal->lastDay, 'invoice_line_id' => null]))->save());
        DB::transaction(fn (): object => $this->app->make(RecurringItems::class)->confirmEmpty($emptied, ActedBy::system(), null));
        $this->travelTo(CarbonImmutable::parse(MembershipDetails::addDays($today, 18).' 12:00:00'));
        $this->runSteps();

        $sends = $this->app->make(SequenceStepSends::class);
        $this->assertSame(['sent', 'stopped'], $sends->statesOf(RecurringItemNotices::UNIT_TO_CLEAR, $this->claimsOf($renewed)[0]), 'Paid again, it tells nothing more.');
        $this->assertSame(['sent', 'stopped'], $sends->statesOf(RecurringItemNotices::UNIT_TO_CLEAR, $this->claimsOf($confirmed)[0]), 'Confirmed empty, it tells nothing more.');
        $this->assertSame(1, $this->toldTo($renewer));

        $this->travelTo(CarbonImmutable::parse(MembershipDetails::addDays($renewal->lastDay, 16).' 12:00:00'));
        $this->announce();
        $this->runSteps();
        $this->assertCount(2, $this->claimsOf($renewed), 'Expired again, it is a new clearing.');
        $this->assertSame(2, $this->toldTo($renewer), 'And it is told again.');
    }

    public function test_the_messages_about_a_holding_are_listed_newest_first_to_whoever_may_read_it(): void
    {
        $item = $this->items->item();
        $term = $this->items->term($item, PlanTerm::Yearly);
        $holder = $this->people->withSignIn();
        $holding = $this->holdings->brought($holder, $term, $this->items->unit($item), -20);
        $other = $this->people->withSignIn();
        $this->holdings->brought($other, $term, $this->items->unit($item), -20);
        $this->realNotifier();
        $this->announce();
        $this->runSteps();
        $this->travel(1)->minutes();
        $this->assertTrue($this->app->make(RecurringItemNotices::class)->send(RecurringItemNotices::EXPIRED, $holding->public_id));
        [, $admin] = $this->signedIn([Permission::MembersRecurringItemView, Permission::MessagesMessageView]);
        [, $noHoldings] = $this->signedIn([Permission::MessagesMessageView]);
        [, $asOther] = $this->signedIn(person: $other);

        $items = (array) $this->callOperation('GET', '/api/v1/recurringItems/'.$holding->public_id.'/messages', headers: $admin)->assertStatus(200)->json('items');

        $this->assertSame([RecurringItemNotices::EXPIRED, RecurringItemNotices::UNIT_TO_CLEAR], array_column($items, 'notificationKey'), 'Newest first, and none about another holding.');
        $this->callOperation('GET', '/api/v1/recurringItems/'.$holding->public_id.'/messages', headers: $noHoldings)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $unknown = $this->callOperation('GET', '/api/v1/recurringItems/'.$this->unknownId()->value.'/messages', headers: $asOther);
        $refused = $this->callOperation('GET', '/api/v1/recurringItems/'.$holding->public_id.'/messages', headers: $asOther);
        $this->assertSame([$unknown->getStatusCode(), $unknown->json('error.code')], [$refused->getStatusCode(), $refused->json('error.code')], 'Another person\'s holding is answered as an id of none.');
    }

    /**
     * Send through the real notifier, to a transport that records each message it carries.
     */
    private function realNotifier(): void
    {
        $this->swap(TransportOutbox::class, new TransportOutbox);
        $abilities = ['carriesEmail'];
        $name = $this->folders->place([...RecordingTransport::placedWith($abilities), 'abilities' => $abilities, 'settings' => [], 'webhook' => null, 'listensTo' => []]);
        $this->readFolders();
        $this->enable($name);
        $this->swap(Notifier::class, $this->app->make(CatalogueNotifier::class));
    }

    /**
     * How many messages to clear a unit went to a person by email.
     *
     * @param  Person  $holder  The person.
     */
    private function toldTo(Person $holder): int
    {
        return (new Message)->newQuery()->where('person_id', $holder->id)->where('notification_key', RecurringItemNotices::UNIT_TO_CLEAR)->where('channel', 'email')->count();
    }

    /**
     * The public ids of a holding's claims of a unit to be cleared, the oldest first.
     *
     * @param  RecurringItem  $holding  The holding.
     * @return list<string>
     */
    private function claimsOf(RecurringItem $holding): array
    {
        return array_values(array_map(strval(...), DB::table('item_announcements')->where('recurring_item_id', $holding->id)->where('moment', 'toClear')->orderBy('id')->pluck('public_id')->all()));
    }

    /**
     * Run the daily job, as the scheduler does.
     */
    private function announce(): void
    {
        $this->actors->actingAs(FakeActorContext::job('scheduledJob:announceItemMoments'), fn (): mixed => $this->app->call([new AnnounceItemMoments, 'handle']));
    }

    /**
     * Run the job that sends the steps that are due, as the schedule runs it.
     */
    private function runSteps(): void
    {
        $this->actors->actingAs(FakeActorContext::job(SendDueSequenceSteps::key()), fn (): mixed => $this->app->call([new SendDueSequenceSteps, 'handle']));
    }
}
