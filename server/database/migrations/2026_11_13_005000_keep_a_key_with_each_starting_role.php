<?php

/*
 * A key kept with each starting role (docs/design.md QUE-3, D155, R108), so that a queue declared later
 * is given to the role the system started with by something that does not change: a role's name is
 * neither unique nor fixed. roles.starting_key is set when the starting roles are made and by nothing
 * else; a role an admin makes has none, and two roles never share one.
 *
 * The roles on file are given theirs here, once: each starting name whose role in use is exactly one
 * role of that name. A starting name with none, or with more than one, is left without a key and named
 * in the log. Each is written through the roles' audit path, as the system's doing. A fresh install has
 * no role yet when this runs, and changes nothing.
 */

declare(strict_types=1);

use App\Contracts\ActorContext;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Services\Permissions\RoleHoldings;
use App\Support\Audit\Actor;
use App\Support\Permissions\RoleDefinition;
use App\Support\Permissions\StartingRoles;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Psr\Log\LoggerInterface;

return new class extends Migration
{
    /** What the trail names as the cause. */
    private const string CAUSE = 'install:startingRoles';

    /**
     * Add the column and its index, and key the starting roles on file.
     */
    public function up(): void
    {
        Schema::table('roles', function (Blueprint $table): void {
            $table->text('starting_key')->nullable();
        });
        DB::statement('CREATE UNIQUE INDEX roles_starting_key_unique ON roles (starting_key) WHERE starting_key IS NOT NULL');

        $system = new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::CAUSE);
        app(ActorContext::class)->actingAs($system, function (): void {
            $holdings = app(RoleHoldings::class);
            $log = app(LoggerInterface::class);
            foreach (array_map(static fn (RoleDefinition $role): string => $role->name, StartingRoles::all()) as $name) {
                $roles = $holdings->inUse()->where('name', $name)->orderBy('id')->get();
                if ($roles->count() !== 1) {
                    if (DB::table('roles')->exists()) {
                        $log->warning('A starting role was not given its key: no one role in use carries its starting name', ['name' => $name, 'rolesOfThatName' => $roles->count()]);
                    }

                    continue;
                }
                $role = $roles->firstOrFail();
                $role->starting_key = StartingRoles::keyOf($name);
                $role->save();
            }
        });
    }
};
