<?php

/*
 * Hardware (docs/design.md D38, R586, R519, R576): what the organization attaches or places, one record
 * with a kind, of which the reader is the first. The thing is the record, and its key is one fact about
 * it, so what it shows and its demonstration move from the key to the hardware.
 *
 * hardware is a record, audited, with a public id: its name, its kind, the person who added it and the
 * person who started its latest set-up, what it is told to show (a layout's name and its values, as a
 * list of name and value in the order given) and the demonstration it is in (a name and an end), and when
 * it was retired. A waiting set-up code is its fingerprint, the SHA-256 of the whole text and nothing else
 * of it, under a unique index, with the moment it stops working; both are null while none waits. Where a
 * piece is placed is not stored yet: until tools and areas are records, every piece is placed nowhere.
 * Whether it is set up, working or cut off is worked out from its keys and is not stored.
 *
 * integration_keys gains hardware_id, the hardware a key was made for, set when it is made and never
 * changed; null for every other key. A key is hardware's by that column, and holds its hardware's kind's
 * permissions and no other.
 *
 * Every key that was given the access check and is not revoked becomes a reader: a hardware record of
 * the reader's kind, named as the key, added by the key's maker where they are still on record, with the
 * screen and the demonstration the key carried. The key keeps its text, so a reader running with it goes
 * on working, and is held to the reader's shape. The screen's and the demonstration's columns then leave
 * integration_keys. Each change goes through the records' audit path as the system's doing. A fresh
 * install has no key yet, and changes nothing but the schema.
 *
 * Like every record table, hardware has no default but its key and public id, and its references act on
 * nothing (R51).
 */

declare(strict_types=1);

use App\Contracts\ActorContext;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\Catalogue\HardwareType;
use App\Enums\Catalogue\Permission;
use App\Enums\CredentialType;
use App\Models\Hardware\Hardware;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Support\Audit\Actor;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** What the trail names as the cause. */
    private const string CAUSE = 'migration:readersAsHardware';

    /** The columns of a key that stay. */
    private const array KEY_COLUMNS = ['id', 'public_id', 'short_code', 'name', 'permissions', 'secret_hash', 'ends_at', 'expected_every_seconds', 'made_by_person', 'client_id', 'revoked_at', 'hardware_id', 'created_at', 'updated_at'];

    /**
     * Make the table and the key's column, make a reader of each key given the access check, and take the
     * screen and the demonstration off the keys.
     */
    public function up(): void
    {
        Schema::create('hardware', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->text('name');
            $table->text('kind');
            $table->foreignId('added_by_person_id')->nullable()->constrained('people');
            $table->foreignId('set_up_by_person_id')->nullable()->constrained('people');
            $table->text('set_up_fingerprint')->nullable()->unique();
            $table->timestampTz('set_up_ends_at', 6)->nullable();
            $table->text('screen_layout')->nullable();
            $table->jsonb('screen_values')->nullable();
            $table->text('demonstration_name')->nullable();
            $table->timestampTz('demonstration_ends_at', 6)->nullable();
            $table->timestampTz('retired_at', 6)->nullable();
            $table->timestampsTz(6);

            $table->index(['name', 'id']);
        });
        DB::statement('ALTER TABLE hardware ADD CONSTRAINT hardware_name_length CHECK (char_length(name) BETWEEN 1 AND 100)');
        DB::statement("ALTER TABLE hardware ADD CONSTRAINT hardware_set_up_fingerprint_shape CHECK (set_up_fingerprint IS NULL OR set_up_fingerprint ~ '^[0-9a-f]{64}$')");
        DB::statement('ALTER TABLE hardware ADD CONSTRAINT hardware_set_up_whole CHECK ((set_up_fingerprint IS NULL) = (set_up_ends_at IS NULL))');
        DB::statement('ALTER TABLE hardware ADD CONSTRAINT hardware_demonstration_whole CHECK ((demonstration_name IS NULL) = (demonstration_ends_at IS NULL))');
        Schema::table('integration_keys', function (Blueprint $table): void {
            $table->foreignId('hardware_id')->nullable()->constrained('hardware');
            $table->index('hardware_id');
        });

        $system = new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::CAUSE);
        app(ActorContext::class)->actingAs($system, function (): void {
            $rows = DB::table('integration_keys')->whereNull('revoked_at')->whereRaw('permissions @> ?::jsonb', [json_encode([Permission::AccessCheckStart->value])])->orderBy('id')
                ->get(['id', 'screen_layout', 'screen_values', 'demonstration_name', 'demonstration_ends_at']);
            foreach ($rows as $row) {
                /** @var object{id: int|string, screen_layout: ?string, screen_values: ?string, demonstration_name: ?string, demonstration_ends_at: ?string} $row */
                $this->readerOf($row);
            }
        });

        Schema::table('integration_keys', function (Blueprint $table): void {
            $table->dropColumn(['screen_layout', 'screen_values', 'demonstration_name', 'demonstration_ends_at']);
        });
    }

    /**
     * Make a reader of one key, with what the key showed and the demonstration it was in, and hold the key
     * to the reader's shape.
     *
     * @param  object{id: int|string, screen_layout: ?string, screen_values: ?string, demonstration_name: ?string, demonstration_ends_at: ?string}  $row  The key's row as it was.
     */
    private function readerOf(object $row): void
    {
        // Read without the columns that are leaving, which the key's record no longer declares.
        $key = (new IntegrationKey)->newQuery()->whereKey((int) $row->id)->select(self::KEY_COLUMNS)->sole();
        $maker = (new Person)->newQuery()->where('public_id', $key->made_by_person)->first();
        $values = $row->screen_values === null ? null : json_decode($row->screen_values, true, flags: JSON_THROW_ON_ERROR);
        $hardware = new Hardware([
            'name' => $key->name,
            'kind' => HardwareType::Reader->value,
            'added_by_person_id' => $maker?->id,
            'set_up_by_person_id' => $maker?->id,
            'set_up_fingerprint' => null,
            'set_up_ends_at' => null,
            'screen_layout' => $row->screen_layout,
            'screen_values' => $values,
            'demonstration_name' => $row->demonstration_name,
            'demonstration_ends_at' => $row->demonstration_ends_at,
            'retired_at' => null,
        ]);
        $hardware->save();
        $key->hardware_id = $hardware->id;
        $key->permissions = array_map(static fn (Permission $permission): string => $permission->value, HardwareType::Reader->permissions());
        $key->save();
    }
};
