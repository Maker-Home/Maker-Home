<?php

/*
 * The setting that says who may have a shell on the server becomes an object keyed by person id, each
 * with the value true (docs/design.md R244, OPS-31, PRM-8), so that it is changed in place, one person
 * at a time, and never read, changed and written back whole. A list stored before is turned into that
 * object, each person on it kept, through the settings' own path and audited as the system's doing; a
 * value stored encrypted stays encrypted. Where nothing is stored, or an empty list, nothing is written.
 */

declare(strict_types=1);

use App\Contracts\ActorContext;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Services\Settings\SettingsStore;
use App\Services\Settings\StoredSettings;
use App\Support\Audit\Actor;
use App\Support\Permissions\ShellAccessSettings;
use App\Support\Refusal;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /** What the trail names as the cause. */
    private const string CAUSE = 'migration:shellAccessByPerson';

    /**
     * Turn a stored list into the object.
     *
     * @throws LogicException When the setting is not declared, or the object is refused, which a list the
     *                        list's own check let in cannot be.
     */
    public function up(): void
    {
        $store = app(SettingsStore::class);
        $declaration = $store->declared(ShellAccessSettings::PERSON_IDS);
        if ($declaration === null) {
            throw new LogicException('The setting of who may have a shell is declared by the permissions part.');
        }
        $stored = app(StoredSettings::class);
        $stored->refresh();
        $value = $stored->structured(ShellAccessSettings::PERSON_IDS);
        if ($value === [] || ! array_is_list($value)) {
            return;
        }
        $byPerson = [];
        foreach ($value as $personId) {
            $byPerson[(string) $personId] = true;
        }
        $system = new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::CAUSE);
        app(ActorContext::class)->actingAs($system, static function () use ($store, $declaration, $byPerson): void {
            $set = $store->set($declaration, $byPerson);
            if ($set instanceof Refusal) {
                throw new LogicException("The list of who may have a shell was not turned into an object: {$set->devMessage}");
            }
        });
        $stored->refresh();
    }
};
