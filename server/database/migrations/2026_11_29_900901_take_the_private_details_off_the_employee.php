<?php

/*
 * The starting role Employee edits none of a person's private details (docs/design.md PRM-3): a role made
 * as it, keyed `frontDesk`, gives up editing a person, their legal name and their sign-in address, and
 * adding and removing a guardian, so a database made before matches one made now. It keeps making a person,
 * setting a private photo and a date of birth. Each holding is deleted through its audit path as the
 * system's doing. Any other role, and a role made as Employee that holds none of them, changes nothing.
 */

declare(strict_types=1);

use App\Contracts\ActorContext;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Models\Permissions\Role;
use App\Models\Permissions\RolePermission;
use App\Support\Audit\Actor;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /** What the trail names as the cause. */
    private const string CAUSE = 'migration:takeThePrivateDetailsOffTheEmployee';

    /** The key the starting role Employee is made with. */
    private const string EMPLOYEE = 'frontDesk';

    /**
     * The permissions taken off it.
     *
     * @var list<string>
     */
    private const array GONE = ['members.person.edit', 'members.legalName.edit', 'members.person.changeSignInAddress', 'members.guardian.create', 'members.guardian.delete'];

    /**
     * Take the permissions off every role made as Employee.
     */
    public function up(): void
    {
        $system = new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::CAUSE);
        app(ActorContext::class)->actingAs($system, function (): void {
            $roles = (new Role)->newQuery()->where('starting_key', self::EMPLOYEE)->pluck('id')->all();
            foreach ((new RolePermission)->newQuery()->whereIn('role_id', $roles)->whereIn('permission', self::GONE)->orderBy('id')->get() as $holding) {
                $holding->delete();
            }
        });
    }
};
