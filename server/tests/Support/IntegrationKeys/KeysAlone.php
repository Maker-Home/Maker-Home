<?php

declare(strict_types=1);

namespace Tests\Support\IntegrationKeys;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Models\Permissions\RoleGrant;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\IntegrationKeys\MadeKey;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\RoleDefinition;
use Database\Fixtures\PersonFixture;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\DB;

/**
 * Integration keys that call alone, for the tests of an operation a key does (docs/design.md API-22,
 * PRM-12): each made as the integration keys part makes one, by a maker of its own whose role gives the
 * key's permissions, and the headers of its calls.
 */
final class KeysAlone
{
    /**
     * A key with some permissions, made by a new maker whose role gives them.
     *
     * @param  Application  $app  The application.
     * @param  PersonFixture  $people  Makes the maker.
     * @param  list<Permission>  $permissions  What the key is given.
     *
     * @throws \LogicException When the maker's role is not given.
     */
    public static function make(Application $app, PersonFixture $people, array $permissions): MadeKey
    {
        $maker = $people->person();
        $levels = [];
        foreach (Area::cases() as $area) {
            $levels[$area->value] = Level::None;
        }
        $apart = [];
        foreach ([Permission::SystemIntegrationKeyCreate, Permission::SystemIntegrationKeyDelete, Permission::SystemIntegrationKeyEdit, Permission::SystemIntegrationKeyReplace, ...$permissions] as $permission) {
            $level = $permission->level();
            if ($level === null) {
                $apart[] = $permission;

                continue;
            }
            $area = $permission->area()->value;
            if (! $levels[$area]->includes($level)) {
                $levels[$area] = $level;
            }
        }
        $role = $app->make(RoleService::class)->create(new RoleDefinition('Key maker '.bin2hex(random_bytes(6)), new AreaLevels($levels), $apart));
        if (! $app->make(RoleGrantService::class)->give($maker, $role, null, ActedBy::system()) instanceof RoleGrant) {
            throw new \LogicException('The maker is given the role.');
        }

        return DB::transaction(static fn (): MadeKey => $app->make(IntegrationKeyService::class)->make('Key '.bin2hex(random_bytes(6)), $permissions, null, null, $maker->publicId()));
    }

    /**
     * The headers of a call by a key alone, with an idempotency key of its own.
     *
     * @param  MadeKey  $made  The key.
     * @return array<string, string>
     */
    public static function headers(MadeKey $made): array
    {
        return ['MH-Integration-Key' => $made->text->text(), 'Idempotency-Key' => 'key-'.bin2hex(random_bytes(8))];
    }
}
