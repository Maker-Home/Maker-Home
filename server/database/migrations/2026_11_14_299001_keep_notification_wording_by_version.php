<?php

/*
 * A notification's wording is kept by version, the long or the short, in place of one for each channel
 * (docs/design.md NTF-1, D201, R277): email carries the long version, a subject and a body, and a chat
 * message, to one person or to a shared place, the short version, a body alone.
 *
 * notification_wordings.version replaces notification_wordings.channel. A wording an admin edited
 * before is moved, each through the records' audit path as the system's doing: email's becomes the long
 * version and a chat message's the short one. Where one notification was edited both for a direct
 * message and for a shared place, the one edited last is kept as its short version and the other is
 * removed, also through the audit path. The channel column goes once every row has its version. A
 * fresh install has no row yet, and changes nothing but the columns.
 */

declare(strict_types=1);

use App\Contracts\ActorContext;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Enums\Notifications\WordingVersion;
use App\Models\Notifications\NotificationWording;
use App\Support\Audit\Actor;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** What the trail names as the cause. */
    private const string CAUSE = 'migration:notificationWordingByVersion';

    /** The columns a wording is read with: the record's own, and not the channel, which it no longer declares. */
    private const array COLUMNS = ['id', 'public_id', 'notification_key', 'version', 'subject', 'body', 'created_at', 'updated_at'];

    /**
     * Add the version, move each wording to it, and take the channel away.
     */
    public function up(): void
    {
        Schema::table('notification_wordings', function (Blueprint $table): void {
            $table->text('version')->nullable();
        });

        $system = new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::CAUSE);
        $context = app(ActorContext::class);
        $context->actingAs($system, function (): void {
            foreach ($this->kept() as $id => $version) {
                $wording = $this->stored($id);
                $wording->version = $version;
                $wording->save();
            }
        });

        Schema::table('notification_wordings', function (Blueprint $table): void {
            $table->dropColumn('channel');
        });

        $context->actingAs($system, function (): void {
            foreach (DB::table('notification_wordings')->whereNull('version')->orderBy('id')->pluck('id') as $id) {
                $this->stored((int) $id)->delete();
            }
        });

        DB::statement('ALTER TABLE notification_wordings ALTER COLUMN version SET NOT NULL');
        Schema::table('notification_wordings', function (Blueprint $table): void {
            $table->unique(['notification_key', 'version']);
        });
        DB::statement("ALTER TABLE notification_wordings ADD CONSTRAINT notification_wordings_version_known CHECK (version IN ('long', 'short'))");
        DB::statement("ALTER TABLE notification_wordings ADD CONSTRAINT notification_wordings_subject_of_long_version CHECK ((version = 'long') = (subject IS NOT NULL))");
    }

    /**
     * A wording as stored, made a record from its row as read here, so that the change to it is written
     * through the audit path: its declared columns alone, since the channel column is not one.
     *
     * @param  int  $id  Its row key.
     *
     * @throws RuntimeException When no wording has the row key, which only a row removed meanwhile can be.
     */
    private function stored(int $id): NotificationWording
    {
        $row = DB::table('notification_wordings')->where('id', $id)->first(self::COLUMNS);
        if (! is_object($row)) {
            throw new RuntimeException('A wording to move is no longer stored.');
        }

        return (new NotificationWording)->newFromBuilder((array) $row);
    }

    /**
     * The row key of each wording kept, with the version it becomes: every email wording as the long
     * version, and of each notification's chat wordings the one changed last as the short one.
     *
     * @return array<int, WordingVersion>
     */
    private function kept(): array
    {
        $kept = [];
        $short = [];
        foreach (DB::table('notification_wordings')->orderBy('updated_at')->orderBy('id')->get(['id', 'notification_key', 'channel']) as $row) {
            $id = (int) $row->id;
            if ($row->channel === 'email') {
                $kept[$id] = WordingVersion::Long;
            } else {
                // In the order changed, so the last one of a notification is the one it keeps.
                $short[(string) $row->notification_key] = $id;
            }
        }
        foreach ($short as $id) {
            $kept[$id] = WordingVersion::Short;
        }

        return $kept;
    }
};
