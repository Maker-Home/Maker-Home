<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Contracts\ActorContext;
use App\Contracts\Authorizer;
use App\Contracts\Permissions\KeyOperationAuthorization;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\HardwareType;
use App\Enums\Catalogue\Permission;
use App\Enums\CredentialType;
use App\Models\Events\Event;
use App\Models\Hardware\Hardware;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Services\Hardware\HardwareService;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Support\ActedBy;
use App\Support\Api\Caller;
use Database\Fixtures\CallerFixture;
use Illuminate\Support\Once;
use Tests\Feature\Registrations\CheckInTabletTestCase;
use Tests\Support\FakeActorContext;
use Tests\Support\Hardware\DeviceKeys;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * Who holds `events.signatureRequest.create` (docs/design.md HW-11, HW-12, PRM-12, PRM-15), the clock stopped,
 * each tablet set up through `makeIntegrationKey` with its type's preset: a tablet's key that is pointed at no
 * class holds it for every record and holds checking in nowhere; a pointed tablet's key holds it for every
 * record, and checking in at its class alone, never at another class, once released or once the class's
 * window has closed; an instructor of a class does not hold it over the class, while a role given it holds it
 * and one given every other permission of events does not; a key with no hardware given it holds it for every
 * record; a reader's key and a wall display's key do not hold it; and a tablet's key given more than its
 * preset holds the rest for every record, pointed or not, so one given global admin holds every permission
 * but an instructor's for every record, and an instructor's it was given by name at its class alone. Keys
 * asked at once are answered each as its own call is, a revoked key and a reader's key holding nothing of it.
 */
final class TabletSignatureRequestHoldingTest extends CheckInTabletTestCase
{
    public function test_an_unpointed_tablet_holds_the_signature_request_for_every_record_and_checks_in_nowhere(): void
    {
        $at = $this->classAtItsStart();
        $tablet = $this->tabletSetUp();
        $key = $this->keyCaller($tablet);

        $this->assertTrue($this->getAuthorizer()->checkAllRecords($key, Permission::EventsSignatureRequestCreate));
        $this->assertTrue($this->getAuthorizer()->checkRecord($key, Permission::EventsSignatureRequestCreate, $at['event']));
        $this->assertNotTrue($this->getAuthorizer()->checkAllRecords($key, Permission::EventsEventCheckInCreate));
        $this->assertNotTrue($this->getAuthorizer()->checkRecord($key, Permission::EventsEventCheckInCreate, $at['event']), 'An idle tablet checks nobody in.');
        $this->assertNotTrue($this->getAuthorizer()->checkRecord($key, Permission::EventsEventCheckInCreate, $at['registrations'][0]));
    }

    public function test_a_pointed_tablet_holds_the_signature_request_everywhere_and_checks_in_at_its_class_alone(): void
    {
        [$at, $other] = $this->classesAtTheirStart(2);
        $tablet = $this->tabletSetUp();
        $id = $tablet->public_id;
        $key = $this->keyCaller($tablet);
        $this->point($at['event'], $id, $at['teacher'])->assertStatus(200);

        $this->assertTrue($this->getAuthorizer()->checkAllRecords($key, Permission::EventsSignatureRequestCreate));
        $this->assertTrue($this->getAuthorizer()->checkRecord($key, Permission::EventsSignatureRequestCreate, $other['event']), 'Pointing does not narrow it.');
        $this->assertTrue($this->getAuthorizer()->checkRecord($key, Permission::EventsEventCheckInCreate, $at['event']));
        $this->assertTrue($this->getAuthorizer()->checkRecord($key, Permission::EventsEventCheckInCreate, $at['registrations'][0]));
        $this->assertNotTrue($this->getAuthorizer()->checkRecord($key, Permission::EventsEventCheckInCreate, $other['event']), 'Another class is not its own.');
        $this->assertNotTrue($this->getAuthorizer()->checkRecord($key, Permission::EventsEventCheckInCreate, $other['registrations'][0]));
        $this->assertNotTrue($this->getAuthorizer()->checkAllRecords($key, Permission::EventsEventCheckInCreate), 'A path that names no class gives it nothing.');

        $this->release($at['event'], $id, $at['teacher'])->assertStatus(204);
        $this->assertNotTrue($this->getAuthorizer()->checkRecord($key, Permission::EventsEventCheckInCreate, $at['event']), 'Released, it checks nobody in.');
        $this->assertTrue($this->getAuthorizer()->checkAllRecords($key, Permission::EventsSignatureRequestCreate));

        $this->point($at['event'], $id, $at['teacher'])->assertStatus(200);
        $this->travelTo($this->meetings($at['event'])[0]->ends_at->addSeconds((int) $this->stored(Event::class)->whereKey($at['event']->id)->value('access_ends_after_seconds')));
        $this->assertNotTrue($this->getAuthorizer()->checkRecord($key, Permission::EventsEventCheckInCreate, $at['event']), 'Its window closed, it checks nobody in.');
        $this->assertTrue($this->getAuthorizer()->checkAllRecords($key, Permission::EventsSignatureRequestCreate));
    }

