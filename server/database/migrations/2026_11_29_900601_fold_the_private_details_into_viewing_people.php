<?php

/*
 * One permission shows a person's private details: the permission to view people (docs/design.md SEC-6,
 * MEM-13, PRM-15). The permissions to see a date of birth and to see a private photo are gone, so each
 * holding of either on a role or a certification is deleted, and each integration key that was given
 * either is left with the rest of what it was given, each written through the record's audit path as the
 * system's doing. A database that holds neither changes nothing.
 */

declare(strict_types=1);

use App\Contracts\ActorContext;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Models\Certifications\CertificationPermission;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\Permissions\RolePermission;
use App\Support\Audit\Actor;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /** What the trail names as the cause. */
    private const string CAUSE = 'migration:foldThePrivateDetailsIntoViewingPeople';

    /**
     * The permissions taken out.
     *
     * @var list<string>
     */
    private const array GONE = ['members.dateOfBirth.view', 'members.privatePhoto.view'];

    /**
     * Take the two permissions off every role, certification and integration key that holds them.
     */
    public function up(): void
    {
        $system = new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::CAUSE);
        app(ActorContext::class)->actingAs($system, function (): void {
            foreach ((new RolePermission)->newQuery()->whereIn('permission', self::GONE)->orderBy('id')->get() as $holding) {
                $holding->delete();
            }
            foreach ((new CertificationPermission)->newQuery()->whereIn('permission', self::GONE)->orderBy('id')->get() as $holding) {
                $holding->delete();
            }
            foreach ((new IntegrationKey)->newQuery()->orderBy('id')->get() as $key) {
                $kept = array_values(array_diff($key->permissions, self::GONE));
                if ($kept !== $key->permissions) {
                    $key->permissions = $kept;
                    $key->save();
                }
            }
        });
    }
};
