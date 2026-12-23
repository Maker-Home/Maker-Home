<?php

declare(strict_types=1);

namespace Tests\Feature\Hooks;

use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Services\Hooks\WebhookSubscriptions;
use App\Support\Hooks\AddedSubscription;
use Illuminate\Support\Facades\DB;

/**
 * readWebhookSubscriptionNeighbors (ADM-1, INT-8): a subscription's place in the list of
 * outgoing webhook subscriptions, the newest first, as listing them gives it. The subscriptions on either
 * side are those beside it on the list's own pages, with its place and the list's total, each named by its
 * URL and by nothing of its signing secret; every caller the list answers steps through it, a personal
 * token and an integration key as a person holding the permission does; every caller the list refuses is
 * refused here in the same words and counted the same; and the call is refused for a removed subscription and
 * an id that names none, as reading one is, and for any field.
 */
final class ReadWebhookSubscriptionNeighborsTest extends HookListsTestCase
{
    private const string LIST = '/api/v1/webhookSubscriptions';

    public function test_the_subscriptions_on_either_side_are_those_beside_it_on_the_lists_own_pages(): void
    {
        $viewer = $this->holding([Permission::SystemWebhookSubscriptionView])['headers'];
        $added = [];
        foreach ([1, 2, 3] as $made) {
            $added[] = DB::transaction(fn (): AddedSubscription => $this->app->make(WebhookSubscriptions::class)->add('https://listener.example.org/hooks/'.$this->ids->next()->value, [HookName::RoleEnded]));
        }
        [$first, $middleId, $last] = array_map(static fn (AddedSubscription $made): string => $made->subscription->public_id, $added);

        $walked = $this->assertStepsAsListed(self::LIST, [$first, $middleId, $last], $viewer, '', 'no filter');

        $this->assertSame([$last, $middleId, $first], array_slice($walked, 0, 3), 'The newest first.');
        $middle = $this->placeIn(self::LIST, $middleId, $viewer)->assertStatus(200);
        $this->assertSame([$added[2]->subscription->url, $added[0]->subscription->url], [$middle->json('previous.name'), $middle->json('next.name')], 'A neighbor is named by its URL, as the list gives it.');
        $this->assertSame(['etag', 'previous', 'next', 'place', 'totalSize', 'totalSizeIsMore', 'inList'], array_keys((array) $middle->json()));
        $this->assertSame(['id', 'etag', 'name'], array_keys((array) $middle->json('previous')), 'A neighbor carries its id, its tag and its name, and nothing else.');
        foreach ($added as $made) {
            $this->assertStringNotContainsString($made->signingSecret, (string) $middle->getContent(), 'Nothing of a signing secret is in the answer.');
        }
    }

    public function test_a_removed_subscription_and_an_unknown_id_are_refused_as_reading_one_is_and_the_read_takes_no_field(): void
    {
        $viewer = $this->holding([Permission::SystemWebhookSubscriptionView])['headers'];
        $kept = $this->subscription([HookName::RoleEnded])->public_id;
        $removed = $this->subscription([HookName::RoleEnded]);
        DB::transaction(function () use ($removed): void {
            $this->app->make(WebhookSubscriptions::class)->remove($removed);
        });

        foreach ([$removed->public_id, $this->ids->next()->value] as $id) {
            $read = $this->callOperation('GET', self::LIST.'/'.$id, headers: $viewer)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
            $placed = $this->placeIn(self::LIST, $id, $viewer)->assertStatus(404);
            $this->assertSame($read->json('error'), $placed->json('error'), 'Refused as reading the subscription is.');
        }
        foreach (['cursor' => 'abc', 'limit' => '2', 'returnTotalSize' => 'true', 'carriesPersonalData' => 'false'] as $field => $value) {
            $this->callOperation('GET', self::LIST.'/'.$kept."/neighbors?{$field}={$value}", headers: $viewer)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => [$field]]]);
        }
    }
}