    public function test_an_instructor_does_not_hold_it_over_their_class_and_a_role_given_it_holds_it_and_one_given_the_rest_of_events_does_not(): void
    {
        $at = $this->classAtItsStart();
        $teacher = $this->personCaller($at['teacherPerson']);
        [$editor] = $this->signedIn([Permission::EventsSignatureRequestCreate]);
        [$viewer] = $this->signedIn(self::everyPermissionOf([Area::Events], [Permission::EventsSignatureRequestCreate]));

        $this->assertTrue($this->getAuthorizer()->checkRecord($teacher, [Permission::EventsEventCheckInCreate, Permission::EventsEventCheckInMineCreate], $at['event']), 'The instructor checks people in to their class.');
        $this->assertNotTrue($this->getAuthorizer()->checkRecord($teacher, Permission::EventsSignatureRequestCreate, $at['event']));
        $this->assertNotTrue($this->getAuthorizer()->checkAllRecords($teacher, Permission::EventsSignatureRequestCreate));
        $this->assertTrue($this->getAuthorizer()->checkAllRecords($this->personCaller($editor), Permission::EventsSignatureRequestCreate), 'A role given it holds it.');
        $this->assertNotTrue($this->getAuthorizer()->checkAllRecords($this->personCaller($viewer), Permission::EventsSignatureRequestCreate), 'A role given every other permission of events does not.');
        $this->assertNotTrue($this->getAuthorizer()->checkRecord($this->personCaller($viewer), Permission::EventsSignatureRequestCreate, $at['event']));
    }

    public function test_a_key_with_no_hardware_given_it_holds_it_for_every_record_and_a_readers_and_a_wall_displays_do_not(): void
    {
        $at = $this->classAtItsStart();
        $made = KeysAlone::make($this->app, $this->people, [Permission::EventsSignatureRequestCreate]);
        $alone = new Caller(CredentialType::IntegrationKey, integrationKeyId: $made->key->publicId());

        $this->assertTrue($this->getAuthorizer()->checkAllRecords($alone, Permission::EventsSignatureRequestCreate));
        $this->assertTrue($this->getAuthorizer()->checkRecord($alone, Permission::EventsSignatureRequestCreate, $at['event']));
        foreach ([HardwareType::Reader, HardwareType::WallDisplay] as $type) {
            $piece = $this->hardwareOf($type);
            $caller = new Caller(CredentialType::IntegrationKey, integrationKeyId: $this->keyOf($piece)->publicId());
            $this->assertNotTrue($this->getAuthorizer()->checkAllRecords($caller, Permission::EventsSignatureRequestCreate), $type->value);
            $this->assertNotTrue($this->getAuthorizer()->checkRecord($caller, Permission::EventsSignatureRequestCreate, $at['event']), $type->value);
        }
    }

    public function test_a_tablet_given_more_than_its_preset_holds_the_rest_for_every_record_pointed_or_not(): void
    {
        [$at, $other] = $this->classesAtTheirStart(2);
        $tablet = $this->tabletSetUp([Permission::SystemJobView, Permission::SystemScheduledJobView]);
        $key = $this->keyCaller($tablet);

        $this->assertTrue($this->getAuthorizer()->checkAllRecords($key, Permission::SystemJobView), 'Unpointed.');
        $this->point($at['event'], $tablet->public_id, $at['teacher'])->assertStatus(200);
        $this->assertTrue($this->getAuthorizer()->checkAllRecords($key, Permission::SystemJobView), 'Pointed.');
        $this->assertNotTrue($this->getAuthorizer()->checkRecord($key, Permission::EventsEventCheckInCreate, $other['event']));
    }

    public function test_a_tablet_given_global_admin_holds_all_but_an_instructors_permissions_for_every_record(): void
    {
        [$at, $other] = $this->classesAtTheirStart(2);
        $tablet = $this->tabletSetUp([Permission::SystemGlobalAdmin]);
        $key = $this->keyCaller($tablet);
        $this->point($at['event'], $tablet->public_id, $at['teacher'])->assertStatus(200);

        $this->assertTrue($this->getAuthorizer()->checkAllRecords($key, Permission::MembersPersonListView));
        $this->assertTrue($this->getAuthorizer()->checkAllRecords($key, Permission::EventsSignatureRequestCreate));
        $this->assertNotTrue($this->getAuthorizer()->checkAllRecords($key, Permission::EventsEventCheckInCreate));
        $this->assertNotTrue($this->getAuthorizer()->checkAllRecords($key, Permission::EventsEventRosterView));
        $this->assertTrue($this->getAuthorizer()->checkRecord($key, Permission::EventsEventCheckInCreate, $at['event']), 'Given by name, at its class.');
        $this->assertNotTrue($this->getAuthorizer()->checkRecord($key, Permission::EventsEventCheckInCreate, $other['event']));
        $this->assertNotTrue($this->getAuthorizer()->checkRecord($key, [Permission::EventsEventRosterView, Permission::EventsEventRosterMineView], $at['event']), 'Not given by name, not even at its class.');
    }

