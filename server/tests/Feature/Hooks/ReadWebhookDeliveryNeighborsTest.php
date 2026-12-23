<?php

declare(strict_types=1);

namespace Tests\Feature\Hooks;

use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;

/**
 * readWebhookDeliveryNeighbors: a delivery's place in the delivery log of outgoing webhooks under the same
 * filters, with those on either side (ADM-1, INT-8, ADM-5).
 */
final class ReadWebhookDeliveryNeighborsTest extends HookListsTestCase
{
    private const string LIST = '/api/v1/webhookDeliveries';

    public function test_the_deliveries_on_either_side_are_those_beside_it_on_the_logs_own_pages_under_the_same_filters(): void
    {
        $viewer = $this->holding([Permission::SystemWebhookDeliveryView])['headers'];
        $subscription = $this->subscription([HookName::RoleGranted, HookName::RoleEnded])->public_id;
        $this->announced(HookName::RoleGranted);
        $this->announced(HookName::RoleEnded);
        $this->announced(HookName::RoleGranted);
        $mine = 'webhookSubscriptionId='.$subscription;
        [$last, $ended, $first] = $this->assertStepsAsListed(self::LIST, [], $viewer, $mine, 'one subscription');

        $this->assertStepsAsListed(self::LIST, [$first, $ended, $last], $viewer, $mine, 'one subscription');
        $this->assertStepsAsListed(self::LIST, [$first, $ended, $last], $viewer, '', 'the whole log');
        $kept = $this->assertStepsAsListed(self::LIST, [$first, $last], $viewer, $mine.'&hookName=role.granted', 'one subscription and one hook');
        $this->assertStepsAsListed(self::LIST, [$first, $ended, $last], $viewer, $mine.'&state=waiting', 'one subscription and one state');

        $this->assertSame([$last, $first], $kept, 'The newest first, the filter leaving the other hook out.');
        $out = $this->placeIn(self::LIST, $ended, $viewer, $mine.'&hookName=role.granted')->assertStatus(200);
        $this->assertSame([$last, $first, null, false], [$out->json('previous.id'), $out->json('next.id'), $out->json('place'), $out->json('inList')], 'One the filter leaves out keeps its place between those it keeps.');
        $middle = $this->placeIn(self::LIST, $ended, $viewer, $mine)->assertStatus(200);
        $this->assertSame(['role.granted', 'role.granted'], [$middle->json('previous.name'), $middle->json('next.name')], 'A neighbor is named by its hook, as the log gives it.');
        $this->assertSame(['id', 'etag', 'name'], array_keys((array) $middle->json('previous')), 'A neighbor carries its id, its tag and its name, and nothing of what was sent.');
        $this->placeIn(self::LIST, $ended, $viewer, 'webhookSubscriptionId='.$this->ids->next()->value)->assertStatus(200)
            ->assertJsonPath('previous', null)->assertJsonPath('next', null)->assertJsonPath('totalSize', 0)->assertJsonPath('inList', false);
    }
}
