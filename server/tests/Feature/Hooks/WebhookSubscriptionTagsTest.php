<?php

declare(strict_types=1);

namespace Tests\Feature\Hooks;

use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use PHPUnit\Framework\Attributes\Group;

/**
 * The writes of an outgoing webhook subscription take its tag, and when a delivery on it was last taken leaves it, with
 * the clock stopped (API-26, INT-8).
 *
 * The tests marked slow are out of the default run: `mh test phpunit integration --group slow`.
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
