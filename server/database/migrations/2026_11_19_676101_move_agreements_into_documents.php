<?php

/*
 * An agreement becomes a document that must be signed (docs/design.md CNT-7, AGR-1, OPS-11). Pages and
 * agreements are one record now: each agreement, with every version and every signature of it, moves into
 * the documents, and the agreements' own tables are dropped by the cleanup once a second comparison has
 * passed. No rule changes, and no signature, void, scan or audit entry is rewritten: each signature keeps
 * its row and gains a reference to the document version made from the version it was signed against.
 *
 * - `document_versions.body_format`, added empty, filled `marks` for every version there, then required,
 *   `marks` or `plain`, with no default. `marks`: the body is drawn with the marks of a page. `plain`: it
 *   is drawn exactly as typed.
 * - Each agreement becomes a document with its own public id and moments: for everyone, not in the menu,
 *   not retired, signing on, with the agreement's day it holds memberships from and the days a signature
 *   counts. Each version becomes a document version with its own public id, its number, the agreement's
 *   name as its title, its text byte for byte as the body, `plain`, its day to sign again by, no maker, and
 *   the moment it took effect as when it was made.
 * - Each signature gains `document_version_id`, each signature request and each claim of who was told to
 *   sign again `document_id`, filled, required and indexed as the old column is. The old columns become
 *   nullable and nothing writes them.
 * - Where a key is kept as a value, the document's id is written: the setting `eventWaiverAgreement` (a
 *   key that names no agreement becomes empty, which reads as not set up); the three hooks of agreements
 *   not sent yet, whose fact `agreementKey` becomes the id `documentId`, in the outbox and in each delivery
 *   still waiting; and each purchase not yet completed, whose kept signatures and joining's list of what is
 *   still to sign name documents, read and written back through the store of purchase details.
 * - For every signature, the agreement's public id, the version's number and its text, read through the
 *   old reference, are compared byte for byte with the document's public id, the document version's
 *   number and its body, read through the new one, in one statement. One difference throws, naming how
 *   many differ and the first signature, and the transaction leaves the database as it was.
 * - One audit entry, the system's doing, names the tables, the records' types and the columns with their
 *   new names, the five operations removed with what takes each one's place, and each agreement's key with
 *   its document's id. No entry is altered.
 * - The kept answers of the operations removed, of those whose answer changed shape, and of
 *   createDocument and publishDocumentVersion are removed, and Laravel's cache is emptied.
 *
 * It refuses, before anything is written, where a document or a document version holds an agreement's or a
 * version's id already. Beside the texts, the move compares each document's signing terms, and each version's
 * day to sign again by, with the agreement's, and stops whole on one difference.
 *
 * It refuses while the job queue holds any job, or the table of failed jobs holds one that names a class
 * of agreements the code no longer has, and says how many: the workers empty the queue on the code before
 * it. A deferred step runs the comparison again, read only; a difference fails it, so the cleanup never
 * runs. The cleanup drops the old columns and then the agreements' tables. It names the old names as plain
 * strings. Run again, it finds nothing left to move and writes no second entry.
 */

declare(strict_types=1);

