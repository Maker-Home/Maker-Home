<?php

declare(strict_types=1);

namespace Tests\Feature\Areas;

use App\Contracts\PermissionAnswer;
use App\Contracts\ReauthenticationVerifier;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Models\Areas\Area as AreaRecord;
use App\Models\Hardware\Hardware;
use App\Models\Tools\Tool;
use App\Services\Areas\RetireMoves;
use App\Support\Api\Caller;
use App\Support\Api\OperationDeclarations;
use App\Support\Api\StandardRefusals;
use App\Support\Areas\AreaRetirement;
use App\Support\PublicId;
use App\Support\Refusal;
use Illuminate\Routing\Router;

/**
 * The permission each type of thing that moves asks is asked of the area that takes it too
 * (docs/design.md ACC-29, HW-5, PRM-7): a caller who may move a tool or a piece of hardware where it is,
 * and may not where it goes, is refused `permissionMissing` naming it. The permission function is a double
 * that refuses one permission for one record alone, since no role can hold the permission to manage areas
 * without the permissions to manage the tools and the hardware in them.
 */
final class RetireMovesTargetTest extends AreasTestCase
{
    public function test_the_permission_to_move_a_tool_is_asked_of_the_area_that_takes_it(): void
    {
        [$shop, $moveTo] = $this->twoAreas();
        $tool = $this->stored(Tool::class)->where('public_id', $this->tool($this->manager()['headers'], $shop->public_id))->firstOrFail();

        $refused = $this->moves(Permission::AccessToolManage, $moveTo)->check(Caller::nobody(), $shop, $moveTo)(self::moving([], [$tool], []));

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame([RefusalCode::PermissionMissing, Permission::AccessToolCreate, Permission::AccessToolDelete, Permission::AccessToolEdit], [$refused->code, $refused->permission]);
        $this->assertNull($this->moves(Permission::AccessToolManage, $shop)->check(Caller::nobody(), $shop, $moveTo)(self::moving([], [$tool], [])), 'Refused only where it goes, it moves.');
    }

    public function test_the_permission_to_move_hardware_is_asked_of_the_area_that_takes_it(): void
    {
        [$shop, $moveTo] = $this->twoAreas();
        $admin = $this->manager();
        $reader = $this->addReader($admin['headers']);
        $this->locate($admin['headers'], $reader['id'], 'area', $shop->public_id)->assertStatus(200);
        $piece = $this->stored(Hardware::class)->where('public_id', $reader['id'])->firstOrFail();

        $refused = $this->moves(Permission::AccessHardwareManage, $moveTo)->check(Caller::nobody(), $shop, $moveTo)(self::moving([], [], [$piece]));

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame([RefusalCode::PermissionMissing, Permission::AccessHardwareCreate, Permission::AccessHardwareDelete, Permission::AccessHardwareEdit, Permission::AccessHardwareEndDemonstration, Permission::AccessHardwareInstallRelease, Permission::AccessHardwareStartDemonstration, Permission::AccessHardwareReleaseCreate, Permission::AccessHardwareReleaseDelete], [$refused->code, $refused->permission]);
    }

    /**
     * What a retiring moves: some areas, tools and hardware, and nothing else.
     *
     * @param  list<AreaRecord>  $areas  The areas.
     * @param  list<Tool>  $tools  The tools.
     * @param  list<Hardware>  $hardware  The hardware.
     */
    private static function moving(array $areas, array $tools, array $hardware): AreaRetirement
    {
        return new AreaRetirement($areas, $tools, $hardware, [], [], [], [], null, [], []);
    }

    /**
     * Two areas at the top, made through the operation.
     *
     * @return array{0: AreaRecord, 1: AreaRecord}
     */
    private function twoAreas(): array
    {
        $admin = $this->manager();
        $find = fn (string $id): AreaRecord => $this->stored(AreaRecord::class)->where('public_id', $id)->firstOrFail();

        return [$find($this->area($admin['headers'])), $find($this->area($admin['headers']))];
    }

    /**
     * The check, with a permission function that refuses one permission for one area alone.
     *
     * @param  Permission  $refused  The permission refused.
     * @param  AreaRecord  $for  The area it is refused for.
     */
    private function moves(Permission $refused, AreaRecord $for): RetireMoves
    {
        $permissions = new readonly class($refused, $for) implements PermissionAnswer
        {
            /**
             * @param  Permission  $refused  The permission refused.
             * @param  AreaRecord  $for  The area it is refused for.
             */
            public function __construct(private Permission $refused, private AreaRecord $for) {}

            /**
             * Every operation is open.
             *
             * @param  Caller  $caller  Who is calling.
             * @param  Permission  $permission  The permission.
             */
            #[\Override]
            public function forOperation(Caller $caller, Permission $permission): true
            {
                return true;
            }

            /**
             * Every record but the one area, for the one permission.
             *
             * @param  Caller  $caller  Who is calling.
             * @param  Permission  $permission  The permission.
             * @param  object  $record  The record.
             */
            #[\Override]
            public function forRecord(Caller $caller, Permission $permission, object $record): true|Refusal
            {
                return $permission === $this->refused && $record instanceof AreaRecord && $record->id === $this->for->id ? StandardRefusals::notFound() : true;
            }

            /**
             * Every record.
             *
             * @param  Caller  $caller  Who is calling.
             * @param  Permission  $permission  The permission.
             */
            #[\Override]
            public function holdsForEveryRecord(Caller $caller, Permission $permission): true
            {
                return true;
            }

            /**
             * Nothing of a person.
             *
             * @param  Caller  $caller  Who is calling.
             * @param  PublicId  $personId  The person.
             * @return list<never>
             */
            #[\Override]
            public function visibleClasses(Caller $caller, PublicId $personId): array
            {
                return [];
            }
        };

        return new RetireMoves($this->app->make(Router::class), $this->app->make(OperationDeclarations::class), $permissions, $this->app->make(ReauthenticationVerifier::class));
    }
}
