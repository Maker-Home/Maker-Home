<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Jobs\Services\AnnounceServiceMoments;
use App\Jobs\Services\SendServiceHoldingNotice;
use App\Services\Services\ServiceHoldingNotices;
use App\Services\Services\ServiceHoldingReader;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;

/**
 * The moments of holdings (docs/design.md SVC-6, SVC-8, MSG-2): AnnounceServiceMoments announces a holding
 * that will not renew as expiring within the setting's days, and one past its grace as expired, each once
 * however often it runs, with the holder told; and each notice checks its reason when it is sent.
 */
final class ServiceHoldingMomentsTest extends ServiceHoldingsTestCase
{
    public function test_a_holding_asked_to_end_is_announced_expiring_once_and_its_holder_is_told(): void
    {
        $member = $this->member();
        $holding = $this->holdings->given($member, $this->yearly($this->services->service(numbered: false)), $this->people->person());
        $this->writer()->end($holding);
        $paidThrough = (string) $this->app->make(ServiceHoldingReader::class)->view($holding)->facts->paidThrough;

        $this->travelTo(CarbonImmutable::parse($paidThrough)->subDays(30)->setTime(12, 0));
        $this->announce();
        $this->assertSame(0, $this->hooksOfHolding('service.expiring', $holding->public_id), 'Not yet within the days the setting gives.');
        $this->travelTo(CarbonImmutable::parse($paidThrough)->subDays(5)->setTime(12, 0));
        $this->announce();
        $this->announce();

        $this->assertSame(1, $this->hooksOfHolding('service.expiring', $holding->public_id));
        $this->runNotices($holding->public_id);
        $told = array_values(array_filter($this->notifier->sent, static fn (array $sent): bool => $sent['key'] === ServiceHoldingNotices::EXPIRING));
        $this->assertCount(1, $told);
        $this->assertSame($member->id, $told[0]['target']->recipient->person?->id);
        $this->assertSame($paidThrough, $told[0]['target']->parameters['paidThrough']);
    }

    public function test_a_holding_past_its_grace_is_announced_expired_once_and_its_holder_is_told(): void
    {
        $member = $this->member();
        $service = $this->services->service();
        $this->services->unit($service);
        $holding = $this->holdings->given($member, $this->yearly($service), $this->people->person());
        $paidThrough = (string) $this->app->make(ServiceHoldingReader::class)->view($holding)->facts->paidThrough;

        $this->travelTo(CarbonImmutable::parse($paidThrough)->addDays(30)->setTime(12, 0));
        $this->announce();
        $this->announce();

        $this->assertSame(1, $this->hooksOfHolding('service.expired', $holding->public_id));
        $this->assertSame([ServiceHoldingNotices::EXPIRED], array_values(array_filter($this->queued($holding->public_id), static fn (string $key): bool => $key !== ServiceHoldingNotices::UNIT_ASSIGNED)));
        $this->runNotices($holding->public_id);
        $this->assertCount(1, array_filter($this->notifier->sent, static fn (array $sent): bool => $sent['key'] === ServiceHoldingNotices::EXPIRED && $sent['target']->recipient->person?->id === $member->id));
    }

    public function test_a_notice_whose_reason_no_longer_holds_tells_nobody(): void
    {
        $member = $this->member();
        $holding = $this->holdings->given($member, $this->yearly($this->services->service(numbered: false)), $this->people->person());
        $notices = $this->app->make(ServiceHoldingNotices::class);

        $this->assertFalse($notices->send(ServiceHoldingNotices::EXPIRED, $holding->public_id), 'An active holding is not told it expired.');
        $this->assertTrue($notices->send(ServiceHoldingNotices::TAKEN, $holding->public_id));
        $this->assertFalse($notices->send(ServiceHoldingNotices::TAKEN, $this->unknownId()->value));
        $this->expectException(\LogicException::class);
        $notices->send('service.unknown', $holding->public_id);
    }

    /**
     * Run the daily job, as the scheduler does.
     */
    private function announce(): void
    {
        $this->actors->actingAs(FakeActorContext::job('scheduledJob:announceServiceMoments'), fn (): mixed => $this->app->call([new AnnounceServiceMoments, 'handle']));
    }

    /**
     * Run the notices queued about one holding, as the worker would.
     *
     * @param  string  $holdingId  The holding's public id.
     */
    private function runNotices(string $holdingId): void
    {
        foreach ($this->queued($holdingId) as $key) {
            (new SendServiceHoldingNotice($key, $holdingId))->handle($this->app->make(ServiceHoldingNotices::class));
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
            $sent = is_string($command) ? unserialize($command, ['allowed_classes' => [SendServiceHoldingNotice::class]]) : null;
            if ($sent instanceof SendServiceHoldingNotice && $sent->holdingId === $holdingId) {
                $keys[] = $sent->notice;
            }
        }

        return $keys;
    }
}
