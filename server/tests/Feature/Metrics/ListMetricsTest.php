<?php

declare(strict_types=1);

namespace Tests\Feature\Metrics;

use App\Enums\Catalogue\Permission;
use App\Enums\Metrics\MetricUnit;
use App\Services\Memberships\MembershipMetrics;
use App\Support\Metrics\MetricDefinition;
use App\Support\Metrics\MetricValue;
use Tests\ApiTestCase;
use Tests\Support\Database\CountsStatements;
use Tests\Support\Metrics\SampleMetricSource;

/**
 * The operation listMetrics: who may call it, which metrics each caller is given, the keys it is kept to, its pages,
 * and the fields of a metric as its source gives them (REP-1, REP-6, P6, P12).
 */
final class ListMetricsTest extends MetricsTestCase
{
    use CountsStatements;

    public function test_a_metric_is_given_only_to_a_holder_of_its_own_permission_for_every_record(): void
    {
        $this->addSource(self::source('sampleSends', Permission::MessagesBroadcastSend));
        [, $both] = $this->signedIn([Permission::ReportsMetricView, Permission::MembersMembershipView, Permission::MembersReferralView, Permission::MessagesBroadcastSend, Permission::MessagesAnnouncementCreate, Permission::MessagesAnnouncementDelete, Permission::MessagesAnnouncementEdit, Permission::MessagesBroadcastCancelSend]);
        [, $metricsOnly] = $this->signedIn([Permission::ReportsMetricView]);
        [$limitedPerson, $limited] = $this->signedIn([Permission::ReportsMetricView]);
        $this->grantLimited($limitedPerson, [Permission::MessagesBroadcastSend, Permission::MessagesAnnouncementCreate, Permission::MessagesAnnouncementDelete, Permission::MessagesAnnouncementEdit, Permission::MessagesBroadcastCancelSend]);

        $given = $this->metricsOf($both);
        $this->assertArrayHasKey(MembershipMetrics::GOOD, $given);
        $this->assertArrayHasKey(MembershipMetrics::GRACE, $given);
        $this->assertArrayHasKey('sampleSends', $given);

        $response = $this->callOperation('GET', '/api/v1/metrics', headers: $metricsOnly)->assertStatus(200);
        $this->assertSame([], $response->json('items'), 'A metric whose own permission the caller lacks is left out, never refused.');
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $this->assertArrayNotHasKey('sampleSends', $this->metricsOf($limited), 'One held only under a limit is left out too.');
    }

    public function test_a_page_of_both_metrics_of_a_source_costs_the_statements_of_one(): void
    {
        [, $as] = $this->signedIn([Permission::ReportsMetricView, Permission::MembersMembershipView, Permission::MembersReferralView]);
        $page = fn (string $keys): \Closure => fn (): mixed => $this->callOperation('GET', '/api/v1/metrics?key='.$keys, headers: $as)->assertStatus(200)->assertJsonCount(substr_count($keys, ',') + 1, 'items');
        $page(MembershipMetrics::GOOD)();

        $this->assertSame($this->statementCount($page(MembershipMetrics::GOOD)), $this->statementCount($page(MembershipMetrics::GOOD.','.MembershipMetrics::GRACE)), 'A source reads every key of the page it holds at once.');
    }

