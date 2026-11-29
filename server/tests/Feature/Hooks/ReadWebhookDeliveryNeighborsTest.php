<?php

declare(strict_types=1);

namespace Tests\Feature\Hooks;

use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use Database\Fixtures\CallerFixture;
use Illuminate\Support\Facades\DB;

/**
 * readWebhookDeliveryNeighbors (docs/design.md ADM-1, INT-8, ADM-5): a delivery's place in the delivery log of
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

    public function test_every_type_of_caller_the_log_answers_steps_through_it_and_every_caller_it_refuses_is_refused_in_the_same_words_and_counted_the_same(): void
    {
        // The log reads personal data, so a key to it comes from a holder of the export permission, with an end (PRM-12).
        $viewer = $this->holding([Permission::SystemWebhookDeliveryView, Permission::ReportsReportRunExportPersonalData]);
        $other = $this->holding([Permission::SystemWebhookSubscriptionView]);
        $tokens = $this->app->make(CallerFixture::class);
        $answered = [
            'a role that gives the permission' => $viewer['headers'],
            'a personal token of that person' => $tokens->withPersonalToken($viewer['person'])['headers'],
            'an integration key given the permission' => $this->keyOf($viewer['person'], [Permission::SystemWebhookDeliveryView]),
        ];
        $subscription = $this->subscription([HookName::RoleEnded])->public_id;
        $this->announced(HookName::RoleEnded);
        $this->announced(HookName::RoleEnded);
        $made = array_values(array_map('strval', DB::table('hook_deliveries')->whereIn('webhook_subscription_id', DB::table('webhook_subscriptions')->select('id')->where('public_id', $subscription))->orderBy('id')->pluck('public_id')->all()));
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
        $this->placeIn(self::LIST, $made[0], $other['headers'])->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'system.webhookDelivery.view');
        $this->reauthentications->given = false;
        $this->assertRefusedAsListed(self::LIST, $made[0], ['a person who holds the permission, without a recent reauthentication' => [$viewer['headers'], 403]]);
        $this->placeIn(self::LIST, $made[0], $viewer['headers'])->assertJsonPath('error.code', 'reauthenticationNeeded');
    }

    public function test_an_unknown_delivery_is_refused_as_reading_one_is_and_the_read_takes_the_logs_filters_alone(): void
    {
        $viewer = $this->holding([Permission::SystemWebhookDeliveryView])['headers'];
        $subscription = $this->subscription([HookName::RoleEnded])->public_id;
        $this->announced(HookName::RoleEnded);
        $delivery = (string) DB::table('hook_deliveries')->whereIn('webhook_subscription_id', DB::table('webhook_subscriptions')->select('id')->where('public_id', $subscription))->value('public_id');
        $unknown = $this->ids->next()->value;

        $read = $this->callOperation('GET', self::LIST.'/'.$unknown, headers: $viewer)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->assertSame($read->json('error'), $this->placeIn(self::LIST, $unknown, $viewer)->assertStatus(404)->json('error'), 'Refused as reading the delivery is.');
        foreach (['cursor' => 'abc', 'limit' => '2', 'returnTotalSize' => 'true', 'state' => 'lost', 'hookName' => 'nothing.happened'] as $field => $value) {
            $this->callOperation('GET', self::LIST.'/'.$delivery."/neighbors?{$field}={$value}", headers: $viewer)->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => [$field]]]);
        }
    }
}
