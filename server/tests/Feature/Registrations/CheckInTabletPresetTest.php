<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\HardwareType;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Relationship;
use App\Enums\CredentialType;
use App\Support\Api\Caller;
use App\Support\PublicId;

/**
 * A check-in tablet's preset, key by key (docs/design.md HW-11, PRM-15): a pointed tablet holds, at its class
 * alone, each of its keys whose mine twin an instructor of the class holds, and the one key with no such twin for
 * every record. Each key of the preset is asked at the class it is pointed at, at another class, and before it is
 * pointed anywhere.
 */
final class CheckInTabletPresetTest extends CheckInTabletTestCase
{
    public function test_each_key_of_the_preset_is_held_at_the_class_pointed_at_alone_but_the_one_no_instructor_holds(): void
    {
        [$at, $second] = $this->classesAtTheirStart(2);
        $tablet = $this->hardwareOf();
        $keyId = PublicId::fromText($this->keyOf($tablet)->public_id);
        $this->assertInstanceOf(PublicId::class, $keyId);
        $caller = new Caller(CredentialType::IntegrationKey, integrationKeyId: $keyId);
        $permissions = $this->app->make(PermissionAnswer::class);
        $preset = HardwareType::CheckInTablet->permissions();
        $atClass = static fn (Permission $permission): bool => in_array(Relationship::Instructor, $permission->mine()?->builtInRelationships() ?? [], true);

        $this->assertSame([Permission::EventsEventCheckInCreate, Permission::EventsEventRegistrationSearchView, Permission::EventsCheckInSignatureRequestCreate], array_values(array_filter($preset, $atClass)), 'Three of the preset\'s keys have a mine twin an instructor of the class holds.');
        foreach ($preset as $permission) {
            $this->assertSame(! $atClass($permission), $permissions->forRecord($caller, $permission, $at['event']) === true, "{$permission->value} before the tablet is pointed.");
        }
        $this->point($at['event'], $tablet['hardware']->public_id, $at['teacher'])->assertStatus(200);
        foreach ($preset as $permission) {
            $this->assertTrue($permissions->forRecord($caller, $permission, $at['event']) === true, "{$permission->value} at the class the tablet is pointed at.");
            $this->assertSame(! $atClass($permission), $permissions->forRecord($caller, $permission, $second['event']) === true, "{$permission->value} at another class.");
        }
    }
}