    public function test_the_list_keeps_to_the_keys_named_and_refuses_a_key_named_twice(): void
    {
        $this->addSource(self::source('sampleSends', Permission::MembersMembershipView));
        [, $as] = $this->signedIn([Permission::ReportsMetricView, Permission::MembersMembershipView, Permission::MembersReferralView]);

        $this->assertSame([MembershipMetrics::GRACE, 'sampleSends'], array_keys($this->metricsOf($as, '&key=sampleSends,'.MembershipMetrics::GRACE)), 'Those named, by key.');
        $this->assertSame([], $this->metricsOf($as, '&key=noSuchMetric'), 'An unknown key matches nothing.');
        $this->callOperation('GET', '/api/v1/metrics?key=sampleSends,sampleSends', headers: $as)->assertStatus(400)
            ->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['key']]]);
        $this->callOperation('GET', '/api/v1/metrics?key=Not-A-Key', headers: $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->callOperation('GET', '/api/v1/metrics?unasked=1', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['unasked']]]);
    }

    public function test_the_list_is_paged_by_key_and_reads_only_the_sources_on_the_page(): void
    {
        $first = self::source('sampleAlpha', Permission::MembersMembershipView);
        $second = self::source('sampleBeta', Permission::MembersMembershipView);
        $this->addSource($first);
        $this->addSource($second);
        [, $as] = $this->signedIn([Permission::ReportsMetricView, Permission::MembersMembershipView, Permission::MembersReferralView]);

        $page = $this->callOperation('GET', '/api/v1/metrics?limit=1&key=sampleBeta,sampleAlpha', headers: $as)->assertStatus(200);
        $this->assertSame(['sampleAlpha'], array_column((array) $page->json('items'), 'key'));
        $this->assertSame([['sampleAlpha']], $first->asked);
        $this->assertSame([], $second->asked, 'A source with nothing on the page is not read.');
        $cursor = $page->json('nextCursor');
        $this->assertIsString($cursor);

        $next = $this->callOperation('GET', '/api/v1/metrics?limit=1&key=sampleBeta,sampleAlpha&cursor='.urlencode($cursor), headers: $as)->assertStatus(200);
        $this->assertSame(['sampleBeta'], array_column((array) $next->json('items'), 'key'));
        $this->assertNull($next->json('nextCursor'));
        $this->callOperation('GET', '/api/v1/metrics?cursor=notACursor', headers: $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
    }

    public function test_a_metric_gives_its_unit_currency_total_period_and_value_before_as_its_source_says(): void
    {
        $from = now()->startOfMonth()->format('Y-m-d');
        $until = now()->endOfMonth()->format('Y-m-d');
        $definition = new MetricDefinition('sampleCollected', 'Sample collected', 'A sample sum, for a test.', MetricUnit::Money, Permission::MembersMembershipView);
        $this->addSource(new SampleMetricSource([$definition], [
            'sampleCollected' => new MetricValue('sampleCollected', 31000, 'USD', 90000, 25000, $from, $until, true),
        ]));
        [, $as] = $this->signedIn([Permission::ReportsMetricView, Permission::MembersMembershipView, Permission::MembersReferralView]);

        $this->assertSame([
            'key' => 'sampleCollected', 'name' => 'Sample collected', 'definition' => 'A sample sum, for a test.', 'unit' => 'money', 'value' => 31000,
            'currency' => 'USD', 'total' => 90000, 'previousValue' => 25000, 'from' => $from, 'until' => $until, 'valueIsMore' => true,
        ], ApiTestCase::withoutTags($this->metricsOf($as, '&key=sampleCollected')['sampleCollected'] ?? null));
    }

    public function test_a_source_that_gives_no_value_for_a_metric_it_declares_throws(): void
    {
        $this->addSource(new SampleMetricSource([new MetricDefinition('sampleSilent', 'Sample silent', 'A sample count its source never gives.', MetricUnit::Count, Permission::MembersMembershipView)], []));
        [, $as] = $this->signedIn([Permission::ReportsMetricView, Permission::MembersMembershipView, Permission::MembersReferralView]);
        $this->withoutExceptionHandling();

        $this->expectException(\LogicException::class);
        $this->callOperation('GET', '/api/v1/metrics?key=sampleSilent', headers: $as);
    }

    public function test_an_integration_key_that_holds_both_permissions_is_answered(): void
    {
        $key = $this->key([Permission::ReportsMetricView, Permission::MembersMembershipView, Permission::MembersReferralView]);

        $given = $this->metricsOf($key, '&key='.MembershipMetrics::GOOD);

        $this->assertSame([MembershipMetrics::GOOD], array_keys($given));
        $this->assertSame('count', $given[MembershipMetrics::GOOD]['unit']);
    }

    /**
     * A source of one count of the test's own.
     *
     * @param  string  $key  The metric's key.
     * @param  Permission  $permission  Its own permission.
     */
    private static function source(string $key, Permission $permission): SampleMetricSource
    {
        return new SampleMetricSource(
            [new MetricDefinition($key, 'Sample '.$key, 'A sample count, for a test.', MetricUnit::Count, $permission)],
            [$key => new MetricValue($key, 7)],
        );
    }
}
