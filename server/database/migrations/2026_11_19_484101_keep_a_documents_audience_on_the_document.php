<?php

/*
 * Who may read a document, and whether it is listed in the menu, are the document's and in no version
 * (docs/design.md CNT-7). A document now keeps its audience, the set of people with the plan or role the set
 * names, and whether it is listed on the portal's Documents list; changing either writes no version.
 *
 * Each document on file, retired ones included, takes the audience of its newest version, which is who reads
 * it now, and is listed. Each is written through its own audit path, as the system's doing. Then the two
 * columns of the audience are dropped from the versions. No other value of a version changes, and no audit
 * entry is altered, so each version's entry still names the audience it was written with.
 *
 * Like every column of a record table, none has a default (R51): whether a document is listed is added empty,
 * filled, and only then made required. The answers of the documents now say whether each is listed, so the
 * kept answers of createDocument, the one operation of the part that keeps them, are removed, and Laravel's
 * cache is emptied. A fresh install has no document when this runs, and changes nothing but the schema.
 */

declare(strict_types=1);

use App\Contracts\ActorContext;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Models\Documents\Document;
use App\Support\Audit\Actor;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** What the trail names as the cause. */
    private const string CAUSE = 'migration:documentAudienceOnDocument';

    /** The operations whose answers were kept for a repeat. */
    private const array KEPT_ANSWERS = ['createDocument'];

    /**
     * Add the document's audience and whether it is listed, fill them from each newest version, hold them with
     * constraints, and drop the versions' audience.
     */
    public function up(): void
    {
        Schema::table('documents', function (Blueprint $table): void {
            $table->text('audience_set')->nullable();
            $table->text('audience_record')->nullable();
            $table->boolean('in_menu')->nullable();
        });

        $system = new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::CAUSE);
        app(ActorContext::class)->actingAs($system, function (): void {
            $this->fillDocuments();
        });

        DB::statement('ALTER TABLE documents ALTER COLUMN in_menu SET NOT NULL');
        DB::statement('ALTER TABLE documents ADD CONSTRAINT documents_record_has_a_set CHECK (audience_record IS NULL OR audience_set IS NOT NULL)');
        Schema::table('document_versions', function (Blueprint $table): void {
            $table->dropColumn(['audience_set', 'audience_record']);
        });

        DB::table('idempotency_keys')->whereIn('operation_id', self::KEPT_ANSWERS)->delete();
        DB::statement('DELETE FROM cache');
    }

    /**
     * Give each document the audience of its newest version, and list it.
     */
    private function fillDocuments(): void
    {
        foreach ((new Document)->newQuery()->orderBy('id')->get() as $document) {
            $newest = DB::table('document_versions')->where('document_id', $document->id)->orderByDesc('number')->first(['audience_set', 'audience_record']);
            /** @var ?object{audience_set: ?string, audience_record: ?string} $newest */
            $document->audience_set = $newest?->audience_set;
            $document->audience_record = $newest?->audience_record;
            $document->in_menu = true;
            $document->save();
        }
    }
};
