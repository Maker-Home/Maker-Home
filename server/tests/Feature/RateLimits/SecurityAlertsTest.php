<?php

declare(strict_types=1);

namespace Tests\Feature\RateLimits;

use App\Contracts\RandomSource;
use App\Enums\Catalogue\CountedBy;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\QueueKey;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Queues\QueueRecordType;
use App\Enums\RateLimits\SecurityEventType;
use App\Enums\WorkingTable;
use App\Services\Audit\WorkingStore;
use App\Services\RateLimits\SecurityAlerts;
use App\Services\RateLimits\SecurityEvents;
use App\Support\PublicId;
use App\Support\Queues\QueueDeclarations;
use App\Support\Queues\QueueFact;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\Secrets\Keyring;
use App\Support\Secrets\MasterKey;
use App\Support\Settings\SettingChecks;
use Carbon\CarbonImmutable;

/**
 * The security events reach a person (docs/design.md SEC-28, QUE-3, QUE-4): an operation or a record the
 * permission function refuses is counted against the caller; a count that reached its type's number is an item of the
 * security events queue, given to the system admins, until it is older than the hours a setting gives;
 * the counts of one subject are one item however many windows they fill; a key calling from new addresses
 * is one item about that key, held since the newest; an item is named by an id stored with its first
 * count, which a replacement of the master key leaves as it is.
 */
final class SecurityAlertsTest extends RateLimitsTestCase
{
    public function test_an_operation_the_permission_function_refuses_is_counted_against_the_caller(): void
    {
        [$personId, $as] = $this->person();

        $this->callOperation('GET', '/api/v1/rateLimitHits', headers: $as)->assertStatus(403);
        $this->callOperation('GET', '/api/v1/blockedAddresses', headers: $as)->assertStatus(403);

        $row = $this->app->make(WorkingStore::class)->table(WorkingTable::SecurityEvents)
            ->where('type', SecurityEventType::PermissionRefused->value)->where('subject', 'person:'.$personId->value)->first(['count']);
        $this->assertSame(2, (int) ($row->count ?? 0));
    }

