<?php

declare(strict_types=1);

namespace Tests\Feature\RateLimits;

use App\Enums\Catalogue\QueueKey;
use App\Enums\Queues\QueueRecordKind;
use App\Enums\RateLimits\SecurityEventKind;
use App\Enums\WorkingTable;
use App\Services\Audit\WorkingStore;
use App\Services\RateLimits\SecurityAlerts;
use App\Services\RateLimits\SecurityEvents;
use App\Support\Queues\QueueDeclarations;
use App\Support\Queues\QueueFact;
use App\Support\RateLimits\RateLimitSettings;

/**
 * The security events reach a person (docs/design.md SEC-28, QUE-3, QUE-4): an operation the permission
 * function refuses is counted against the caller; a count that reached its kind's number is an item of the
 * security events queue, given to the system admins, until it is older than the hours a setting gives; a
 * key calling from new addresses is one item about that key.
 */
final class SecurityAlertsTest extends RateLimitsTestCase
{
    public function test_an_operation_the_permission_function_refuses_is_counted_against_the_caller(): void
    {
        [$personId, $as] = $this->person();

        $this->callOperation('GET', '/api/v1/rateLimitHits', headers: $as)->assertStatus(403);
        $this->callOperation('GET', '/api/v1/blockedAddresses', headers: $as)->assertStatus(403);

        $row = $this->app->make(WorkingStore::class)->table(WorkingTable::SecurityEvents)
            ->where('kind', SecurityEventKind::PermissionRefused->value)->where('subject', 'person:'.$personId->value)->first(['count']);
        $this->assertSame(2, (int) ($row->count ?? 0));
    }

    public function test_a_count_reaches_the_queue_at_its_kinds_number_and_leaves_after_the_hours_set(): void
    {
        $settings = $this->useStaticSettings();
        $settings->set(RateLimitSettings::alertAt(SecurityEventKind::BadCredential), 3);
        $settings->set(RateLimitSettings::SECURITY_ALERT_HOURS, 5);
        $events = $this->app->make(SecurityEvents::class);
        $this->travelTo(now()->startOfHour()->addMinutes(5));
        $under = $this->ownAddress();
        $over = $this->ownAddress();
        foreach ([[$under, 2], [$over, 3]] as [$subject, $times]) {
            for ($count = 0; $count < $times; $count++) {
                $events->countRefusal(SecurityEventKind::BadCredential, $subject);
            }
        }
        $ids = $this->rowIds([$under, $over]);

        $this->assertSame([false, true], [$this->holds(QueueRecordKind::SecurityEvent, $ids[$under]), $this->holds(QueueRecordKind::SecurityEvent, $ids[$over])]);
        $this->travel(4)->hours();
        $this->assertTrue($this->holds(QueueRecordKind::SecurityEvent, $ids[$over]), 'Within the hours set it stays.');
        $this->travel(2)->hours();
        $this->assertFalse($this->holds(QueueRecordKind::SecurityEvent, $ids[$over]), 'It leaves by age.');
    }

    public function test_a_key_calling_from_new_addresses_is_one_item_about_the_key(): void
    {
        $this->useStaticSettings();
        $events = $this->app->make(SecurityEvents::class);
        $keyId = $this->ids->next();
        $this->travelTo(now()->startOfHour()->addMinutes(5));
        $events->countRefusal(SecurityEventKind::KeyNewAddress, $keyId->value.' '.$this->ownAddress());
        $this->travel(1)->hours();
        $events->countRefusal(SecurityEventKind::KeyNewAddress, $keyId->value.' '.$this->ownAddress());

        $items = array_values(array_filter($this->items(), static fn (QueueFact $fact): bool => $fact->recordId->value === $keyId->value));

        $this->assertCount(1, $items);
        $this->assertSame(QueueRecordKind::IntegrationKey, $items[0]->kind);
        $this->assertNull($items[0]->person);
        $this->assertSame(now()->subHour()->getTimestamp(), $items[0]->since->getTimestamp(), 'Since the first new address.');
    }

    public function test_the_queue_is_declared_for_the_system_admins(): void
    {
        $declaration = $this->app->make(QueueDeclarations::class)->find(QueueKey::SecurityEvents);

        $this->assertNotNull($declaration);
        $this->assertSame(['System admin'], $declaration->startingRoles);
        $this->assertInstanceOf(SecurityAlerts::class, $declaration->reader());
    }

    /**
     * The row key of each subject's one row.
     *
     * @param  list<string>  $subjects  The subjects.
     * @return array<string, int>
     */
    private function rowIds(array $subjects): array
    {
        $ids = [];
        foreach ($this->app->make(WorkingStore::class)->table(WorkingTable::SecurityEvents)->whereIn('subject', $subjects)->get(['id', 'subject']) as $row) {
            $ids[(string) $row->subject] = (int) $row->id;
        }

        return $ids;
    }

    /**
     * Whether the queue holds the item of a count's row now.
     *
     * @param  QueueRecordKind  $kind  The item's kind.
     * @param  int  $rowKey  The count's row key.
     */
    private function holds(QueueRecordKind $kind, int $rowKey): bool
    {
        $id = $this->app->make(SecurityAlerts::class)->countId($rowKey)->value;
        foreach ($this->items() as $fact) {
            if ($fact->kind === $kind && $fact->recordId->value === $id) {
                return true;
            }
        }

        return false;
    }

    /**
     * The queue's items now.
     *
     * @return list<QueueFact>
     */
    private function items(): array
    {
        return $this->app->make(SecurityAlerts::class)->items();
    }
}
