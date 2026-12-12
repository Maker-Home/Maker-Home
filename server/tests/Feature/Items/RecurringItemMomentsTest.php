<?php

declare(strict_types=1);

namespace Tests\Feature\Items;

use App\Enums\Items\ItemPriceTerm;
use App\Jobs\Items\AnnounceItemMoments;
use App\Jobs\Items\SendRecurringItemNotice;
use App\Services\Items\RecurringItemNotices;
use App\Services\Items\RecurringItemReader;
use App\Support\Notifications\NotificationEntry;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;

/**
 * The moments of holdings (docs/design.md SVC-6, SVC-8, MSG-2): AnnounceItemMoments announces a holding
 * that will not renew as expiring within the setting's days, and one past its grace as expired, each once
 * however often it runs, with the holder told; and each notice checks its reason when it is sent.
 */
final class RecurringItemMomentsTest extends RecurringItemsTestCase
{
    public function test_a_holding_asked_to_end_is_announced_expiring_once_and_its_holder_is_told(): void
    {
        $member = $this->member();
        $holding = $this->holdings->given($member, $this->yearly($this->items->item(numbered: false)), $this->people->person());
        $this->writer()->end($holding);
        $paidThrough = (string) $this->app->make(RecurringItemReader::class)->view($holding)->details->paidThrough;

        $this->travelTo(CarbonImmutable::parse($paidThrough)->subDays(30)->setTime(12, 0));
        $this->announce();
        $this->assertSame(0, $this->hooksOfHolding('recurringItem.expiring', $holding->public_id), 'Not yet within the days the setting gives.');
        $this->travelTo(CarbonImmutable::parse($paidThrough)->subDays(5)->setTime(12, 0));
        $this->announce();
        $this->announce();

        $this->assertSame(1, $this->hooksOfHolding('recurringItem.expiring', $holding->public_id));
        $this->runNotices($holding->public_id);
        $told = array_values(array_filter($this->notifier->sent, static fn (array $sent): bool => $sent['key'] === RecurringItemNotices::EXPIRING));
        $this->assertCount(1, $told);
        $this->assertSame($member->id, $told[0]['target']->recipient->person?->id);
        $this->assertSame($paidThrough, $told[0]['target']->parameters['paidThrough']);
    }

    public function test_a_holding_past_its_grace_is_announced_expired_once_and_its_holder_is_told(): void
    {
        $member = $this->member();
        $item = $this->items->item();
        $this->items->unit($item);
        $holding = $this->holdings->given($member, $this->yearly($item), $this->people->person());
        $paidThrough = (string) $this->app->make(RecurringItemReader::class)->view($holding)->details->paidThrough;

        $this->travelTo(CarbonImmutable::parse($paidThrough)->addDays(30)->setTime(12, 0));
        $this->announce();
        $this->announce();

        $this->assertSame(1, $this->hooksOfHolding('recurringItem.expired', $holding->public_id));
        $this->assertSame([RecurringItemNotices::EXPIRED], array_values(array_filter($this->queued($holding->public_id), static fn (string $key): bool => $key !== RecurringItemNotices::UNIT_ASSIGNED)));
        $this->runNotices($holding->public_id);
        $this->assertCount(1, array_filter($this->notifier->sent, static fn (array $sent): bool => $sent['key'] === RecurringItemNotices::EXPIRED && $sent['target']->recipient->person?->id === $member->id));
    }

    public function test_a_donation_that_expires_tells_neither_its_donor_nor_an_admin(): void
    {
        $donor = $this->people->withSignIn();
        $donation = $this->items->donation(once: null, monthly: 500);
        $holding = $this->holdings->brought($donor, $this->items->term($donation, ItemPriceTerm::Monthly), null);
        $paidThrough = (string) $this->app->make(RecurringItemReader::class)->view($holding)->details->paidThrough;

        $this->travelTo(CarbonImmutable::parse($paidThrough)->addDays(30)->setTime(12, 0));
        $this->announce();

        $this->assertSame(1, $this->hooksOfHolding('recurringItem.expired', $holding->public_id), 'The hook is still announced.');
        $this->assertSame(1, DB::table('hook_outbox')->where('name', 'recurringItem.expired')->whereRaw("ids->>'recurringItemId' = ?", [$holding->public_id])->whereRaw("(details->>'donation')::boolean = true")->count(), 'The hook says it is a donation\'s.');
        $this->assertSame([], $this->queued($holding->public_id), 'The donor is sent no notice that it expired.');
        $forAdmins = array_values(array_filter(RecurringItemNotices::entries(), static fn (NotificationEntry $entry): bool => $entry->key === RecurringItemNotices::EXPIRED_FOR_ADMINS))[0];
        $this->assertFalse($forAdmins->isFor(['recurringItemId' => $holding->public_id, 'donation' => true]), 'No admin is told of a donation that expired.');
        $this->assertTrue($forAdmins->isFor(['recurringItemId' => $holding->public_id, 'donation' => false]));
    }

    public function test_a_notice_whose_reason_no_longer_holds_tells_nobody(): void
    {
        $member = $this->member();
        $holding = $this->holdings->given($member, $this->yearly($this->items->item(numbered: false)), $this->people->person());
        $notices = $this->app->make(RecurringItemNotices::class);

        $this->assertFalse($notices->send(RecurringItemNotices::EXPIRED, $holding->public_id), 'An active holding is not told it expired.');
        $this->assertTrue($notices->send(RecurringItemNotices::TAKEN, $holding->public_id));
        $this->assertFalse($notices->send(RecurringItemNotices::TAKEN, $this->unknownId()->value));
        $this->expectException(\LogicException::class);
        $notices->send('item.unknown', $holding->public_id);
    }

    /**
     * Run the daily job, as the scheduler does.
     */
    private function announce(): void
    {
        $this->actors->actingAs(FakeActorContext::job('scheduledJob:announceItemMoments'), fn (): mixed => $this->app->call([new AnnounceItemMoments, 'handle']));
    }

    /**
     * Run the notices queued about one holding, as the worker would.
     *
     * @param  string  $holdingId  The holding's public id.
     */
    private function runNotices(string $holdingId): void
    {
        foreach ($this->queued($holdingId) as $key) {
            (new SendRecurringItemNotice($key, $holdingId))->handle($this->app->make(RecurringItemNotices::class));
        }
    }

    /**
     * The notices queued about one holding, by key, in the order they were pushed.
     *
     * @param  string  $holdingId  The holding's public id.
     * @return list<string>
     */
    private function queued(string $holdingId): array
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
