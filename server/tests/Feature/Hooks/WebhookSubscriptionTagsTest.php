<?php

declare(strict_types=1);

namespace Tests\Feature\Hooks;

use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Support\PublicId;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Api\GuardedWrites;

/**
 * The writes of an outgoing webhook subscription take its tag (docs/design.md API-26, INT-8), the clock
 * stopped: changing it and removing it are each refused without the tag, and from a tag another change moved
 * past, with nothing written and no audit entry, and taken from the current one, a change answering the
 * subscription, beside its new secret where its address changed, with its new tag. When a delivery on it was
 * last taken is worked out at each read, so a delivery leaves its tag.
 *
 * Its tests take seconds, so they are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
#[Group('slow')]
final class WebhookSubscriptionTagsTest extends HooksTestCase
{
    use GuardedWrites;

    public function test_each_write_of_a_subscription_is_refused_without_the_tag_and_from_a_stale_one_and_taken_from_the_current_one(): void
    {
        [$adminId, $as] = $this->person([Permission::SystemWebhookSubscriptionCreate, Permission::SystemWebhookSubscriptionDelete, Permission::SystemWebhookSubscriptionEdit, Permission::SystemWebhookSubscriptionView]);

        $this->assertRefusedWithoutTag($this->writes($adminId, $as), $as);
        $this->assertStaleRefusedAndCurrentTaken($this->writes($adminId, $as), $as);

        $read = '/api/v1/webhookSubscriptions/'.$this->subscribe($adminId, $as, [HookName::RoleGranted])[0];
        $changed = $this->callOperationFromRead('PATCH', $read, ['hooks' => ['role.ended']], $as)->assertStatus(200);
        $this->assertSame($this->callOperation('GET', $read, headers: $as)->json('etag'), $changed->json('webhookSubscription.etag'), 'A change answers the subscription with its new tag.');
    }

    public function test_a_delivery_taken_leaves_the_subscriptions_tag(): void
    {
        [$adminId, $as] = $this->person([Permission::SystemWebhookSubscriptionCreate, Permission::SystemWebhookSubscriptionDelete, Permission::SystemWebhookSubscriptionEdit, Permission::SystemWebhookSubscriptionView]);
        [$id] = $this->subscribe($adminId, $as, [HookName::RoleGranted]);
        $read = '/api/v1/webhookSubscriptions/'.$id;
        $before = $this->callOperation('GET', $read, headers: $as)->assertStatus(200);

        $this->announce(HookName::RoleGranted, ['personId' => $this->ids->next()->value]);
        $this->workAll();

        $after = $this->callOperation('GET', $read, headers: $as)->assertStatus(200);
        $this->assertNotSame($before->json('lastDeliveredAt'), $after->json('lastDeliveredAt'));
        $this->assertSame($before->json('etag'), $after->json('etag'));
    }

    /**
     * Each guarded write of a subscription, on a subscription of its own.
     *
     * @param  PublicId  $adminId  The admin who makes each subscription and reaches it.
     * @param  array<string, string>  $as  Their header.
     * @return array<string, array{record: \Closure(): string, write: \Closure(string, array<string, string>): TestResponse<Response>, meanwhile: \Closure(string): void, stored: \Closure(string): mixed, answersOther?: bool}>
     */
    private function writes(PublicId $adminId, array $as): array
    {
        $record = fn (): string => '/api/v1/webhookSubscriptions/'.$this->subscribe($adminId, $as, [HookName::RoleGranted])[0];
        $meanwhile = function (string $read) use ($as): void {
            $this->callOperationFromRead('PATCH', $read, ['hooks' => ['role.granted', 'role.ended']], $as)->assertStatus(200);
        };
        $stored = static fn (string $read): array => (array) DB::table('webhook_subscriptions')->where('public_id', basename($read))->first();

        return [
            'changeWebhookSubscription' => ['record' => $record, 'write' => fn (string $read, array $headers): TestResponse => $this->callOperation('PATCH', $read, ['carriesPersonalData' => false, 'hooks' => ['role.ended']], $headers), 'meanwhile' => $meanwhile, 'stored' => $stored, 'answersOther' => true],
            'removeWebhookSubscription' => ['record' => $record, 'write' => fn (string $read, array $headers): TestResponse => $this->callOperation('DELETE', $read, headers: $headers), 'meanwhile' => $meanwhile, 'stored' => $stored],
        ];
    }
}
