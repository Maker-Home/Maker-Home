<?php

declare(strict_types=1);

namespace Tests\Feature\RateLimits;

use App\Contracts\RandomSource;
use App\Enums\Catalogue\CountedBy;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\TaskListKey;
use App\Enums\RateLimits\SecurityEventType;
use App\Enums\Tasks\TaskRecordType;
use App\Enums\WorkingTable;
use App\Services\Audit\WorkingStore;
use App\Services\RateLimits\SecurityAlerts;
use App\Services\RateLimits\SecurityEvents;
use App\Services\Tasks\CountedTasks;
use App\Services\Tasks\FaultGroups;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\Secrets\Keyring;
use App\Support\Secrets\MasterKey;
use App\Support\Settings\SettingChecks;
use App\Support\Tasks\TaskDetails;
use App\Support\Tasks\TaskListDeclarations;

/**
 * The security events reach a person (docs/design.md SEC-28, QUE-3, QUE-4): an operation or a record the
 * permission function refuses is counted against the caller; a count that reached its type's number is an item of the
 * security events task list, given to the system admins, until it is older than the hours a setting gives;
 * the windows of one type and subject are one item with the sum of their counts; a key calling from a new
 * address is an item about that key for each address; what is left on an item is kept by its fingerprint,
 * so a replacement of the master key, which gives the item a new id, keeps it.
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
        $this->permissions->grant($callerId, Permission::SystemBlockedAddressCreate);
        $this->permissions->grant($callerId, Permission::SystemBlockedAddressDelete);
        [$otherId, $other] = $this->person();
        $this->permissions->grant($otherId, Permission::SystemBlockedAddressCreate);
        $this->permissions->grant($otherId, Permission::SystemBlockedAddressDelete);
        $id = (string) $this->callOperation('POST', '/api/v1/blockedAddresses', ['range' => $this->ownAddress(), 'reason' => 'For the test.'], $other)->assertStatus(201)->json('id');

        $this->callOperation('DELETE', '/api/v1/blockedAddresses/'.$id, headers: $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('DELETE', '/api/v1/blockedAddresses/'.$id, headers: $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');

        $row = $this->app->make(WorkingStore::class)->table(WorkingTable::SecurityEvents)
            ->where('type', SecurityEventType::PermissionRefused->value)->where('subject', 'person:'.$callerId->value)->first(['count']);
        $this->assertSame(2, (int) ($row->count ?? 0), 'Refused, and counted.');
    }

    public function test_a_count_reaches_the_task_list_at_its_types_number_and_leaves_after_the_hours_set(): void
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

        $items = array_values(array_filter($this->items(), static fn (TaskDetails $detail): bool => $detail->itemId()->value === $id));

        $this->assertCount(1, $items, 'Three windows of one source are one item.');
        $this->assertSame($start, $items[0]->since->getTimestamp());
        $this->assertSame($id, $items[0]->recordId->value, 'The item is read as the fold itself, by its id.');
    }

    public function test_the_windows_of_one_type_and_subject_within_the_age_are_one_item_with_the_sum_of_their_counts(): void
    {
        $settings = $this->useStaticSettings();
        $settings->set(RateLimitSettings::alertAt(SecurityEventType::BadCredential), 2);
        $settings->set(RateLimitSettings::SECURITY_ALERT_HOURS, 3);
        $events = $this->app->make(SecurityEvents::class);
        $subject = $this->ownAddress();
        $this->travelTo(now()->startOfHour()->addMinutes(5));
        $first = now()->getTimestamp();
        foreach ([2, 3, 4] as $times) {
            for ($count = 0; $count < $times; $count++) {
                $events->countRefusal(SecurityEventType::BadCredential, $subject);
            }
            $this->travel(2)->hours();
        }
        $this->travel(-2)->hours();

        $items = array_values(array_filter($this->items(), static fn (TaskDetails $detail): bool => $detail->securityEvent?->subject === $subject));

        $this->assertSame(3, $this->app->make(WorkingStore::class)->table(WorkingTable::SecurityEvents)->where('subject', $subject)->count(), 'Three windows.');
        $this->assertCount(1, $items, 'They are one item.');
        $this->assertSame(9, $items[0]->securityEvent?->count, 'With the sum of their counts.');
        $this->assertSame(9, $items[0]->group?->count);
        $this->assertSame($first, $items[0]->since->getTimestamp(), 'The earliest first.');
        $this->assertSame('A sign-in or key that was not accepted', $items[0]->title, 'The count is the item\'s own field, not its title.');
    }

    public function test_what_is_left_on_a_counts_item_stays_with_it_when_the_master_key_is_replaced(): void
    {
        $settings = $this->useStaticSettings();
        $settings->set(RateLimitSettings::alertAt(SecurityEventType::BadCredential), 1);
        $random = $this->app->make(RandomSource::class);
        $old = MasterKey::fromText('7:'.bin2hex(random_bytes(MasterKey::BYTES)));
        $new = MasterKey::fromText('8:'.bin2hex(random_bytes(MasterKey::BYTES)));
        $this->swap(Keyring::class, new Keyring($old, [], $random));
        $this->app->forgetInstance(FaultGroups::class);
        $this->app->forgetInstance(SecurityAlerts::class);
        $subject = $this->ownAddress();
        $this->app->make(SecurityEvents::class)->countRefusal(SecurityEventType::BadCredential, $subject);
        $before = $this->itemOf($subject);

        $this->swap(Keyring::class, new Keyring($new, [$old], $random));
        $this->app->forgetInstance(FaultGroups::class);
        $this->app->forgetInstance(SecurityAlerts::class);
        $after = $this->itemOf($subject);

        $this->assertNotNull($before);
        $this->assertNotNull($after);
        $this->assertNotSame($before->itemId()->value, $after->itemId()->value, 'The id is made under a key of the master key.');
        $this->assertSame($before->reference(), $after->reference(), 'What is left on the item is kept by its fingerprint, which the key does not change (SEC-64).');
    }

    public function test_a_counts_item_is_known_to_its_posting_by_the_same_origin_under_the_id_a_new_master_key_gives_it(): void
    {
        $settings = $this->useStaticSettings();
        $settings->set(RateLimitSettings::alertAt(SecurityEventType::BadCredential), 1);
        $random = $this->app->make(RandomSource::class);
        $old = MasterKey::fromText('7:'.bin2hex(random_bytes(MasterKey::BYTES)));
        $new = MasterKey::fromText('8:'.bin2hex(random_bytes(MasterKey::BYTES)));
        $this->swap(Keyring::class, new Keyring($old, [], $random));
        $this->app->forgetInstance(FaultGroups::class);
        $this->app->forgetInstance(SecurityAlerts::class);
        $subject = $this->ownAddress();
        $this->app->make(SecurityEvents::class)->countRefusal(SecurityEventType::BadCredential, $subject);
        $before = $this->itemOf($subject);

        $this->swap(Keyring::class, new Keyring($new, [$old], $random));
        $this->app->forgetInstance(FaultGroups::class);
        $this->app->forgetInstance(SecurityAlerts::class);
        $after = $this->itemOf($subject);

        $this->assertNotNull($before);
        $this->assertNotNull($after);
        $this->assertNotSame($before->itemId()->value, $after->itemId()->value);
        $this->assertSame(CountedTasks::itemOrigin(TaskListKey::SecurityEvents, $before), CountedTasks::itemOrigin(TaskListKey::SecurityEvents, $after), 'An item counted or posted is not counted again as new under its new id.');
    }

    public function test_a_key_calling_from_two_new_addresses_is_an_item_about_the_key_for_each(): void
    {
        $this->useStaticSettings();
        $events = $this->app->make(SecurityEvents::class);
        $keyId = $this->ids->next();
        $this->travelTo(now()->startOfHour()->addMinutes(5));
        $events->countRefusal(SecurityEventType::KeyNewAddress, $keyId->value.' '.$this->ownAddress());
        $this->travel(1)->hours();
        $events->countRefusal(SecurityEventType::KeyNewAddress, $keyId->value.' '.$this->ownAddress());

        $items = array_values(array_filter($this->items(), static fn (TaskDetails $detail): bool => $detail->recordId->value === $keyId->value));

        $this->assertCount(2, $items, 'Each new address is an item of its own, posted as it comes.');
        $this->assertSame([TaskRecordType::IntegrationKey, TaskRecordType::IntegrationKey], [$items[0]->type, $items[1]->type]);
        $this->assertNull($items[0]->person);
        $this->assertNotSame($items[0]->itemId()->value, $items[1]->itemId()->value);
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

    public function test_the_task_list_is_declared_for_the_system_admins(): void
    {
        $declaration = $this->app->make(TaskListDeclarations::class)->find(TaskListKey::SecurityEvents);

        $this->assertNotNull($declaration);
        $this->assertSame(['System admin'], $declaration->startingRoles);
        $this->assertInstanceOf(SecurityAlerts::class, $declaration->reader());
    }

    /**
     * Whether the task list holds the item of a subject's counts of a type that is not a limit now.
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
        foreach ($this->items() as $detail) {
            if ($detail->type === TaskRecordType::SecurityEvent && $detail->itemId()->value === $id) {
                return true;
            }
        }

        return false;
    }

    /**
     * The task list's item of a subject's counts now.
     *
     * @param  string  $subject  The subject.
     */
    private function itemOf(string $subject): ?TaskDetails
    {
        foreach ($this->items() as $detail) {
            if ($detail->securityEvent?->subject === $subject) {
                return $detail;
            }
        }

        return null;
    }

    /**
     * The task list's tasks now.
     *
     * @return list<TaskDetails>
     */
    private function items(): array
    {
        return $this->app->make(SecurityAlerts::class)->list();
    }
}
