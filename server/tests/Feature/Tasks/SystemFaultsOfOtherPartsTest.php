<?php

declare(strict_types=1);

namespace Tests\Feature\Tasks;

use App\Contracts\Hooks\OutboundHttp;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TaskListKey;
use App\Services\JobQueue\JobQueueItems;
use App\Services\JobQueue\QueuePayloads;
use App\Support\JobQueue\QueuedJobDetails;
use App\Support\PublicId;
use App\Support\Refusal;
use App\Support\Tasks\TaskDetails;
use App\Support\Tasks\TaskListDeclarations;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Hooks\HooksTestCase;
use Tests\Support\Hooks\FakeOutboundHttp;

/**
 * The faults of the system faults task list that other parts record in their own tables (docs/design.md
 * QUE-3, LOG-5): a job that failed for good, and a hook's delivery that failed. Each is made as it is in
 * production, by a worker trying a real delivery until it fails, and leaves the task list when it is tried
 * again or replayed; a delivery whose subscription was removed, which nobody can replay, is no fault.
 * The task list's reader is asked directly: these tests stand on the hooks part's own base, whose callers
 * and permission function are scripted.
 */
final class SystemFaultsOfOtherPartsTest extends HooksTestCase
{
    private FakeOutboundHttp $calls;

    /** @var array<string, string> */
    private array $admin;

    private PublicId $adminId;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->calls = new FakeOutboundHttp;
        $this->swap(OutboundHttp::class, $this->calls);
        [$this->adminId, $this->admin] = $this->person([Permission::SystemWebhookSubscriptionCreate, Permission::SystemWebhookSubscriptionDelete, Permission::SystemWebhookSubscriptionEdit, Permission::SystemWebhookDeliveryView, Permission::SystemWebhookDeliveryReplay]);
    }

    public function test_a_failed_job_and_a_failed_delivery_are_faults_until_tried_again_and_replayed(): void
    {
        [$subscriptionId] = $this->subscribe($this->adminId, $this->admin, [HookName::SecondFactorRemoved]);
        $this->calls->throwOn($this->listener, new \LogicException('A defect in the call out.'));
        $this->announce(HookName::SecondFactorRemoved, ['personId' => $this->ids->next()->value]);
        $this->settle($subscriptionId);
        $delivery = $this->deliveryRow($subscriptionId);
        $this->assertNotNull($delivery);
        $this->assertSame('failed', $delivery->state);
        $job = QueuedJobDetails::fromPayload((array) json_decode((string) DB::table('failed_jobs')->where('payload', 'like', '%'.$delivery->public_id.'%')->value('payload'), true))?->id;
        $this->assertIsString($job);

        $failed = $this->faults();
        $titles = $this->faults(titles: true);
        // The test's own worker serves its task list of deliveries, as the system's workers serve theirs.
        $served = $this->app->make(JobQueueItems::class)->servedQueues;
        $this->app->when(JobQueueItems::class)->needs('$servedQueues')->give(fn (): array => [...$served, $this->deliveryQueue]);
        $this->app->forgetInstance(JobQueueItems::class);
        $item = $this->app->make(JobQueueItems::class)->find($job);
        $this->assertNotNull($item);
        $this->assertNotInstanceOf(Refusal::class, DB::transaction(fn (): mixed => $this->app->make(JobQueueItems::class)->retry($item)));
        $retried = $this->faults();
        $this->calls->throwOn($this->listener, null);
        $this->permissions->authorize($this->adminId, $delivery->public_id);
        $this->callOperation('POST', '/api/v1/webhookDeliveries/'.$delivery->public_id.'/replay', headers: $this->admin)->assertStatus(202);
        $replayed = $this->faults();

        $this->assertContains('webhookDelivery:'.$delivery->public_id, $failed);
        $this->assertContains('jobQueueItem:'.$job, $failed);
        $this->assertStringEndsWith(': A defect in the call out.', (string) $titles['jobQueueItem:'.$job], 'A failed job is titled by its job and its failure.');
        $this->assertStringStartsWith('Delivery of secondFactor.removed to ', (string) $titles['webhookDelivery:'.$delivery->public_id], 'A failed delivery by its hook and where it went.');
        $this->assertNotContains('jobQueueItem:'.$job, $retried, 'Tried again, the job leaves.');
        $this->assertNotContains('webhookDelivery:'.$delivery->public_id, $replayed, 'Replayed, the delivery leaves.');
    }

    public function test_a_delivery_of_a_removed_subscription_is_no_fault(): void
    {
        [$subscriptionId] = $this->subscribe($this->adminId, $this->admin, [HookName::SecondFactorReset]);
        $this->announce(HookName::SecondFactorReset, ['personId' => $this->ids->next()->value]);
        $this->work();
        $this->callOperationFromRead('DELETE', '/api/v1/webhookSubscriptions/'.$subscriptionId, headers: $this->admin)->assertStatus(204);
        $this->workAll();
        $delivery = $this->deliveryRow($subscriptionId);
        $this->assertNotNull($delivery);
        $this->assertSame('failed', $delivery->state);

        $this->assertNotContains('webhookDelivery:'.$delivery->public_id, $this->faults(), 'Nobody can replay it, so it is not in the list.');
    }

    /**
     * The items of the system faults task list now, each as its newest record's type and id, or their titles by it.
     *
     * @param  bool  $titles  Whether to give each item's title, by its record's type and id.
     * @return array<array-key, ?string>
     */
    private function faults(bool $titles = false): array
    {
        $reader = $this->app->make(TaskListDeclarations::class)->find(TaskListKey::SystemFaults)?->reader();
        $this->assertNotNull($reader);
        $records = array_map(static fn (TaskDetails $detail): string => $detail->type->value.':'.$detail->recordId->value, $reader->list());

        return $titles ? array_combine($records, array_map(static fn (TaskDetails $detail): ?string => $detail->title, $reader->list())) : $records;
    }

    /**
     * Let workers take every job of the test's task lists, moving the clock to each retry, until nothing
     * waits for the subscription's delivery.
     *
     * @param  string  $subscriptionId  The subscription.
     */
    private function settle(string $subscriptionId): void
    {
        for ($round = 0; $round <= QueuePayloads::TRIES + 1; $round++) {
            $this->workAll();
            $row = $this->deliveryRow($subscriptionId);
            $job = $row === null ? null : $this->jobOfDelivery($row->public_id);
            if ($job === null) {
                return;
            }
            $this->travelTo(now()->setTimestamp(max((int) $job->available_at, now()->getTimestamp())));
        }
        $this->fail('The delivery settles within its tries.');
    }
}