    public function test_a_record_the_permission_function_refuses_is_counted_against_the_caller(): void
    {
        [$callerId, $as] = $this->person();
        $this->permissions->hold($callerId, Permission::SystemBlockedAddressCreate);
        $this->permissions->hold($callerId, Permission::SystemBlockedAddressDelete);
        [$otherId, $other] = $this->person();
        $this->permissions->hold($otherId, Permission::SystemBlockedAddressCreate);
        $this->permissions->hold($otherId, Permission::SystemBlockedAddressDelete);
        $id = (string) $this->callOperation('POST', '/api/v1/blockedAddresses', ['range' => $this->ownAddress(), 'reason' => 'For the test.'], $other)->assertStatus(201)->json('id');

        $this->callOperation('DELETE', '/api/v1/blockedAddresses/'.$id, headers: $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('DELETE', '/api/v1/blockedAddresses/'.$id, headers: $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');

        $row = $this->app->make(WorkingStore::class)->table(WorkingTable::SecurityEvents)
            ->where('type', SecurityEventType::PermissionRefused->value)->where('subject', 'person:'.$callerId->value)->first(['count']);
        $this->assertSame(2, (int) ($row->count ?? 0), 'Refused, and counted.');
    }

    public function test_a_count_reaches_the_queue_at_its_types_number_and_leaves_after_the_hours_set(): void
    {
        $settings = $this->useStaticSettings();
        $settings->set(RateLimitSettings::alertAt(SecurityEventType::BadCredential), 3);
        $settings->set(RateLimitSettings::SECURITY_ALERT_HOURS, 5);
        $events = $this->app->make(SecurityEvents::class);
        $this->travelTo(now()->startOfHour()->addMinutes(5));
        $under = $this->ownAddress();
        $over = $this->ownAddress();
        foreach ([[$under, 2], [$over, 3]] as [$subject, $times]) {
            for ($count = 0; $count < $times; $count++) {
                $events->countRefusal(SecurityEventType::BadCredential, $subject);
            }
        }

        $this->assertSame([false, true], [$this->holds(SecurityEventType::BadCredential, $under), $this->holds(SecurityEventType::BadCredential, $over)]);
        $this->travel(4)->hours();
        $this->assertTrue($this->holds(SecurityEventType::BadCredential, $over), 'Within the hours set it stays.');
        $this->travel(2)->hours();
        $this->assertFalse($this->holds(SecurityEventType::BadCredential, $over), 'It leaves by age.');
    }

    public function test_one_source_over_its_limit_window_after_window_is_one_item_held_since_its_first_count(): void
    {
        $settings = $this->useStaticSettings();
        $settings->set(RateLimitSettings::alertAt(SecurityEventType::OverLimit), 2);
        $events = $this->app->make(SecurityEvents::class);
        $subject = $this->ownAddress();
        $this->travelTo(now()->startOfHour()->addMinutes(5));
        $start = now()->getTimestamp();
        for ($window = 0; $window < 3; $window++) {
            $events->countOverLimit(RateLimitClass::SignIn, CountedBy::Address, $subject, now()->addSeconds(30));
            $events->countOverLimit(RateLimitClass::SignIn, CountedBy::Address, $subject, now()->addSeconds(30));
            $this->travel(1)->minutes();
        }
        $id = $this->app->make(SecurityAlerts::class)->itemId(SecurityEventType::OverLimit, RateLimitClass::SignIn->value, CountedBy::Address->value, $subject)?->value;
        $firstRow = $this->app->make(WorkingStore::class)->table(WorkingTable::SecurityEvents)->where('subject', $subject)->orderBy('id')->value('public_id');

        $this->assertSame($firstRow, $id, 'Named by the id stored with its first count.');
        $items = array_values(array_filter($this->items(), static fn (QueueFact $fact): bool => $fact->recordId->value === $id));

        $this->assertCount(1, $items, 'Three windows of one source are one item.');
        $this->assertSame($start, $items[0]->since->getTimestamp());
    }

    public function test_the_database_folds_the_counts_so_a_read_is_one_row_a_subject(): void
    {
        $settings = $this->useStaticSettings();
        $settings->set(RateLimitSettings::alertAt(SecurityEventType::OverLimit), 1);
        $events = $this->app->make(SecurityEvents::class);
        $subject = $this->ownAddress();
        $this->travelTo(now()->startOfHour()->addMinutes(5));
        for ($window = 0; $window < 40; $window++) {
            $events->countOverLimit(RateLimitClass::SignIn, CountedBy::Address, $subject, now()->addSeconds(30));
            $this->travel(1)->minutes();
        }
        $least = [];
        foreach (SecurityEventType::cases() as $type) {
            $least[$type->value] = 1;
        }

        $folds = array_values(array_filter($events->folds($least, 3 * 3600, now()->subDay()), static fn (\stdClass $fold): bool => $fold->subject === $subject));

        $this->assertSame(40, $this->app->make(WorkingStore::class)->table(WorkingTable::SecurityEvents)->where('subject', $subject)->count());
        $this->assertCount(1, $folds, 'Forty windows are read as one row.');
        $this->assertSame(40, (int) $folds[0]->total);
    }

    public function test_a_fold_that_stopped_before_the_reach_stepped_keeps_its_id_and_first_moment(): void
    {
        $settings = $this->useStaticSettings();
        $settings->set(RateLimitSettings::alertAt(SecurityEventType::BadCredential), 1);
        $settings->set(RateLimitSettings::SECURITY_ALERT_HOURS, 1);
        $events = $this->app->make(SecurityEvents::class);
        $subject = $this->ownAddress();
        $step = CarbonImmutable::instance(now())->startOfHour()->addHours(3);
        foreach ([90, 70, 50, 30, 10] as $minutesBefore) {
            $this->travelTo($step->subMinutes($minutesBefore));
            $events->countRefusal(SecurityEventType::BadCredential, $subject);
        }
        $firstRow = $this->app->make(WorkingStore::class)->table(WorkingTable::SecurityEvents)->where('subject', $subject)->orderBy('id')->value('public_id');
        $this->travelTo($step->subMinutes(5));
        $before = $this->app->make(SecurityAlerts::class)->itemId(SecurityEventType::BadCredential, null, null, $subject)?->value;

        $this->travelTo($step->addMinutes(5));
        $after = $this->app->make(SecurityAlerts::class)->itemId(SecurityEventType::BadCredential, null, null, $subject)?->value;
        $afterId = PublicId::fromText((string) $after);
        $this->assertInstanceOf(PublicId::class, $afterId);
        $item = $this->app->make(SecurityAlerts::class)->find($afterId);

        $this->assertSame($firstRow, $before);
        $this->assertSame($before, $after, 'Its last count is before the step, so it is not posted again as new, and a take stays with it.');
        $this->assertNotNull($item, 'It is still in the queue.');
        $this->assertSame($step->subMinutes(90)->getTimestamp(), $item->since->getTimestamp());
    }

    public function test_a_counts_item_keeps_its_id_when_the_master_key_is_replaced(): void
    {
        $settings = $this->useStaticSettings();
        $settings->set(RateLimitSettings::alertAt(SecurityEventType::BadCredential), 1);
        $random = $this->app->make(RandomSource::class);
        $old = MasterKey::fromText('7:'.bin2hex(random_bytes(MasterKey::BYTES)));
        $new = MasterKey::fromText('8:'.bin2hex(random_bytes(MasterKey::BYTES)));
        $this->app->instance(Keyring::class, new Keyring($old, [], $random));
        $this->app->forgetInstance(SecurityAlerts::class);
        $subject = $this->ownAddress();
        $this->app->make(SecurityEvents::class)->countRefusal(SecurityEventType::BadCredential, $subject);
        $before = $this->securityEventItemIds();

        $this->app->instance(Keyring::class, new Keyring($new, [$old], $random));
        $this->app->forgetInstance(SecurityAlerts::class);
        $after = $this->securityEventItemIds();

        $this->assertNotSame([], $before);
        $this->assertSame($before, $after, 'A take or a note on the item stays with it through a replacement of the master key (SEC-64).');
        $this->assertContains((string) $this->app->make(WorkingStore::class)->table(WorkingTable::SecurityEvents)->where('subject', $subject)->value('public_id'), $after, 'Named by the id stored with the count.');
        $this->assertTrue($this->holds(SecurityEventType::BadCredential, $subject));
    }

    public function test_a_key_calling_from_new_addresses_is_one_item_about_the_key(): void
    {
        $this->useStaticSettings();
        $events = $this->app->make(SecurityEvents::class);
        $keyId = $this->ids->next();
        $this->travelTo(now()->startOfHour()->addMinutes(5));
        $events->countRefusal(SecurityEventType::KeyNewAddress, $keyId->value.' '.$this->ownAddress());
        $this->travel(1)->hours();
        $events->countRefusal(SecurityEventType::KeyNewAddress, $keyId->value.' '.$this->ownAddress());

        $items = array_values(array_filter($this->items(), static fn (QueueFact $fact): bool => $fact->recordId->value === $keyId->value));

        $this->assertCount(1, $items);
        $this->assertSame(QueueRecordType::IntegrationKey, $items[0]->type);
        $this->assertNull($items[0]->person);
        $this->assertSame(now()->getTimestamp(), $items[0]->since->getTimestamp(), 'Since the newest new address, so a second one is a new moment.');
    }

    public function test_no_types_setting_can_silence_it(): void
    {
        $checks = $this->app->make(SettingChecks::class);

        foreach ([SecurityEventType::KeyNewAddress, SecurityEventType::KeyUnusualVolume] as $countedOnce) {
            $this->assertNull($checks->problem(RateLimitSettings::alertAt($countedOnce), 1));
            $this->assertNotNull($checks->problem(RateLimitSettings::alertAt($countedOnce), 2), 'Counted once, so 2 would never be reached.');
        }
        $this->assertNull($checks->problem(RateLimitSettings::alertAt(SecurityEventType::BadCredential), RateLimitSettings::MOST_ALERT_AT));
        $this->assertNotNull($checks->problem(RateLimitSettings::alertAt(SecurityEventType::BadCredential), RateLimitSettings::MOST_ALERT_AT + 1));
        $this->assertNotNull($checks->problem(RateLimitSettings::alertAt(SecurityEventType::OverLimit), 0));
    }

    public function test_the_queue_is_declared_for_the_system_admins(): void
    {
        $declaration = $this->app->make(QueueDeclarations::class)->find(QueueKey::SecurityEvents);

        $this->assertNotNull($declaration);
        $this->assertSame(['System admin'], $declaration->startingRoles);
        $this->assertInstanceOf(SecurityAlerts::class, $declaration->reader());
    }

    /**
     * Whether the queue holds the item of a subject's counts of a type that is not a limit now.
     *
     * @param  SecurityEventType  $type  The type.
     * @param  string  $subject  The subject.
     */
    private function holds(SecurityEventType $type, string $subject): bool
    {
        $id = $this->app->make(SecurityAlerts::class)->itemId($type, null, null, $subject)?->value;
        if ($id === null) {
            return false;
        }
        foreach ($this->items() as $fact) {
            if ($fact->type === QueueRecordType::SecurityEvent && $fact->recordId->value === $id) {
                return true;
            }
        }

        return false;
    }

    /**
     * The ids of the queue's items about counts, in the queue's order.
     *
     * @return list<string>
     */
    private function securityEventItemIds(): array
    {
        $ids = [];
        foreach ($this->items() as $fact) {
            if ($fact->type === QueueRecordType::SecurityEvent) {
                $ids[] = $fact->recordId->value;
            }
        }

        return $ids;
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
