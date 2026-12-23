<?php

declare(strict_types=1);

namespace Tests\Feature\Hooks;

use App\Contracts\Hooks\OutboundHttp;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use Tests\Support\Database\CountsStatements;
use Tests\Support\Hooks\FakeOutboundHttp;

/** The operation listWebhookSubscriptions (INT-8, ADM-5, PRM-8). */
final class ListWebhookSubscriptionsTest extends HooksTestCase
{
    use CountsStatements;

    public function test_the_subscriptions_that_hold_are_listed_newest_first_in_pages_with_their_last_delivery(): void
    {
        $this->swap(OutboundHttp::class, new FakeOutboundHttp);
        // The delivery's time is read against the clock's, so the clock stands still across the work.
        $this->freezeSecond();
        [$adminId, $as] = $this->person([Permission::SystemWebhookSubscriptionCreate, Permission::SystemWebhookSubscriptionDelete, Permission::SystemWebhookSubscriptionEdit, Permission::SystemWebhookSubscriptionView]);
        [$first] = $this->subscribe($adminId, $as, [HookName::IntegrationQuiet]);
        [$removed] = $this->subscribe($adminId, $as, [HookName::IntegrationQuiet]);
        [$last] = $this->subscribe($adminId, $as, [HookName::IntegrationHeard]);
        $this->callOperationFromRead('DELETE', '/api/v1/webhookSubscriptions/'.$removed, headers: $as)->assertStatus(204);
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

    public function test_a_page_reads_the_last_deliveries_of_four_in_the_statements_of_one(): void
    {
        $this->swap(OutboundHttp::class, new FakeOutboundHttp);
        [$adminId, $as] = $this->person([Permission::SystemWebhookSubscriptionCreate, Permission::SystemWebhookSubscriptionView]);
        $delivered = function () use ($adminId, $as): string {
            [$id] = $this->subscribe($adminId, $as, [HookName::IntegrationQuiet]);
            $this->announce(HookName::IntegrationQuiet, ['integrationKeyId' => $this->ids->next()->value]);
            $this->workAll();

            return $id;
        };
        $page = fn (int $limit): \Closure => fn (): array => array_column((array) $this->callOperation('GET', '/api/v1/webhookSubscriptions?limit='.$limit, headers: $as)->assertStatus(200)->json('items'), 'lastDeliveredAt', 'id');
        $made = [$delivered()];
        $this->assertSame($made, array_keys($page(1)()));
        $one = $this->statementCount($page(1));
        foreach (range(1, 3) as $more) {
            array_unshift($made, $delivered());
        }

        $this->assertSame($made, array_keys(array_filter($page(4)())), 'The newest four are the test\'s own, each delivered to.');
        $this->assertSame($one, $this->statementCount($page(4)));
    }
}
