<?php

declare(strict_types=1);

namespace Tests\Feature\Hooks;

use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;

/**
 * readWebhookDeliveryNeighbors (ADM-1, INT-8, ADM-5): a delivery's place in the delivery log of
 * outgoing webhooks, the newest first, as reading the log gives it under the same filters, whole or kept to one
 * subscription. The deliveries on either side are those beside it on the log's own pages, with its place and
 * the log's total, each named by its hook and by nothing of what was sent; one the filters leave out keeps its
 * place between those they keep and is not in the list; every caller the log answers steps through it, a
 * personal token and an integration key as a person holding the permission does; every caller the log refuses,
 * one without a recent reauthentication among them, is refused here in the same words and counted the same;
 * and the call is refused for an id that names no delivery, as reading one is, and for a field of a page.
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