    public function test_keys_asked_at_once_are_answered_each_as_its_own_call_is(): void
    {
        $at = $this->classAtItsStart();
        $pointed = $this->tabletSetUp();
        $this->point($at['event'], $pointed->public_id, $at['teacher'])->assertStatus(200);
        $keys = [
            $this->keyCaller($this->tabletSetUp()),
            $this->keyCaller($pointed),
            $this->keyCaller($this->tabletSetUp([Permission::SystemGlobalAdmin])),
            new Caller(CredentialType::IntegrationKey, integrationKeyId: KeysAlone::make($this->app, $this->people, [Permission::MembersSignatureRequestCreate])->key->publicId()),
            new Caller(CredentialType::IntegrationKey, integrationKeyId: $this->keyOf($this->hardwareOf(HardwareType::Reader))->publicId()),
        ];
        $revoked = KeysAlone::make($this->app, $this->people, [Permission::EventsSignatureRequestCreate, Permission::MembersSignatureRequestCreate])->key;
        $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), function () use ($revoked): bool {
            $this->app->make(IntegrationKeyService::class)->revoke($revoked);

            return true;
        });
        $keys[] = new Caller(CredentialType::IntegrationKey, integrationKeyId: $revoked->publicId());
        $ids = [];
        foreach ($keys as $key) {
            $ids[] = $key->integrationKeyId ?? throw new \LogicException('A key caller names its key.');
        }

        foreach ([Permission::EventsSignatureRequestCreate, Permission::MembersSignatureRequestCreate, Permission::EventsEventCheckInCreate, Permission::MembersPersonListView] as $permission) {
            $one = [];
            foreach ($keys as $key) {
                if ($this->getAuthorizer()->checkOperation($key, $permission) === true) {
                    $one[] = $key->integrationKeyId?->value;
                }
            }
            Once::flush();
            $many = $this->app->make(KeyOperationAuthorization::class)->listAuthorizedKeys($ids, $permission);
            sort($one);
            sort($many);
            $this->assertSame($one, $many, $permission->value);
        }
        $this->assertSame([$keys[0]->integrationKeyId?->value, $keys[1]->integrationKeyId?->value, $keys[2]->integrationKeyId?->value], $this->app->make(KeyOperationAuthorization::class)->listAuthorizedKeys(array_slice($ids, 0, 3), Permission::EventsSignatureRequestCreate), 'Every tablet holds it; the revoked key and the reader do not.');
        $this->assertSame([$keys[0]->integrationKeyId?->value, $keys[1]->integrationKeyId?->value], $this->app->make(KeyOperationAuthorization::class)->listAuthorizedKeys([$ids[0], $ids[1], $ids[5]], Permission::EventsEventCheckInCreate), 'A tablet is let on to checking in, whose class each record asks; the revoked key is not.');
    }

    /**
     * A check-in tablet added through the hardware's own service and set up through `makeIntegrationKey` with
     * its type's preset and any more permissions, by an admin who holds them.
     *
     * @param  list<Permission>  $more  Permissions given beyond the preset.
     */
    private function tabletSetUp(array $more = []): Hardware
    {
        $tablet = $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), function (): Hardware {
            $added = $this->app->make(HardwareService::class)->add('Tablet '.bin2hex(random_bytes(3)), HardwareType::CheckInTablet, ActedBy::person($this->people->person()));
            $this->assertInstanceOf(Hardware::class, $added);

            return $added;
        });
        $given = [...HardwareType::CheckInTablet->preset()->permissions, ...$more];
        [, $maker] = $this->signedIn([Permission::AccessHardwareEdit, Permission::SystemIntegrationKeyCreate, ...$given]);
        $body = [...DeviceKeys::body($tablet->public_id, HardwareType::CheckInTablet), 'permissions' => array_map(static fn (Permission $permission): string => $permission->value, $given)];
        $this->callOperation('POST', '/api/v1/integrationKeys', $body, [...$maker, 'Idempotency-Key' => 'set-up-'.bin2hex(random_bytes(6))])->assertStatus(201);

        return $tablet;
    }

    /**
     * The caller that is a tablet's working key alone.
     *
     * @param  Hardware  $tablet  The tablet.
     */
    private function keyCaller(Hardware $tablet): Caller
    {
        $key = $this->stored(IntegrationKey::class)->where('hardware_id', $tablet->id)->whereNull('revoked_at')->sole();

        return new Caller(CredentialType::IntegrationKey, integrationKeyId: $key->publicId());
    }

    /**
     * A caller that is a person signed in, a second factor just proven.
     *
     * @param  Person  $person  The person.
     */
    private function personCaller(Person $person): Caller
    {
        return $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), fn (): Caller => $this->app->make(CallerFixture::class)->caller($person));
    }

    /**
     * The permission function, asked afresh, nothing kept from an earlier answer.
     */
    private function getAuthorizer(): Authorizer
    {
        Once::flush();

        return $this->app->make(Authorizer::class);
    }
}
