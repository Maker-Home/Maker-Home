<?php

declare(strict_types=1);

namespace Tests\Feature\Hooks;

use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Services\Hooks\WebhookSubscriptions;
use App\Support\Hooks\AddedSubscription;
use Database\Fixtures\CallerFixture;
use Illuminate\Support\Facades\DB;

/**
 * readWebhookSubscriptionNeighbors (docs/design.md ADM-1, INT-8): a subscription's place in the list of
 * outgoing webhook subscriptions, the newest first, as listing them gives it under the same filter. The
 * subscriptions on either side are those beside it on the list's own pages, with its place and the list's
 * total, each named by its URL and by nothing of its signing secret; one the filter leaves out keeps its place
 * between those it keeps and is not in the list; every caller the list answers steps through it, a personal
 * token and an integration key as a person holding the permission does; every caller the list refuses is
 * refused here in the same words and counted the same; and the call is refused for a removed subscription and
 * an id that names none, as reading one is, and for a field of a page.
 */
final class ReadWebhookSubscriptionNeighborsTest extends HookListsTestCase
{
    private const string LIST = '/api/v1/webhookSubscriptions';

    public function test_the_subscriptions_on_either_side_are_those_beside_it_on_the_lists_own_pages_under_the_same_filter(): void
    {
        $viewer = $this->holding([Permission::SystemWebhookSubscriptionView])['headers'];
        $added = [];
        foreach ([false, true, false] as $carries) {
            $added[] = DB::transaction(fn (): AddedSubscription => $this->app->make(WebhookSubscriptions::class)->add('https://listener.example.org/hooks/'.$this->ids->next()->value, [HookName::RoleEnded], $carries));
        }
        [$first, $personal, $last] = array_map(static fn (AddedSubscription $made): string => $made->subscription->public_id, $added);

        $walked = $this->assertStepsAsListed(self::LIST, [$first, $personal, $last], $viewer, '', 'no filter');
        $kept = $this->assertStepsAsListed(self::LIST, [$first, $last], $viewer, 'carriesPersonalData=false', 'without personal data');

        $this->assertSame([$last, $personal, $first], array_slice($walked, 0, 3), 'The newest first.');
        $this->assertSame([$last, $first], array_slice($kept, 0, 2), 'The filter leaves out the one that carries personal data.');
        $out = $this->placeIn(self::LIST, $personal, $viewer, 'carriesPersonalData=false')->assertStatus(200);
        $this->assertSame([$last, $first, null, false], [$out->json('previous.id'), $out->json('next.id'), $out->json('place'), $out->json('inList')], 'One the filter leaves out keeps its place between those it keeps.');
        $middle = $this->placeIn(self::LIST, $personal, $viewer)->assertStatus(200);
        $this->assertSame([$added[2]->subscription->address, $added[0]->subscription->address], [$middle->json('previous.name'), $middle->json('next.name')], 'A neighbor is named by its URL, as the list gives it.');
        $this->assertSame(['etag', 'previous', 'next', 'place', 'totalSize', 'totalSizeIsMore', 'inList'], array_keys((array) $middle->json()));
        $this->assertSame(['id', 'etag', 'name'], array_keys((array) $middle->json('previous')), 'A neighbor carries its id, its tag and its name, and nothing else.');
        foreach ($added as $made) {
            $this->assertStringNotContainsString($made->signingSecret, (string) $middle->getContent(), 'Nothing of a signing secret is in the answer.');
        }
    }

    public function test_every_type_of_caller_the_list_answers_steps_through_it_and_every_caller_it_refuses_is_refused_in_the_same_words_and_counted_the_same(): void
    {
        $viewer = $this->holding([Permission::SystemWebhookSubscriptionView]);
        $other = $this->holding([Permission::SystemWebhookDeliveryView]);
        $tokens = $this->app->make(CallerFixture::class);
        $answered = [
            'a role that gives the permission' => $viewer['headers'],
            'a personal token of that person' => $tokens->withPersonalToken($viewer['person'])['headers'],
            'an integration key given the permission' => $this->keyOf($viewer['person'], [Permission::SystemWebhookSubscriptionView]),
        ];
        $made = [$this->subscription([HookName::RoleEnded])->public_id, $this->subscription([HookName::RoleEnded])->public_id];
        foreach ($answered as $who => $headers) {
            $this->assertStepsAsListed(self::LIST, $made, $headers, '', $who);
        }

        $this->assertRefusedAsListed(self::LIST, $made[0], [
            'no credential' => [[], 401],
            'a person without the permission' => [$other['headers'], 403],
            'a personal token whose person lacks it' => [$tokens->withPersonalToken()['headers'], 403],
            'an integration key without it' => [$this->keyOf($viewer['person'], []), 403],
            'a personal token narrowed to reading members, of a person who holds the permission' => [$tokens->withPersonalToken($viewer['person'], [TokenScope::MembersRead, TokenScope::RolePowers])['headers'], 403],
        ]);
        $this->placeIn(self::LIST, $made[0], [])->assertJsonPath('error.code', 'noCredential');
        $this->placeIn(self::LIST, $made[0], $other['headers'])->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'system.webhookSubscription.view');
    }

    public function test_a_removed_subscription_and_an_unknown_id_are_refused_as_reading_one_is_and_the_read_takes_the_lists_filter_alone(): void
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
        foreach (['cursor' => 'abc', 'limit' => '2', 'returnTotalSize' => 'true', 'carriesPersonalData' => 'maybe'] as $field => $value) {
            $this->callOperation('GET', self::LIST.'/'.$kept."/neighbors?{$field}={$value}", headers: $viewer)->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => [$field]]]);
        }
    }
}
