<?php

declare(strict_types=1);

namespace Tests\Feature\Items;

use App\Contracts\SettingsReader;
use App\Enums\Catalogue\QueueKey;
use App\Enums\Memberships\PlanTerm;
use App\Models\Items\RecurringItem;
use App\Models\Items\RecurringItemPeriod;
use App\Services\Items\RecurringItems;
use App\Services\Memberships\MembershipDays;
use App\Support\Memberships\MembershipFacts;
use App\Support\Permissions\StartingRoles;
use App\Support\Queues\QueueDeclaration;
use App\Support\Queues\QueueDeclarations;
use App\Support\System\SystemSettings;
use Database\Fixtures\ItemFixture;
use Database\Fixtures\RecurringItemFixture;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Queues\QueuesTestCase;

/**
 * The queue of expired items (docs/design.md QUE-3, SVC-6, SVC-8): a holding with a unit that expired,
 * or ended as its member asked, is an item about its holder while its unit has not been found empty; it
 * leaves when the unit is found empty or the holding is paid for again; a holding in grace, one with no unit
 * and one whose unit was found empty are never items; the queue starts with the membership role; and an item
 * is given only to a caller who may see its holder's name and account (R106).
 */
final class ExpiredItemsQueueTest extends QueuesTestCase
{
    public function test_an_expired_or_ended_holding_with_its_unit_held_is_an_item_until_the_unit_is_found_empty(): void
    {
        $items = $this->app->make(ItemFixture::class);
        $holdings = $this->app->make(RecurringItemFixture::class);
        $item = $items->item(currency: $this->currency());
        $term = $items->term($item, PlanTerm::Yearly);
        $expiredUnit = $items->unit($item);
        $expired = $holdings->brought($this->people->person(), $term, $expiredUnit, -20);
        $ended = $holdings->brought($this->people->person(), $term, $items->unit($item), -5);
        DB::transaction(fn (): RecurringItem => $this->app->make(RecurringItems::class)->end($ended));
        $inGrace = $holdings->brought($this->people->person(), $term, $items->unit($item), -5);
        $plain = $items->item(numbered: false, currency: $this->currency());
        $noUnit = $holdings->brought($this->people->person(), $items->term($plain, PlanTerm::Yearly), null, -20);
        $queue = $this->queue();

        $queued = [];
        foreach ($queue->reader()->items() as $entry) {
            $queued[$entry->recordId->value] = $entry;
        }

        $this->assertArrayHasKey($expired->public_id, $queued);
        $this->assertArrayHasKey($ended->public_id, $queued, 'One ended as asked keeps its unit until it is found empty.');
        $this->assertArrayNotHasKey($inGrace->public_id, $queued);
        $this->assertArrayNotHasKey($noUnit->public_id, $queued);
        $this->assertSame('recurringItem', $queued[$expired->public_id]->type->value);
        $this->assertSame($expired->holder_person_id, $queued[$expired->public_id]->person?->id);
        $this->assertSame(count($queued), $queue->reader()->count());
        $this->assertNotNull($queue->reader()->find($expired->publicId()));
        $this->assertNull($queue->reader()->find($inGrace->publicId()));

        DB::transaction(fn (): object => $this->app->make(RecurringItems::class)->confirmEmpty($expiredUnit, null));

        $this->assertNull($queue->reader()->find($expired->publicId()), 'Found empty, it leaves the queue.');
        $this->assertNotNull($queue->reader()->find($ended->publicId()));
    }

    public function test_a_holding_paid_for_again_leaves_the_queue(): void
    {
        $items = $this->app->make(ItemFixture::class);
        $item = $items->item(currency: $this->currency());
        $holding = $this->app->make(RecurringItemFixture::class)->brought($this->people->person(), $items->term($item, PlanTerm::Yearly), $items->unit($item), -20);
        $queue = $this->queue();
        $this->assertNotNull($queue->reader()->find($holding->publicId()));

        $today = $this->app->make(MembershipDays::class)->today();
        DB::transaction(static fn (): bool => (new RecurringItemPeriod(['recurring_item_id' => $holding->id, 'starts_on' => MembershipFacts::addDays($today, -19), 'ends_on' => MembershipFacts::addDays($today, 300), 'invoice_line_id' => null]))->save());

        $this->assertNull($queue->reader()->find($holding->publicId()));
    }

    public function test_the_queue_starts_with_the_membership_role_and_gives_an_item_only_to_who_may_see_its_holder(): void
    {
        $items = $this->app->make(ItemFixture::class);
        $item = $items->item(currency: $this->currency());
        $holding = $this->app->make(RecurringItemFixture::class)->brought($this->people->person(), $items->term($item, PlanTerm::Yearly), $items->unit($item), -20);
        $manager = $this->manager();
        $worker = $this->worker();
        $noMembers = $this->signedIn();
        $this->giveQueue(QueueKey::ExpiredItems, [$worker['role'], $noMembers['role']], $manager['headers']);

        $queue = $this->queue();
        $this->assertSame(['Expired services', ['Membership']], [$queue->name, $queue->startingRoles]);
        $this->assertSame(['membership'], array_map(static fn (string $name): ?string => StartingRoles::keyOf($name), $queue->startingRoles));
        $seen = $this->itemsOf(QueueKey::ExpiredItems, $worker['headers']);
        $this->assertSame($holding->public_id, $seen[$holding->public_id]['record']['id'] ?? null);
        $this->assertSame(['type' => 'recurringItem', 'id' => $holding->public_id], $seen[$holding->public_id]['record']);
        $this->assertSame([], $this->itemsOf(QueueKey::ExpiredItems, $noMembers['headers']), 'Who may not see the holder is given no item about them.');
    }

    /**
     * The organization's currency, which every price is in.
     */
    private function currency(): string
    {
        return $this->app->make(SettingsReader::class)->text(SystemSettings::ORGANIZATION_CURRENCY);
    }

    /**
     * The queue of expired items, as declared.
     */
    private function queue(): QueueDeclaration
    {
        $queue = $this->app->make(QueueDeclarations::class)->find(QueueKey::ExpiredItems);
        $this->assertNotNull($queue);

        return $queue;
    }
}
