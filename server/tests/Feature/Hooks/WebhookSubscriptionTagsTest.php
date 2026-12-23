<?php

declare(strict_types=1);

namespace Tests\Feature\Hooks;

use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use PHPUnit\Framework\Attributes\Group;

/**
 * The writes of an outgoing webhook subscription take its tag (API-26, INT-8), the clock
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
}