use App\Contracts\ActorContext;
use App\Contracts\HasDeferredSteps;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Services\Audit\AuditPath;
use App\Services\Purchases\PurchaseDetailsStore;
use App\Support\Api\ResponseWriter;
use App\Support\Audit\Actor;
use App\Support\Database\DeferredStep;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration implements HasDeferredSteps
{
    /** What the trail names as the cause. */
    private const string CAUSE = 'migration:agreementsToDocuments';

    /** The migration's name, which its entry is filed under. */
    private const string NAME = '2026_11_19_676101_move_agreements_into_documents';

    /** The hooks of agreements that carry an agreement's key. */
    private const array HOOKS = ['agreement.signed', 'agreement.versionPublished', 'agreement.signAgainDue'];

    /** The operations removed, with what takes the place of each. */
    private const array REMOVED = [
        'listAgreements' => 'listDocuments with signing=true',
        'createAgreement' => 'createDocument, then setDocumentSigning',
        'changeAgreement' => 'setDocumentSigning, and publishDocumentVersion for a new name',
        'publishAgreementVersion' => 'publishDocumentVersion',
        'readAgreementVersion' => 'readDocumentVersion',
    ];

    /**
     * The operations whose kept answers are removed beside those of the operations removed: every operation
     * that keeps its answers and whose answer names an agreement, a document or a version of one, each of
     * which changed shape.
     */
    private const array KEPT_ANSWERS = [
        'acceptWaitlistOffer',
        'cancelEvent',
        'completePurchase',
        'createDocument',
        'createEvent',
        'createEventWalkInCode',
        'createPerson',
        'createPersonSignatureRequest',
        'createSignatureRequest',
        'publishDocumentVersion',
        'publishEvent',
        'recordPaperSignature',
        'repeatEvent',
        'scheduleClass',
        'signAgreement',
        'signPurchaseAgreement',
        'signSignatureRequestAgreement',
        'startEventPurchase',
        'startItemPurchase',
        'startMembershipPurchase',
        'submitEventAttendance',
    ];

    /**
     * Refuse while a job waits, then move the agreements into the documents, point every signature, request
     * and claim at them, write the document's id where a key was kept, compare, and write the entry.
     *
     * @throws RuntimeException While a job waits, when an agreement's or a version's id is a document's already,
     *                          or when a signature would point at another text or a document at other terms.
     */
    public function up(): void
    {
        $waiting = (int) DB::scalar('SELECT count(*) FROM jobs');
        if ($waiting > 0) {
            throw new RuntimeException("The job queue holds {$waiting} job(s), which name agreements by the names this migration retires. Let the workers empty the queue on the code before it, then upgrade again.");
        }
        $failed = (int) DB::scalar("SELECT count(*) FROM failed_jobs WHERE payload ~ 'Agreements\\\\+Agreement(Version|Book)?[^A-Za-z]'");
        if ($failed > 0) {
            throw new RuntimeException("The table of failed jobs holds {$failed} job(s) that name a class of agreements the code no longer has. Retry or forget them on the code before this migration, then upgrade again.");
        }

        DB::transaction(function (): void {
            $first = ! $this->hasColumn('document_versions', 'body_format');
            if ($first && $this->hasTable('agreements')) {
                $this->refuseTakenIds();
            }
            $this->addColumns();
            $keys = [];
            if ($this->hasTable('agreements')) {
                $this->moveAgreements();
                $this->pointReferences();
                $keys = $this->idsByKey();
                $this->rewriteKeptKeys($keys);
                self::compare(DB::connection());
                $this->compareTerms();
            }
            $this->requireColumns();
            DB::table('idempotency_keys')->whereIn('operation_id', [...array_keys(self::REMOVED), ...self::KEPT_ANSWERS])->delete();
            DB::statement('DELETE FROM cache');

            $renamed = [
                'table.agreements' => ['agreements', 'documents'],
                'table.agreement_versions' => ['agreement_versions', 'document_versions'],
                'recordType.agreement' => ['agreement', 'document'],
                'recordType.agreementVersion' => ['agreementVersion', 'documentVersion'],
                'column.agreement_signatures.agreement_version_id' => ['agreement_signatures.agreement_version_id', 'agreement_signatures.document_version_id'],
                'column.signature_requests.agreement_id' => ['signature_requests.agreement_id', 'signature_requests.document_id'],
                'column.agreement_announcements.agreement_id' => ['agreement_announcements.agreement_id', 'agreement_announcements.document_id'],
            ];
            foreach (self::REMOVED as $old => $new) {
                $renamed["operation.{$old}"] = [$old, $new];
            }
            foreach ($keys as $key => $id) {
                $renamed["agreement.{$key}"] = [$key, $id];
            }
            $system = new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::CAUSE);
            app(ActorContext::class)->actingAs($system, static fn (): bool => app(AuditPath::class)->recordRename(self::NAME, $renamed));
        });
    }

    /**
     * The comparison again, read only, after the upgrade: a difference fails it, so the cleanup never runs.
     *
     * @return list<DeferredStep>
     */
    #[Override]
    public function deferredSteps(): array
    {
        return [
            DeferredStep::closure('Compare every signature\'s text in the agreements with its text in the documents', static function (ConnectionInterface $connection): void {
                self::compare($connection);
            }),
        ];
    }

    /**
     * Drop the old references, then the agreements' tables, each where it is there.
     */
    #[Override]
    public function cleanup(): void
    {
        DB::statement('ALTER TABLE agreement_signatures DROP COLUMN IF EXISTS agreement_version_id');
        DB::statement('ALTER TABLE signature_requests DROP COLUMN IF EXISTS agreement_id');
        DB::statement('ALTER TABLE agreement_announcements DROP COLUMN IF EXISTS agreement_id');
        DB::statement('DROP TABLE IF EXISTS agreement_versions');
        DB::statement('DROP TABLE IF EXISTS agreements');
    }

    /**
     * Compare, for every signature given against a version of an agreement, the agreement's public id, the
     * version's number and its text with the document's public id, the document version's number and its
     * body, byte for byte, in one statement. Where the agreements' tables are gone there is nothing left
     * to compare.
     *
     * @param  ConnectionInterface  $connection  The database.
     *
     * @throws RuntimeException When one signature differs, naming how many and the first.
     */
    private static function compare(ConnectionInterface $connection): void
    {
        $there = $connection->scalar("SELECT count(*) FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = 'agreement_signatures' AND column_name = 'agreement_version_id'");
        if ((int) $there === 0 || $connection->scalar("SELECT to_regclass('agreements')") === null) {
            return;
        }
        $found = $connection->selectOne(<<<'SQL'
            SELECT count(*) AS differ, (array_agg(s.public_id ORDER BY s.id))[1] AS first
            FROM agreement_signatures s
            LEFT JOIN agreement_versions av ON av.id = s.agreement_version_id
            LEFT JOIN agreements a ON a.id = av.agreement_id
            LEFT JOIN document_versions dv ON dv.id = s.document_version_id
            LEFT JOIN documents d ON d.id = dv.document_id
            WHERE s.agreement_version_id IS NOT NULL
              AND (a.public_id IS NULL OR d.public_id IS NULL
                OR a.public_id IS DISTINCT FROM d.public_id
                OR av.number IS DISTINCT FROM dv.number
                OR convert_to(av.text, 'UTF8') IS DISTINCT FROM convert_to(dv.body, 'UTF8'))
            SQL);
        $differ = (int) ($found->differ ?? 0);
        if ($differ > 0) {
            throw new RuntimeException("{$differ} signature(s) would point at another agreement, version or text than they were signed against, the first {$found->first}. Nothing was moved.");
        }
    }

    /**
     * Refuse, before anything is written, where a document or a document version holds already the public id of
     * an agreement or of one of its versions: the move would attach the versions to a document it did not make.
     *
     * @throws RuntimeException When one is taken, saying how many.
     */
    private function refuseTakenIds(): void
    {
        $taken = (int) DB::scalar('SELECT (SELECT count(*) FROM agreements a JOIN documents d ON d.public_id = a.public_id) + (SELECT count(*) FROM agreement_versions av JOIN document_versions dv ON dv.public_id = av.public_id)');
        if ($taken > 0) {
            throw new RuntimeException("{$taken} id(s) of agreements or their versions are held by documents already. Nothing was moved.");
        }
    }

    /**
     * Compare each agreement with the document made from it: signing on, the same day it holds memberships from
     * and the same days a signature counts, and each version's day to sign again by the same, in one statement
     * for the agreements and one for the versions. Run in the move alone, since an admin may change the terms
     * once it is done.
     *
     * @throws RuntimeException When one differs, saying how many.
     */
    private function compareTerms(): void
    {
        $differ = (int) DB::scalar(<<<'SQL'
            SELECT (SELECT count(*) FROM agreements a LEFT JOIN documents d ON d.public_id = a.public_id
                    WHERE d.id IS NULL OR NOT d.signing OR d.retired_at IS NOT NULL
                       OR d.signing_holds_memberships_from IS DISTINCT FROM a.holds_memberships_from
                       OR d.signing_lifetime_days IS DISTINCT FROM a.signature_lifetime_days)
                 + (SELECT count(*) FROM agreement_versions av LEFT JOIN document_versions dv ON dv.public_id = av.public_id
                    WHERE dv.id IS NULL OR dv.sign_again_by IS DISTINCT FROM av.sign_again_by)
            SQL);
        if ($differ > 0) {
            throw new RuntimeException("{$differ} agreement(s) or version(s) would stand on other terms in the documents. Nothing was moved.");
        }
    }

    /**
     * Add the versions' body format and the new references, each empty, where they are not there yet.
     */
    private function addColumns(): void
    {
        if (! $this->hasColumn('document_versions', 'body_format')) {
            DB::statement('ALTER TABLE document_versions ADD COLUMN body_format text');
        }
        DB::statement("UPDATE document_versions SET body_format = 'marks' WHERE body_format IS NULL");
        foreach ([['agreement_signatures', 'document_version_id', 'document_versions'], ['signature_requests', 'document_id', 'documents'], ['agreement_announcements', 'document_id', 'documents']] as [$table, $column, $to]) {
            if (! $this->hasColumn($table, $column)) {
                DB::statement("ALTER TABLE {$table} ADD COLUMN {$column} bigint");
                DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$table}_{$column}_foreign FOREIGN KEY ({$column}) REFERENCES {$to} (id)");
            }
        }
    }

    /**
     * Make a document of each agreement not made one yet, and a document version of each of its versions.
     */
    private function moveAgreements(): void
    {
        DB::statement(<<<'SQL'
            INSERT INTO documents (public_id, retired_at, created_at, updated_at, audience_set, audience_record, in_menu, signing, signing_holds_memberships_from, signing_lifetime_days)
            SELECT a.public_id, NULL, a.created_at, a.updated_at, NULL, NULL, false, true, a.holds_memberships_from, a.signature_lifetime_days
            FROM agreements a
            WHERE NOT EXISTS (SELECT 1 FROM documents d WHERE d.public_id = a.public_id)
            ORDER BY a.id
            SQL);
        DB::statement(<<<'SQL'
            INSERT INTO document_versions (public_id, document_id, number, title, body, body_format, sign_again_by, made_by_person_id, made_by_integration_key_id, created_at, updated_at)
            SELECT av.public_id, d.id, av.number, a.name, av.text, 'plain', av.sign_again_by, NULL, NULL, av.takes_effect_at, av.takes_effect_at
            FROM agreement_versions av
            JOIN agreements a ON a.id = av.agreement_id
            JOIN documents d ON d.public_id = a.public_id
            WHERE NOT EXISTS (SELECT 1 FROM document_versions dv WHERE dv.public_id = av.public_id)
            ORDER BY av.id
            SQL);
    }

    /**
     * Point each signature at the document version made from its version, and each request and claim at
     * the document made from its agreement.
     */
    private function pointReferences(): void
    {
        DB::statement(<<<'SQL'
            UPDATE agreement_signatures s SET document_version_id = dv.id
            FROM agreement_versions av, document_versions dv
            WHERE av.id = s.agreement_version_id AND dv.public_id = av.public_id AND s.document_version_id IS NULL
            SQL);
        foreach (['signature_requests', 'agreement_announcements'] as $table) {
            if ($this->hasColumn($table, 'agreement_id')) {
                DB::statement(<<<SQL
                    UPDATE {$table} t SET document_id = d.id
                    FROM agreements a, documents d
                    WHERE a.id = t.agreement_id AND d.public_id = a.public_id AND t.document_id IS NULL
                    SQL);
            }
        }
    }

    /**
     * Each agreement's key, with the public id of the document made from it.
     *
     * @return array<string, string>
     */
    private function idsByKey(): array
    {
        $ids = [];
        foreach (DB::table('agreements')->orderBy('key')->get(['key', 'public_id']) as $row) {
            /** @var object{key: string, public_id: string} $row */
            $ids[$row->key] = $row->public_id;
        }

        return $ids;
    }

    /**
     * Write the document's id wherever an agreement's key is kept as a value.
     *
     * @param  array<string, string>  $ids  Each agreement's key, with its document's id.
     */
    private function rewriteKeptKeys(array $ids): void
    {
        $setting = DB::table('settings')->where('name', 'eventWaiverAgreement')->whereNotNull('value')->first(['id', 'value']);
        /** @var ?object{id: int, value: string} $setting */
        if ($setting !== null) {
            $key = json_decode($setting->value, true, 512, JSON_THROW_ON_ERROR);
            $id = is_string($key) ? ($ids[$key] ?? (in_array($key, $ids, true) ? $key : '')) : '';
            DB::table('settings')->where('id', $setting->id)->update(['value' => json_encode($id, JSON_THROW_ON_ERROR)]);
        }

        $names = implode(', ', array_map(static fn (string $name): string => "'{$name}'", self::HOOKS));
        $waiting = DB::select(<<<SQL
            SELECT hd.id, hd.body, h.facts->>'agreementKey' AS agreement_key
            FROM hook_deliveries hd JOIN hook_outbox h ON h.id = hd.hook_outbox_id
            WHERE hd.state = 'waiting' AND h.name IN ({$names}) AND h.facts->>'agreementKey' IS NOT NULL
            ORDER BY hd.id
            SQL);
        foreach ($waiting as $delivery) {
            /** @var object{id: int, body: string, agreement_key: string} $delivery */
            $body = json_decode($delivery->body, false, 512, JSON_THROW_ON_ERROR);
            if (! $body instanceof stdClass) {
                continue;
            }
            $named = isset($body->ids) && $body->ids instanceof stdClass ? $body->ids : new stdClass;
            if (isset($ids[$delivery->agreement_key])) {
                $named->documentId = $ids[$delivery->agreement_key];
            }
            $body->ids = $named;
            if (isset($body->facts) && $body->facts instanceof stdClass) {
                unset($body->facts->agreementKey);
            }
            DB::table('hook_deliveries')->where('id', $delivery->id)->update(['body' => json_encode($body, ResponseWriter::JSON_FLAGS)]);
        }
        DB::update(<<<SQL
            UPDATE hook_outbox h SET ids = h.ids || jsonb_build_object('documentId', a.public_id), facts = h.facts - 'agreementKey'
            FROM agreements a
            WHERE h.fanned_out_at IS NULL AND h.name IN ({$names}) AND a.key = h.facts->>'agreementKey'
            SQL);
        DB::update("UPDATE hook_outbox SET facts = facts - 'agreementKey' WHERE fanned_out_at IS NULL AND name IN ({$names}) AND facts->>'agreementKey' IS NOT NULL");

        $byKey = static fn (mixed $key): ?string => is_string($key) ? ($ids[$key] ?? null) : null;
        app(PurchaseDetailsStore::class)->rewriteEach(static function (array $kept) use ($byKey): ?array {
            $changed = false;
            foreach (is_array($kept['signatures'] ?? null) ? $kept['signatures'] : [] as $index => $signature) {
                if (is_array($signature) && array_key_exists('agreementKey', $signature)) {
                    $id = $byKey($signature['agreementKey']);
                    unset($signature['agreementKey']);
                    $kept['signatures'][$index] = ['documentId' => $id ?? '', ...$signature];
                    $changed = true;
                }
            }
            if (is_array($kept['typed'] ?? null) && array_key_exists('agreementKeys', $kept['typed'])) {
                $keys = is_array($kept['typed']['agreementKeys']) ? $kept['typed']['agreementKeys'] : [];
                unset($kept['typed']['agreementKeys']);
                $kept['typed']['documentIds'] = array_values(array_filter(array_map($byKey, $keys), is_string(...)));
                $changed = true;
            }

            return $changed ? $kept : null;
        });
    }

    /**
     * Require the body format and the new references, hold them with their check and their indexes, and let
     * the old references be empty.
     */
    private function requireColumns(): void
    {
        DB::statement('ALTER TABLE document_versions ALTER COLUMN body_format SET NOT NULL');
        DB::statement('ALTER TABLE document_versions DROP CONSTRAINT IF EXISTS document_versions_body_format_known');
        DB::statement("ALTER TABLE document_versions ADD CONSTRAINT document_versions_body_format_known CHECK (body_format IN ('marks', 'plain'))");
        DB::statement('ALTER TABLE agreement_signatures ALTER COLUMN document_version_id SET NOT NULL');
        DB::statement('CREATE INDEX IF NOT EXISTS agreement_signatures_document_version_id_index ON agreement_signatures (document_version_id)');
        DB::statement('ALTER TABLE signature_requests ALTER COLUMN document_id SET NOT NULL');
        DB::statement('CREATE INDEX IF NOT EXISTS signature_requests_person_id_document_id_delivery_index ON signature_requests (person_id, document_id, delivery)');
        DB::statement('ALTER TABLE agreement_announcements ALTER COLUMN document_id SET NOT NULL');
        DB::statement('ALTER TABLE agreement_announcements DROP CONSTRAINT IF EXISTS agreement_announcements_person_document_day_moment_unique');
        DB::statement('ALTER TABLE agreement_announcements ADD CONSTRAINT agreement_announcements_person_document_day_moment_unique UNIQUE (person_id, document_id, sign_again_by, moment)');
        foreach ([['agreement_signatures', 'agreement_version_id'], ['signature_requests', 'agreement_id'], ['agreement_announcements', 'agreement_id']] as [$table, $column]) {
            if ($this->hasColumn($table, $column)) {
                DB::statement("ALTER TABLE {$table} ALTER COLUMN {$column} DROP NOT NULL");
            }
        }
    }

    /**
     * Whether a table is there.
     *
     * @param  string  $table  The table.
     */
    private function hasTable(string $table): bool
    {
        return DB::scalar('SELECT to_regclass(?)', [$table]) !== null;
    }

    /**
     * Whether a table has a column.
     *
     * @param  string  $table  The table.
     * @param  string  $column  The column.
     */
    private function hasColumn(string $table, string $column): bool
    {
        return DB::table('information_schema.columns')->where('table_schema', DB::raw('current_schema()'))->where('table_name', $table)->where('column_name', $column)->exists();
    }
};
