<?php

declare(strict_types=1);

namespace Tests\Feature\Hooks;

use App\Contracts\Hooks\OutboundHttp;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Jobs\Hooks\PurgeHookLog;
use App\Services\Scheduling\BuiltInSchedule;
use App\Support\Hooks\HookLogSettings;
use App\Support\Hooks\OutboundAnswer;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Tests\Support\Hooks\FakeOutboundHttp;
use Tests\Support\MemoryLogger;

/**
 * The daily purge of the hooks part (docs/design.md INT-7, INT-8, D154): a delivery that is not waiting
 * goes once it has not changed for the days a setting gives, a hook fanned out goes once no delivery
 * names it, and a waiting delivery and a hook not yet fanned out stay however old they are.
 */
final class PurgeHookLogTest extends HooksTestCase
{
    public function test_the_purge_is_scheduled_daily_by_the_hooks_part(): void
    {
        $daily = [];
        foreach ($this->app->make(Schedule::class)->events() as $event) {
            if ($event->expression === '0 0 * * *') {
                $daily[] = BuiltInSchedule::keyOf($event);
            }
        }

        $this->assertContains(PurgeHookLog::class, $daily);
    }

    public function test_old_deliveries_and_hooks_no_delivery_names_go_and_what_is_still_being_worked_stays(): void
    {
        $calls = new FakeOutboundHttp;
        $this->app->instance(OutboundHttp::class, $calls);
        [$adminId, $admin] = $this->person([Permission::SystemWebhookSubscriptionCreate, Permission::SystemWebhookSubscriptionDelete, Permission::SystemWebhookSubscriptionEdit, Permission::SystemWebhookSubscriptionView]);
        $start = now()->utc()->addYear()->startOfHour();
        $this->travelTo($start);
        [$deliveredTo] = $this->subscribe($adminId, $admin, [HookName::RoleGranted]);
        [$failingTo] = $this->subscribe($adminId, $admin, [HookName::RoleEnded], address: $this->otherListener);
        $calls->answer($this->otherListener, ...array_fill(0, 10, new OutboundAnswer(500)));
        $delivered = $this->announce(HookName::RoleGranted, ['personId' => $this->ids->next()->value]);
        $this->workAll();
        $this->travelTo($start->copy()->addMinute());
        $deliveredLast = $this->announce(HookName::RoleGranted, ['personId' => $this->ids->next()->value]);
        $waiting = $this->announce(HookName::RoleEnded, ['personId' => $this->ids->next()->value]);
        $unheard = $this->announce(HookName::PersonMerged, ['personId' => $this->ids->next()->value]);
        $this->workAll();
        $notFannedOut = $this->announce(HookName::RoleGranted, ['personId' => $this->ids->next()->value]);
        $this->assertSame(['delivered', 'waiting'], [$this->deliveryRow($deliveredTo)?->state, $this->deliveryRow($failingTo)?->state]);

        $this->travelTo($start->copy()->addDays(HookLogSettings::DEFAULT_DELIVERY_KEEP_DAYS - 1));
        $this->purge();

        $this->assertNotNull($this->deliveryRow($deliveredTo), 'A delivery inside the days kept stays.');
        $this->assertSame([$delivered, $deliveredLast, $waiting, $notFannedOut], $this->outboxRows([$delivered, $deliveredLast, $waiting, $unheard, $notFannedOut]), 'A hook fanned out to nobody goes at once.');

        $this->travelTo($start->copy()->addDays(HookLogSettings::DEFAULT_DELIVERY_KEEP_DAYS)->addMinutes(2));
        $log = $this->purge();

        $this->assertSame([$deliveredLast], $this->deliveredHooksOf($deliveredTo), 'A delivery unchanged for longer than the days kept goes, but for the subscription\'s newest one taken.');
        $this->assertSame('waiting', $this->deliveryRow($failingTo)?->state, 'A waiting delivery stays, however old.');
        $this->assertSame([$deliveredLast, $waiting, $notFannedOut], $this->outboxRows([$delivered, $deliveredLast, $waiting, $unheard, $notFannedOut]), 'A hook goes with the last delivery that names it; one not fanned out stays.');
        $this->callOperation('GET', '/api/v1/webhookSubscriptions/'.$deliveredTo, headers: $admin)->assertStatus(200)
            ->assertJsonPath('lastDeliveredAt', $start->copy()->addMinute()->format('Y-m-d\TH:i:s\Z'));
        $this->assertTrue($log->has('info', 'Hook log purged'));
    }

    /**
     * Run the purge as the scheduler does, with a log of its own.
     */
    private function purge(): MemoryLogger
    {
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);
        $this->app->call([new PurgeHookLog, 'handle']);

        return $log;
    }

    /**
     * The hooks a subscription's kept deliveries are of, oldest first.
     *
     * @param  string  $subscriptionId  The subscription's public id.
     * @return list<string>
     */
    private function deliveredHooksOf(string $subscriptionId): array
    {
        return array_values(array_map('strval', DB::table('hook_deliveries')
            ->join('hook_outbox', 'hook_outbox.id', '=', 'hook_deliveries.hook_outbox_id')
            ->whereIn('webhook_subscription_id', DB::table('webhook_subscriptions')->select('id')->where('public_id', $subscriptionId))
            ->orderBy('hook_deliveries.id')->pluck('hook_outbox.public_id')->all()));
    }

    /**
     * Which of the hooks are still in the outbox, in the order given.
     *
     * @param  list<string>  $hookIds  The hooks' public ids.
     * @return list<string>
     */
    private function outboxRows(array $hookIds): array
    {
        $kept = DB::table('hook_outbox')->whereIn('public_id', $hookIds)->pluck('public_id')->all();

        return array_values(array_filter($hookIds, static fn (string $hookId): bool => in_array($hookId, $kept, true)));
    }
}
