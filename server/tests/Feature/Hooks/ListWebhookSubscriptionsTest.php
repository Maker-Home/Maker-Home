<?php

declare(strict_types=1);

namespace Tests\Feature\Hooks;

use App\Contracts\Hooks\OutboundHttp;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use Tests\Support\Hooks\FakeOutboundHttp;

/**
 * The operation listWebhookSubscriptions (docs/design.md INT-8, ADM-5, PRM-8): the subscriptions that
 * hold, the newest first, paged, each with when a delivery on it was last taken, and only those that do,
 * or do not, carry personal data when asked.
 */
final class ListWebhookSubscriptionsTest extends HooksTestCase
{
    public function test_the_subscriptions_that_hold_are_listed_newest_first_in_pages_with_their_last_delivery(): void
    {
        $this->app->instance(OutboundHttp::class, new FakeOutboundHttp);
        // The delivery's time is read against the clock's, so the clock stands still across the work.
        $this->freezeSecond();
        [$adminId, $as] = $this->person([Permission::SystemWebhookSubscriptionManage, Permission::SystemWebhookSubscriptionView]);
        [$first] = $this->subscribe($adminId, $as, [HookName::IntegrationQuiet]);
        [$removed] = $this->subscribe($adminId, $as, [HookName::IntegrationQuiet]);
        [$last] = $this->subscribe($adminId, $as, [HookName::IntegrationHeard]);
        $this->callOperation('DELETE', '/api/v1/webhookSubscriptions/'.$removed, headers: $as)->assertStatus(204);
        $this->announce(HookName::IntegrationQuiet, ['integrationKeyId' => $this->ids->next()->value]);
        $this->workAll();

        $page = $this->callOperation('GET', '/api/v1/webhookSubscriptions?limit=1', headers: $as)->assertStatus(200);
        $this->assertSame([$last], array_column((array) $page->json('items'), 'id'));
        $this->assertNull($page->json('items.0.lastDeliveredAt'));
        $all = $this->callOperation('GET', '/api/v1/webhookSubscriptions?limit=200', headers: $as)->assertStatus(200);
        $ids = array_column((array) $all->json('items'), 'id');
        $this->assertNotContains($removed, $ids, 'A removed subscription is not listed.');
        $this->assertLessThan(array_search($first, $ids, true), array_search($last, $ids, true), 'The newest first.');
        $mine = array_values(array_filter((array) $all->json('items'), static fn (array $item): bool => $item['id'] === $first));
        $this->assertSame(now()->utc()->format('Y-m-d\TH:i:s\Z'), $mine[0]['lastDeliveredAt']);
        $next = $this->callOperation('GET', '/api/v1/webhookSubscriptions?limit=1&cursor='.urlencode((string) $page->json('nextCursor')), headers: $as)->assertStatus(200);
        $this->assertNotSame($last, $next->json('items.0.id'));
    }

    public function test_the_list_is_filtered_by_whether_a_subscription_carries_personal_data(): void
    {
        $this->app->instance(OutboundHttp::class, new FakeOutboundHttp);
        [$adminId, $as] = $this->person([Permission::SystemWebhookSubscriptionManage, Permission::SystemWebhookSubscriptionView]);
        [$carries] = $this->subscribe($adminId, $as, [HookName::IntegrationQuiet], true);
        [$plain] = $this->subscribe($adminId, $as, [HookName::IntegrationQuiet]);

        $carrying = array_column((array) $this->callOperation('GET', '/api/v1/webhookSubscriptions?carriesPersonalData=true&limit=200', headers: $as)->assertStatus(200)->json('items'), 'id');
        $notCarrying = array_column((array) $this->callOperation('GET', '/api/v1/webhookSubscriptions?carriesPersonalData=false&limit=200', headers: $as)->assertStatus(200)->json('items'), 'id');

        $this->assertContains($carries, $carrying);
        $this->assertNotContains($plain, $carrying);
        $this->assertContains($plain, $notCarrying);
        $this->assertNotContains($carries, $notCarrying);
        $this->callOperation('GET', '/api/v1/webhookSubscriptions?carriesPersonalData=sometimes', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['carriesPersonalData']]]);
    }

    public function test_a_cursor_it_did_not_give_and_an_undeclared_field_are_refused(): void
    {
        [, $as] = $this->person([Permission::SystemWebhookSubscriptionView]);

        $this->callOperation('GET', '/api/v1/webhookSubscriptions?cursor=notACursor', headers: $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->callOperation('GET', '/api/v1/webhookSubscriptions?address=x', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['address']]]);
    }

    public function test_the_operation_refuses_what_its_declarations_refuse(): void
    {
        [, $plain] = $this->person();
        [, $personal] = $this->person([Permission::SystemWebhookSubscriptionView], TokenScope::PersonalToken);

        $this->callOperation('GET', '/api/v1/webhookSubscriptions')->assertStatus(401);
        $this->callOperation('GET', '/api/v1/webhookSubscriptions', headers: $plain)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/webhookSubscriptions', headers: $personal)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
    }
}
