<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Contracts\SettingsReader;
use App\Enums\Catalogue\QueueKey;
use App\Enums\Memberships\PlanTerm;
use App\Models\Services\ServiceHolding;
use App\Models\Services\ServiceHoldingPeriod;
use App\Services\Memberships\MembershipDays;
use App\Services\Services\ServiceHoldings;
use App\Support\Memberships\MembershipFacts;
use App\Support\Permissions\StartingRoles;
use App\Support\Queues\QueueDeclaration;
use App\Support\Queues\QueueDeclarations;
use App\Support\System\SystemSettings;
use Database\Fixtures\ServiceFixture;
use Database\Fixtures\ServiceHoldingFixture;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Queues\QueuesTestCase;

/**
 * The queue of expired services (docs/design.md QUE-3, SVC-6, SVC-8): a holding with a unit that expired,
 * or ended as its member asked, is an item about its holder while its unit has not been found empty; it
 * leaves when the unit is found empty or the holding is paid for again; a holding in grace, one with no unit
 * and one whose unit was found empty are never items; the queue starts with the membership role; and an item
 * is given only to a caller who may see its holder's name and account (R106).
 */
final class ExpiredServicesQueueTest extends QueuesTestCase
{
    public function test_an_expired_or_ended_holding_with_its_unit_held_is_an_item_until_the_unit_is_found_empty(): void
    {
        $services = $this->app->make(ServiceFixture::class);
        $holdings = $this->app->make(ServiceHoldingFixture::class);
        $service = $services->service(currency: $this->currency());
        $term = $services->term($service, PlanTerm::Yearly);
        $expiredUnit = $services->unit($service);
        $expired = $holdings->brought($this->people->person(), $term, $expiredUnit, -20);
        $ended = $holdings->brought($this->people->person(), $term, $services->unit($service), -5);
        DB::transaction(fn (): ServiceHolding => $this->app->make(ServiceHoldings::class)->end($ended));
        $inGrace = $holdings->brought($this->people->person(), $term, $services->unit($service), -5);
        $plain = $services->service(numbered: false, currency: $this->currency());
        $noUnit = $holdings->brought($this->people->person(), $services->term($plain, PlanTerm::Yearly), null, -20);
        $queue = $this->queue();

        $items = [];
        foreach ($queue->reader()->items() as $item) {
            $items[$item->recordId->value] = $item;
        }

        $this->assertArrayHasKey($expired->public_id, $items);
        $this->assertArrayHasKey($ended->public_id, $items, 'One ended as asked keeps its unit until it is found empty.');
        $this->assertArrayNotHasKey($inGrace->public_id, $items);
        $this->assertArrayNotHasKey($noUnit->public_id, $items);
        $this->assertSame('serviceHolding', $items[$expired->public_id]->type->value);
        $this->assertSame($expired->holder_person_id, $items[$expired->public_id]->person?->id);
        $this->assertSame(count($items), $queue->reader()->count());
        $this->assertNotNull($queue->reader()->find($expired->publicId()));
        $this->assertNull($queue->reader()->find($inGrace->publicId()));

        DB::transaction(fn (): object => $this->app->make(ServiceHoldings::class)->confirmEmpty($expiredUnit, null));

        $this->assertNull($queue->reader()->find($expired->publicId()), 'Found empty, it leaves the queue.');
        $this->assertNotNull($queue->reader()->find($ended->publicId()));
    }

    public function test_a_holding_paid_for_again_leaves_the_queue(): void
    {
        $services = $this->app->make(ServiceFixture::class);
        $service = $services->service(currency: $this->currency());
        $holding = $this->app->make(ServiceHoldingFixture::class)->brought($this->people->person(), $services->term($service, PlanTerm::Yearly), $services->unit($service), -20);
        $queue = $this->queue();
        $this->assertNotNull($queue->reader()->find($holding->publicId()));

        $today = $this->app->make(MembershipDays::class)->today();
        DB::transaction(static fn (): bool => (new ServiceHoldingPeriod(['service_holding_id' => $holding->id, 'starts_on' => MembershipFacts::addDays($today, -19), 'ends_on' => MembershipFacts::addDays($today, 300), 'invoice_line_id' => null]))->save());

        $this->assertNull($queue->reader()->find($holding->publicId()));
    }

    public function test_the_queue_starts_with_the_membership_role_and_gives_an_item_only_to_who_may_see_its_holder(): void
    {
        $services = $this->app->make(ServiceFixture::class);
        $service = $services->service(currency: $this->currency());
        $holding = $this->app->make(ServiceHoldingFixture::class)->brought($this->people->person(), $services->term($service, PlanTerm::Yearly), $services->unit($service), -20);
        $manager = $this->manager();
        $worker = $this->worker();
        $noMembers = $this->signedIn();
        $this->giveQueue(QueueKey::ExpiredServices, [$worker['role'], $noMembers['role']], $manager['headers']);

        $queue = $this->queue();
        $this->assertSame(['Expired services', ['Membership']], [$queue->name, $queue->startingRoles]);
        $this->assertSame(['membership'], array_map(static fn (string $name): ?string => StartingRoles::keyOf($name), $queue->startingRoles));
        $seen = $this->itemsOf(QueueKey::ExpiredServices, $worker['headers']);
        $this->assertSame($holding->public_id, $seen[$holding->public_id]['record']['id'] ?? null);
        $this->assertSame(['type' => 'serviceHolding', 'id' => $holding->public_id], $seen[$holding->public_id]['record']);
        $this->assertSame([], $this->itemsOf(QueueKey::ExpiredServices, $noMembers['headers']), 'Who may not see the holder is given no item about them.');
    }

    /**
     * The organization's currency, which every price is in.
     */
    private function currency(): string
    {
        return $this->app->make(SettingsReader::class)->text(SystemSettings::ORGANIZATION_CURRENCY);
    }

    /**
     * The queue of expired services, as declared.
     */
    private function queue(): QueueDeclaration
    {
        $queue = $this->app->make(QueueDeclarations::class)->find(QueueKey::ExpiredServices);
        $this->assertNotNull($queue);

        return $queue;
    }
}
