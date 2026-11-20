<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Contracts\Access\AccessAgreements;
use App\Contracts\ActorContext;
use App\Contracts\Agreements\Agreements;
use App\Enums\Access\WaiverStatus;
use App\Enums\Agreements\AgreementSigner;
use App\Enums\Agreements\AgreementSigningPlace;
use App\Enums\DeferredRunOutcome;
use App\Enums\WorkingTable;
use App\Http\Resources\Agreements\AgreementSignature as AgreementSignatureAnswer;
use App\Http\Resources\Agreements\PersonAgreementList;
use App\Models\Agreements\AgreementSignature;
use App\Models\Documents\Document;
use App\Models\Documents\DocumentVersion;
use App\Models\People\Person;
use App\Models\Purchases\Purchase;
use App\Services\Agreements\AgreementDocuments;
use App\Services\Agreements\AgreementSignatures;
use App\Services\Agreements\PersonAgreementsInclude;
use App\Services\Audit\AuditChainVerifier;
use App\Services\Audit\MigrationWindow;
use App\Services\Audit\WorkingStore;
use App\Services\Database\DeferredStepRunner;
use App\Services\Memberships\MembershipDays;
use App\Services\Purchases\PurchaseDetailsStore;
use App\Services\Settings\StoredSettings;
use App\Support\Agreements\SignatureToRecord;
use App\Support\Api\PageRequest;
use App\Support\Secrets\Keyring;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Database\MigratesAnOlderSchema;
use Tests\Support\FakeActorContext;
use Tests\TestCase;
use Tests\TestRun;

/**
 * The migration that moves the agreements into the documents (database/migrations/2026_11_19_676101_move_agreements_into_documents.php,
 * docs/design.md CNT-7, AGR-1 to AGR-8, OPS-11), run on a database that holds agreements: a scratch database is
 * made from every migration before it, on the code of today, in an organization behind UTC, and holds, written
 * by plain statements since no code writes the old shape any more, a waiver of two versions whose second keeps a
 * day to sign again by, a member agreement that holds memberships, an agreement whose signatures run out, and a
 * signature of every type: typed while joining and while registering, in the portal, on a screen handed over, at
 * a door by a code and by an emailed link, at onboarding, on paper with a scan, both parts of two minors on paper
 * (a guardian on record, and one not on record), a guardian's for a child in the portal, a minor's own, a voided
 * one, one run out, one of the first version before the day and one recorded on paper after it; a request open
 * and one spent, a claim of who was told to sign again, a purchase not yet completed with a kept signature, the
 * setting that names the waiver, a hook not yet sent of each of the three hooks of agreements and a delivery
 * waiting, and kept answers.
 *
 * Before the migration every row of the signatures, voids, scans, requests and audit entries is read by
 * statements, and each person's answers at the stopped clock are written here by hand from the rule. After it,
 * every row is equal, column for column, but the new reference, which names the same number and the same text;
 * every answer is given; the purchase completed afterwards gives its person the signature of the version current
 * when it was signed; the setting, the hooks and the kept signature name the document's id; the trail holds the
 * one entry and no other changed; the kept answers of the operations that changed are gone and another's stays.
 * The deferred step fails on a difference made after the move, so the cleanup does not run; mended, the step and
 * the cleanup run, and run twice they change nothing, and every answer is the same after the cleanup.
 *
 * A second case changes a version's text by one byte before the migration, which throws and leaves every table as
 * it was; a third shows the migration refusing while a job waits or a failed job names an agreement's class.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class AgreementsToDocumentsMigrationTest extends TestCase
{
    use MigratesAnOlderSchema;

    /** The migration under test, by its file name. */
    private const string MIGRATION = '2026_11_19_676101_move_agreements_into_documents.php';

    /** The organization's time zone, behind UTC with no summer time. */
    private const string ZONE = 'Pacific/Honolulu';

    /** The waiver's first text, with a line of its own. */
    private const string WAIVER_ONE = "I take part at my own risk.\nI follow the rules of the shop.\n";

    /** The waiver's second text. */
    private const string WAIVER_TWO = "I take part at my own risk.\nI follow the rules of the shop and wear what a tool asks for.\n";

    /** The moment the clock is stopped at, taken from the clock once and kept, a whole second in the evening UTC. */
    private ?CarbonImmutable $stopped = null;

    #[Group('slow')]
    public function test_every_signature_and_answer_is_as_it_was_after_the_move_the_deferred_step_and_the_cleanup(): void
    {
        $this->travelTo($this->stoppedAt());
        $this->inScratchDatabase(function (): void {
            $ids = $this->writeOldRows();
            $before = $this->recorded();
            $entries = DB::select('SELECT * FROM audit_entries ORDER BY id');
            $last = (int) (end($entries)->id ?? 0);

            $this->migrate([database_path('migrations/'.self::MIGRATION)]);

            $this->assertRowsKept($before, $ids);
            $this->assertAnswers($ids);
            $this->assertKeysMoved($ids);
            $new = DB::select('SELECT * FROM audit_entries WHERE id > ? ORDER BY id', [$last]);
            $this->assertCount(1, $new, 'The move writes one entry.');
            $this->assertSame(['change', 'updated', 'system', 'migration:agreementsToDocuments', 'databaseMigration', $this->migrationName()], [$new[0]->type, $new[0]->action, $new[0]->actor_type, $new[0]->cause, $new[0]->record_type, $new[0]->record_public_id]);
            $named = [];
            foreach (json_decode((string) $new[0]->changes, true) as $change) {
                $named[$change['field']] = [$change['before'], $change['after']];
            }
            $this->assertSame(['agreements', 'documents'], $named['table.agreements']);
            $this->assertSame(['agreement', 'document'], $named['recordType.agreement']);
            $this->assertSame(['readAgreementVersion', 'readDocumentVersion'], $named['operation.readAgreementVersion']);
            $this->assertSame(['liabilityWaiver', $ids['waiver']], $named['agreement.liabilityWaiver']);
            $this->assertEquals($entries, DB::select('SELECT * FROM audit_entries WHERE id <= ? ORDER BY id', [$last]), 'No entry written before differs.');
            $this->assertSame(['readEvent'], DB::table('idempotency_keys')->where('key', 'like', 'kept-%')->pluck('operation_id')->all(), 'Only the other operation\'s kept answer is still there.');

            // A difference made after the move fails the deferred step, and the cleanup does not run.
            $runner = $this->app->make(DeferredStepRunner::class);
            $firstVersion = (int) DB::table('document_versions')->where('public_id', 'WaiverVersionOne000001')->value('id');
            $this->window(static fn (): int => DB::update("UPDATE document_versions SET body = body || 'x' WHERE id = ?", [$firstVersion]));
            $this->assertSame(DeferredRunOutcome::Failed, $runner->run($this->migrationName(), true)->outcome);
            $this->assertNotNull(DB::scalar("SELECT to_regclass('agreements')"), 'The cleanup did not run.');
            $this->window(static fn (): int => DB::update('UPDATE document_versions SET body = left(body, -1) WHERE id = ?', [$firstVersion]));

            $this->assertSame(DeferredRunOutcome::Finished, $runner->run($this->migrationName(), true)->outcome);
            $this->assertNull(DB::scalar("SELECT to_regclass('agreements')"));
            $this->assertNull(DB::scalar("SELECT to_regclass('agreement_versions')"));
            $this->assertFalse(DB::getSchemaBuilder()->hasColumn('agreement_signatures', 'agreement_version_id'));
            $this->assertFalse(DB::getSchemaBuilder()->hasColumn('signature_requests', 'agreement_id'));
            $this->assertFalse(DB::getSchemaBuilder()->hasColumn('agreement_announcements', 'agreement_id'));
            $after = $this->recorded();
            $this->assertNotSame(DeferredRunOutcome::Failed, $runner->run($this->migrationName(), true, true)->outcome, 'Run again, the step and the cleanup change nothing.');
            $this->assertEquals($after, $this->recorded());
            $this->assertAnswers($ids);

            $this->completeKeptPurchase($ids);
            $verdict = $this->app->make(AuditChainVerifier::class)->verify();
            $this->assertNull($verdict->brokenAt, (string) $verdict->reason);
        });
    }

    #[Group('slow')]
    public function test_an_id_taken_a_text_changed_by_one_byte_or_other_terms_stop_the_whole_move_and_leave_every_table_as_it_was(): void
    {
        $this->travelTo($this->stoppedAt());
        $this->inScratchDatabase(function (): void {
            $ids = $this->writeOldRows();
            $tables = ['documents', 'document_versions', 'agreements', 'agreement_versions', 'agreement_signatures', 'signature_requests', 'agreement_announcements', 'settings', 'hook_outbox', 'hook_deliveries', 'idempotency_keys', 'audit_entries'];
            $read = static function () use ($tables): array {
                $rows = [];
                foreach ($tables as $table) {
                    $rows[$table] = DB::table($table)->orderBy(DB::getSchemaBuilder()->hasColumn($table, 'id') ? 'id' : 'purchase_id')->get()->all();
                }

                return $rows;
            };

            // A document holds the waiver's id already: refused before anything is written.
            $taken = $this->window(function () use ($ids): int {
                $now = $this->now();

                return DB::table('documents')->insertGetId(['public_id' => $ids['waiver'], 'retired_at' => null, 'audience_set' => null, 'audience_record' => null, 'in_menu' => false, 'signing' => false, 'created_at' => $now, 'updated_at' => $now]);
            });
            $this->assertStoppedWhole($read, '/1 id\(s\) of agreements or their versions are held by documents already\. Nothing was moved\./');
            $this->window(static fn (): int => DB::table('documents')->where('id', $taken)->delete());

            // The first version's text changes by one byte on its way into the documents.
            $this->window(static function (): void {
                DB::statement("CREATE FUNCTION test_one_byte_more() RETURNS trigger AS \$\$ BEGIN IF NEW.public_id = 'WaiverVersionOne000001' THEN NEW.body := NEW.body || '!'; END IF; RETURN NEW; END \$\$ LANGUAGE plpgsql");
                DB::statement('CREATE TRIGGER test_one_byte_more BEFORE INSERT ON document_versions FOR EACH ROW EXECUTE FUNCTION test_one_byte_more()');
            });
            $this->assertStoppedWhole($read, '/\d+ signature\(s\) would point at another agreement, version or text than they were signed against, the first Signature\d{13}\. Nothing was moved\./');
            $this->window(static fn (): bool => DB::statement('DROP TRIGGER test_one_byte_more ON document_versions'));

            // The waiver's signatures come to run out on their way into the documents.
            $this->window(static function (): void {
                DB::statement("CREATE FUNCTION test_other_terms() RETURNS trigger AS \$\$ BEGIN IF NEW.public_id = 'WaiverAgreement0000001' THEN NEW.signing_lifetime_days := 7; END IF; RETURN NEW; END \$\$ LANGUAGE plpgsql");
                DB::statement('CREATE TRIGGER test_other_terms BEFORE INSERT ON documents FOR EACH ROW EXECUTE FUNCTION test_other_terms()');
            });
            $this->assertStoppedWhole($read, '/1 agreement\(s\) or version\(s\) would stand on other terms in the documents\. Nothing was moved\./');
        });
    }

    /**
     * Run the migration and hold that it threw with the words given and left every table as it was.
     *
     * @param  \Closure(): array<string, array<array-key, mixed>>  $read  Reads every table.
     * @param  string  $words  A pattern of what it says.
     */
    private function assertStoppedWhole(\Closure $read, string $words): void
    {
        $before = $read();
        try {
            $this->migrate([database_path('migrations/'.self::MIGRATION)]);
            $this->fail('The move ran.');
        } catch (\RuntimeException $refused) {
            $this->assertMatchesRegularExpression($words, $refused->getMessage());
        }
        $this->assertEquals($before, $read(), 'Every table is as it was.');
        $this->assertFalse(DB::getSchemaBuilder()->hasColumn('agreement_signatures', 'document_version_id'));
        $this->assertFalse(DB::getSchemaBuilder()->hasColumn('document_versions', 'body_format'));
    }

    public function test_it_refuses_while_a_job_waits_or_a_failed_job_names_a_class_of_agreements(): void
    {
        $window = $this->app->make(MigrationWindow::class);
        DB::beginTransaction();
        try {
            $waiting = (int) DB::scalar('SELECT count(*) FROM jobs') + 1;
            $window->during(static fn (): bool => DB::table('jobs')->insert(['queue' => 'default', 'payload' => '{"displayName":"Work"}', 'attempts' => 0, 'available_at' => 0, 'created_at' => 0]));
            $this->assertRefused("holds {$waiting} job(s)");
            $window->during(static fn (): int => DB::table('jobs')->delete());
            $window->during(static fn (): bool => DB::table('failed_jobs')->insert(['uuid' => bin2hex(random_bytes(16)), 'connection' => 'database', 'queue' => 'default', 'payload' => '{"data":{"command":"O:37:\"App\\\\Models\\\\Agreements\\\\AgreementVersion\":0:{}"}}', 'exception' => 'Gone.', 'failed_at' => now()]));
            $this->assertRefused('failed jobs holds 1 job(s)');
            $this->assertTrue(DB::getSchemaBuilder()->hasColumn('agreement_signatures', 'document_version_id'));
        } finally {
            DB::rollBack();
        }
    }

    /**
     * Run the migration's body and hold that it refuses with words that say so.
     *
     * @param  string  $words  What the refusal says.
     */
    private function assertRefused(string $words): void
    {
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                (require database_path('migrations/'.self::MIGRATION))->up();
            });
            $this->fail('The migration ran while it should refuse.');
        } catch (\RuntimeException $refused) {
            $this->assertStringContainsString($words, $refused->getMessage());
        }
    }

    /**
     * Every row of the signatures, the voids, the scans, the requests and the claims, as statements read them,
     * by their tables.
     *
     * @return array<string, list<array<array-key, mixed>>>
     */
    private function recorded(): array
    {
        $read = [];
        foreach (['agreement_signatures', 'agreement_signature_voids', 'signature_requests', 'agreement_announcements'] as $table) {
            $read[$table] = array_values(array_map(static fn (\stdClass $row): array => (array) $row, DB::table($table)->orderBy('id')->get()->all()));
        }
        $read['scans'] = array_values(array_map(static fn (\stdClass $row): array => (array) $row, DB::table('stored_files')->where('purpose', 'agreementSignatureScan')->orderBy('id')->get()->all()));

        return $read;
    }

    /**
     * Hold that every row recorded before is the same after, column for column, but the new reference, and
     * that each new reference names the agreement, the number and the text the old one named.
     *
     * @param  array<string, list<array<array-key, mixed>>>  $before  The rows before.
     * @param  array<string, int|string>  $ids  What was written.
     */
    private function assertRowsKept(array $before, array $ids): void
    {
        $after = $this->recorded();
        $drop = static fn (array $rows, string $column): array => array_map(static function (array $row) use ($column): array {
            unset($row[$column]);

            return $row;
        }, $rows);
        $this->assertEquals($before['agreement_signatures'], $drop($after['agreement_signatures'], 'document_version_id'), 'Every signature is as it was but its new reference.');
        $this->assertEquals($before['agreement_signature_voids'], $after['agreement_signature_voids']);
        $this->assertEquals($before['scans'], $after['scans']);
        $this->assertEquals($before['signature_requests'], $drop($after['signature_requests'], 'document_id'));
        $this->assertEquals($before['agreement_announcements'], $drop($after['agreement_announcements'], 'document_id'));

        $pairs = DB::select(<<<'SQL'
            SELECT a.public_id AS old_agreement, av.number AS old_number, av.text AS old_text, d.public_id AS agreement, dv.number, dv.body, dv.body_format, dv.title, a.name
            FROM agreement_signatures s
            JOIN agreement_versions av ON av.id = s.agreement_version_id JOIN agreements a ON a.id = av.agreement_id
            JOIN document_versions dv ON dv.id = s.document_version_id JOIN documents d ON d.id = dv.document_id
            ORDER BY s.id
            SQL);
        $this->assertCount(count($before['agreement_signatures']), $pairs);
        foreach ($pairs as $pair) {
            $this->assertSame([$pair->old_agreement, $pair->old_number, $pair->old_text, $pair->name, 'plain'], [$pair->agreement, $pair->number, $pair->body, $pair->title, $pair->body_format]);
        }
        $waiver = DB::table('documents')->where('public_id', $ids['waiver'])->first();
        $this->assertNotNull($waiver);
        $this->assertSame([true, false, null, null, null], [$waiver->signing, $waiver->in_menu, $waiver->audience_set, $waiver->retired_at, $waiver->signing_lifetime_days]);
        $this->assertSame([null, $this->day(-80)], array_values((array) DB::table('documents')->where('public_id', $ids['member'])->first(['signing_lifetime_days', 'signing_holds_memberships_from'])));
        $this->assertSame(30, DB::table('documents')->where('public_id', $ids['lasting'])->value('signing_lifetime_days'));
        $this->assertSame([[1, null], [2, $this->day(-5)]], DB::table('document_versions')->where('document_id', $waiver->id)->orderBy('number')->get(['number', 'sign_again_by'])->map(static fn (\stdClass $row): array => [$row->number, $row->sign_again_by])->all());
        $this->assertSame([], DB::table('document_versions')->whereNull('body_format')->pluck('id')->all());
        foreach (['open' => 'waiver', 'spent' => 'waiver'] as $request => $agreement) {
            $this->assertSame($ids[$agreement], DB::table('signature_requests')->join('documents', 'documents.id', '=', 'signature_requests.document_id')->where('signature_requests.public_id', $ids[$request])->value('documents.public_id'));
        }
        $this->assertSame($ids['waiver'], DB::table('agreement_announcements')->join('documents', 'documents.id', '=', 'agreement_announcements.document_id')->value('documents.public_id'));
    }

    /**
     * Hold each person's answers at the stopped clock, written by hand from the rule (AGR-3, AGR-8): who is
     * current in each agreement, who still signs it, whether each signature counts, the day to sign again by,
     * the door's answer, what joining asks, and the parts a check-in waits on.
     *
     * @param  array<string, int|string>  $ids  What was written.
     */
    private function assertAnswers(array $ids): void
    {
        $this->app->make(StoredSettings::class)->refresh();
        $now = $this->app->make(MembershipDays::class)->now();
        $agreements = $this->app->make(Agreements::class);
        $signatures = $this->app->make(AgreementSignatures::class);
        $found = $this->app->make(AgreementDocuments::class);
        $waiver = $found->find((string) $ids['waiver']);
        $member = $found->find((string) $ids['member']);
        $lasting = $found->find((string) $ids['lasting']);
        $this->assertInstanceOf(Document::class, $waiver);
        $this->assertInstanceOf(Document::class, $member);
        $this->assertInstanceOf(Document::class, $lasting);
        $person = fn (string $who): Person => (new Person)->newQuery()->whereKey((int) $ids[$who])->firstOrFail();

        $expected = [
            'joined' => false, 'registered' => true, 'portal' => true, 'handedOver' => true, 'doorCode' => true, 'doorLink' => true,
            'onboarded' => true, 'paperAdult' => true, 'paperAfterDay' => false, 'minorOnRecord' => true, 'minorNotOnRecord' => true,
            'childOfGuardian' => false, 'minorOwn' => false, 'voided' => false, 'beforeDay' => false,
        ];
        $people = [];
        foreach ($expected as $who => $current) {
            $this->assertSame($current, $agreements->isCurrent($person($who), $waiver, $now), "{$who} in the waiver.");
            $people[] = $person($who);
        }
        $each = $agreements->currentOfEach($people, $waiver, $now);
        $this->assertSame(array_values($expected), array_map(static fn (Person $one): bool => $each[$one->id], $people));
        $this->assertTrue($agreements->isCurrent($person('joined'), $member, $now));
        $this->assertFalse($agreements->isCurrent($person('runOut'), $lasting, $now), 'A signature 40 days old runs out at 30.');
        $this->assertTrue($agreements->isCurrent($person('lastingRecent'), $lasting, $now));
        $this->assertTrue($agreements->isCurrent($person('beforeDay'), $waiver, $now->modify('-8 days')), 'Before the day, the first version still counts.');

        $this->assertSame([], $agreements->stillToSign($person('joined'), $now), 'Joining asks nothing of a member current in the member agreement.');
        $this->assertSame([[(int) $member->id, 1]], array_map(static fn (DocumentVersion $version): array => [$version->document_id, $version->number], $agreements->stillToSign($person('portal'), $now)));

        $parts = $signatures->partsOfEach([[$person('childOfGuardian'), $waiver], [$person('minorOwn'), $waiver], [$person('minorOnRecord'), $waiver], [$person('portal'), $waiver]], $now);
        $words = static fn (array $signers): array => array_map(static fn (AgreementSigner $part): string => $part->value, $signers);
        $this->assertSame(['person'], $words($parts[0]['stillToSign']), 'A guardian signed for the child, who still signs.');
        $this->assertSame(['guardian'], $words($parts[1]['stillToSign']), 'The minor signed, and a guardian still signs.');
        $this->assertSame([[], ['person', 'guardian']], [$parts[2]['stillToSign'], $words($parts[2]['signers'])]);
        $this->assertSame([[], ['person']], [$parts[3]['stillToSign'], $words($parts[3]['signers'])]);

        $door = $this->app->make(AccessAgreements::class);
        $this->assertSame(WaiverStatus::Current, $door->waiverOf($person('portal'), $now));
        $this->assertSame(WaiverStatus::NotCurrent, $door->waiverOf($person('beforeDay'), $now));
        $this->assertSame(WaiverStatus::NotCurrent, $door->waiverOf($person('childOfGuardian'), $now));

        $listed = $this->app->make(PersonAgreementsInclude::class)->page($person('beforeDay'), new PageRequest(null, 50));
        $this->assertInstanceOf(PersonAgreementList::class, $listed);
        $mine = collect($listed->items)->firstWhere('documentId.value', $ids['waiver']);
        $this->assertNotNull($mine);
        $this->assertSame(['Liability waiver', 2, false, $this->day(-5)], [$mine->title, $mine->currentVersionNumber, $mine->current, $mine->signAgainBy]);
        $this->assertSame([false], array_map(static fn (AgreementSignatureAnswer $signature): bool => $signature->counts, $mine->signatures), 'A signature of the first version counts no more from the day.');
        $theirs = $this->app->make(PersonAgreementsInclude::class)->page($person('voided'), new PageRequest(null, 50));
        $this->assertInstanceOf(PersonAgreementList::class, $theirs);
        $voided = collect($theirs->items)->firstWhere('documentId.value', $ids['waiver']);
        $this->assertNotNull($voided);
        $this->assertSame([[true, false]], array_map(static fn (AgreementSignatureAnswer $signature): array => [$signature->voided, $signature->counts], $voided->signatures));
    }

    /**
     * Hold that where a key was kept as a value, the document's id is written.
     *
     * @param  array<string, int|string>  $ids  What was written.
     */
    private function assertKeysMoved(array $ids): void
    {
        $this->assertSame(json_encode($ids['waiver']), DB::table('settings')->where('name', 'eventWaiverAgreement')->value('value'));
        foreach (DB::table('hook_outbox')->whereIn('name', ['agreement.signed', 'agreement.versionPublished', 'agreement.signAgainDue'])->whereNull('fanned_out_at')->get() as $hook) {
            $this->assertSame($ids['waiver'], json_decode((string) $hook->ids, true)['documentId'] ?? null, "{$hook->name} names the document.");
            $this->assertArrayNotHasKey('agreementKey', json_decode((string) $hook->facts, true));
        }
        $body = json_decode((string) DB::table('hook_deliveries')->where('public_id', $ids['delivery'])->value('body'), true);
        $this->assertSame($ids['waiver'], $body['ids']['documentId']);
        $this->assertArrayNotHasKey('agreementKey', $body['facts']);
        $kept = $this->app->make(PurchaseDetailsStore::class)->of((new Purchase)->newQuery()->whereKey((int) $ids['purchase'])->firstOrFail());
        $this->assertNotNull($kept);
        $this->assertSame([$ids['waiver'], 1], [$kept->signatures[0]->documentId, $kept->signatures[0]->versionNumber]);
        $this->assertSame([$ids['member']], $kept->typed['documentIds']);
        $this->assertArrayNotHasKey('agreementKeys', $kept->typed);
    }

    /**
     * Complete the purchase kept from before the move as completing records a kept signature: at the moment it
     * was signed, held to the version current then, which is the first, published over since.
     *
     * @param  array<string, int|string>  $ids  What was written.
     */
    private function completeKeptPurchase(array $ids): void
    {
        $kept = $this->app->make(PurchaseDetailsStore::class)->of((new Purchase)->newQuery()->whereKey((int) $ids['purchase'])->firstOrFail());
        $this->assertNotNull($kept);
        $signature = $kept->signatures[0];
        $found = $this->app->make(AgreementDocuments::class);
        $agreement = $found->find($signature->documentId);
        $this->assertNotNull($agreement);
        $version = $found->findVersion($agreement, $signature->versionNumber);
        $this->assertNotNull($version);
        $buyer = (new Person)->newQuery()->whereKey((int) $ids['buyer'])->firstOrFail();
        $recorded = $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), fn (): object => DB::transaction(fn (): object => $this->app->make(Agreements::class)->record(new SignatureToRecord($version, $buyer, $signature->nameAsSigned, AgreementSigningPlace::Registering, null, $signature->signedAt))));
        $this->assertInstanceOf(AgreementSignature::class, $recorded);
        $this->assertSame([1, 'WaiverVersionOne000001'], [(int) DB::table('document_versions')->where('id', $recorded->document_version_id)->value('number'), DB::table('document_versions')->where('id', $recorded->document_version_id)->value('public_id')]);
    }

    /**
     * Write the agreements, their versions, the people and every signature, request, claim, purchase, setting,
     * hook and kept answer, in the old shape.
     *
     * @return array<string, int|string> What was written, by what it is.
     */
    private function writeOldRows(): array
    {
        return $this->window(function (): array {
            $ids = [];
            $now = $this->now();
            DB::table('settings')->insert(['public_id' => 'SettingZone00000000001', 'name' => 'organizationTimeZone', 'value' => json_encode(self::ZONE), 'created_at' => $now, 'updated_at' => $now]);
            DB::table('settings')->insert(['public_id' => 'SettingHold00000000001', 'name' => 'agreementsHoldMembershipsFrom', 'value' => json_encode($this->day(-90)), 'created_at' => $now, 'updated_at' => $now]);
            DB::table('settings')->insert(['public_id' => 'SettingWaiver000000001', 'name' => 'eventWaiverAgreement', 'value' => json_encode('liabilityWaiver'), 'created_at' => $now, 'updated_at' => $now]);
            $agreement = fn (string $key, string $publicId, string $name, ?string $holds, ?int $lifetime): int => DB::table('agreements')->insertGetId(['public_id' => $publicId, 'key' => $key, 'name' => $name, 'holds_memberships_from' => $holds, 'signature_lifetime_days' => $lifetime, 'created_at' => $this->at(-100), 'updated_at' => $this->at(-100)]);
            $waiver = $agreement('liabilityWaiver', 'WaiverAgreement0000001', 'Liability waiver', null, null);
            $member = $agreement('memberAgreement', 'MemberAgreement0000001', 'Member agreement', $this->day(-80), null);
            $lasting = $agreement('lastingAgreement', 'LastingAgreement000001', 'Shop pass', null, 30);
            $version = fn (int $of, string $publicId, int $number, string $text, int $days, ?string $day = null): int => DB::table('agreement_versions')->insertGetId(['public_id' => $publicId, 'agreement_id' => $of, 'number' => $number, 'text' => $text, 'takes_effect_at' => $this->at($days), 'sign_again_by' => $day, 'created_at' => $this->at($days), 'updated_at' => $this->at($days)]);
            $one = $version($waiver, 'WaiverVersionOne000001', 1, self::WAIVER_ONE, -100);
            $two = $version($waiver, 'WaiverVersionTwo000001', 2, self::WAIVER_TWO, -20, $this->day(-5));
            $memberOne = $version($member, 'MemberVersionOne000001', 1, "I keep the space clean.\r\nI put tools back.", -100);
            $lastingOne = $version($lasting, 'LastingVersionOne00001', 1, 'I use the shop pass alone.', -100);
            $ids += ['waiver' => 'WaiverAgreement0000001', 'member' => 'MemberAgreement0000001', 'lasting' => 'LastingAgreement000001'];

            $person = function (string $who, int $age) use (&$ids, $now): int {
                $id = DB::table('people')->insertGetId(['public_id' => substr('Person'.ucfirst($who).str_repeat('0', 22), 0, 22), 'display_name' => 'Sample '.ucfirst($who), 'legal_name' => 'Sample '.ucfirst($who), 'date_of_birth' => $this->stoppedAt()->subYears($age)->subDays(40)->format('Y-m-d'), 'created_at' => $now, 'updated_at' => $now]);
                $ids[$who] = $id;

                return $id;
            };
            $count = 0;
            $sign = function (string $who, int $versionId, string $place, int $days, ?int $guardian = null, bool $notOnRecord = false, ?int $request = null) use (&$ids, &$count): int {
                $count++;

                return DB::table('agreement_signatures')->insertGetId(['public_id' => sprintf('Signature%013d', $count), 'agreement_version_id' => $versionId, 'person_id' => $ids[$who], 'guardian_person_id' => $guardian, 'place' => $place, 'name_as_signed' => 'Signed '.$who, 'signed_at' => $this->at($days), 'signature_request_id' => $request, 'signed_by_guardian_not_on_record' => $notOnRecord, 'created_at' => $this->at($days), 'updated_at' => $this->at($days)]);
            };
            foreach (['joined' => 30, 'registered' => 30, 'portal' => 30, 'handedOver' => 30, 'doorCode' => 30, 'doorLink' => 30, 'onboarded' => 30, 'paperAdult' => 30, 'paperAfterDay' => 30, 'voided' => 30, 'beforeDay' => 30, 'runOut' => 30, 'lastingRecent' => 30, 'buyer' => 30, 'guardianOne' => 44, 'guardianTwo' => 45, 'minorOnRecord' => 12, 'minorNotOnRecord' => 13, 'childOfGuardian' => 10, 'minorOwn' => 15, 'requested' => 30] as $who => $age) {
                $person($who, $age);
            }
            foreach ([['guardianOne', 'minorOnRecord'], ['guardianTwo', 'childOfGuardian']] as $index => [$guardian, $child]) {
                DB::table('guardianships')->insert(['public_id' => 'Guardianship000000000'.$index, 'guardian_person_id' => $ids[$guardian], 'person_id' => $ids[$child], 'created_at' => $now, 'updated_at' => $now]);
            }
            $request = function (string $key, string $who, string $delivery, int $days) use (&$ids, $waiver): int {
                return $ids[$key.'Row'] = DB::table('signature_requests')->insertGetId([
                    'public_id' => $ids[$key] = substr('Request'.ucfirst($key).str_repeat('0', 22), 0, 22), 'event_check_in_id' => null, 'delivery' => $delivery, 'made_by_person_id' => $ids['guardianOne'],
                    'secret_fingerprint' => $delivery === 'code' ? hash('sha256', $key) : null, 'sent_to_address' => $delivery === 'email' ? $key.'@example.org' : null, 'address_typed' => $delivery === 'email',
                    'expires_at' => $this->at($days + 1), 'person_id' => $ids[$who], 'agreement_id' => $waiver, 'created_at' => $this->at($days), 'updated_at' => $this->at($days),
                ]);
            };
            $spent = $request('spent', 'doorCode', 'code', -9);
            $byLink = $request('link', 'doorLink', 'email', -8);
            $atOnboarding = $request('onboarding', 'onboarded', 'code', -7);
            $request('open', 'requested', 'code', 0);

            $sign('joined', $memberOne, AgreementSigningPlace::Joining->value, -30);
            $sign('registered', $two, AgreementSigningPlace::Registering->value, -15);
            $sign('portal', $two, AgreementSigningPlace::Portal->value, -12);
            $sign('handedOver', $two, AgreementSigningPlace::HandOver->value, -11);
            $sign('doorCode', $two, AgreementSigningPlace::CheckIn->value, -9, request: $spent);
            $sign('doorLink', $two, AgreementSigningPlace::CheckIn->value, -8, request: $byLink);
            $sign('onboarded', $two, AgreementSigningPlace::Onboarding->value, -7, request: $atOnboarding);
            $scanned = $sign('paperAdult', $two, AgreementSigningPlace::Paper->value, -6);
            $sign('paperAfterDay', $one, AgreementSigningPlace::Paper->value, -3);
            $sign('minorOnRecord', $two, AgreementSigningPlace::Paper->value, -6);
            $sign('minorOnRecord', $two, AgreementSigningPlace::Paper->value, -6, guardian: (int) $ids['guardianOne']);
            $sign('minorNotOnRecord', $two, AgreementSigningPlace::Paper->value, -6);
            $sign('minorNotOnRecord', $two, AgreementSigningPlace::Paper->value, -6, notOnRecord: true);
            $sign('childOfGuardian', $two, AgreementSigningPlace::Portal->value, -5, guardian: (int) $ids['guardianTwo']);
            $sign('minorOwn', $two, AgreementSigningPlace::Portal->value, -5);
            $voided = $sign('voided', $two, AgreementSigningPlace::Registering->value, -4);
            DB::table('agreement_signature_voids')->insert(['public_id' => 'VoidOldShape0000000001', 'agreement_signature_id' => $voided, 'reason' => 'mergedRecord', 'created_at' => $now, 'updated_at' => $now]);
            $sign('beforeDay', $one, AgreementSigningPlace::Portal->value, -50);
            $sign('runOut', $lastingOne, AgreementSigningPlace::Portal->value, -40);
            $sign('lastingRecent', $lastingOne, AgreementSigningPlace::Portal->value, -10);

            $plugin = DB::table('plugins')->insertGetId(['public_id' => 'PluginOldShape00000001', 'name' => 'Disk'.bin2hex(random_bytes(4)), 'state' => 'inUse', 'manifest_version' => '1.0.0', 'manifest_hash' => str_repeat('a', 64), 'created_at' => $now, 'updated_at' => $now]);
            DB::table('stored_files')->insert(['public_id' => 'ScanOldShape0000000001', 'purpose' => 'agreementSignatureScan', 'owner_id' => $scanned, 'file_type' => 'application/pdf', 'size_bytes' => 4, 'sha256' => str_repeat('e', 64), 'plugin_id' => $plugin, 'location' => 'scan/place', 'kept_size_bytes' => 4, 'kept_sha256' => str_repeat('b', 64), 'created_at' => $now, 'updated_at' => $now]);
            $this->app->make(WorkingStore::class)->statement(WorkingTable::AgreementAnnouncements, 'INSERT INTO agreement_announcements (person_id, agreement_id, sign_again_by, moment, announced_at) VALUES (?, ?, ?, ?, ?::timestamptz)', [$ids['beforeDay'], $waiver, $this->day(-5), 'asked', $this->at(-20)]);

            $ids['purchase'] = DB::table('purchases')->insertGetId(['public_id' => 'PurchaseOldShape000001', 'type' => 'eventRegistration', 'secret_fingerprint' => str_repeat('f', 64), 'buyer_person_id' => null, 'subject_type' => 'event', 'subject_reference' => 'EventOldShape000000001', 'subject_name' => 'A class', 'quantity' => 1, 'address_digest' => str_repeat('c', 64), 'saves_method' => false, 'currency' => 'USD', 'total_amount' => 0, 'expires_at' => $this->at(1), 'created_at' => $now, 'updated_at' => $now]);
            $old = json_encode(['name' => 'Sample Buyer', 'email' => 'buyer@example.org', 'typed' => ['agreementKeys' => ['memberAgreement']], 'code' => null, 'signatures' => [['agreementKey' => 'liabilityWaiver', 'versionNumber' => 1, 'attendee' => 0, 'nameAsSigned' => 'Sample Buyer', 'signedAt' => CarbonImmutable::instance($this->at(-25))->format('Y-m-d\TH:i:s.uP')]]], JSON_THROW_ON_ERROR);
            $encrypted = $this->app->make(Keyring::class)->encrypt(PurchaseDetailsStore::purpose(), $old);
            $this->app->make(WorkingStore::class)->statement(WorkingTable::PurchaseDetails, 'INSERT INTO purchase_details (purchase_id, encrypted_details, written_at) VALUES (?, ?, ?::timestamptz)', [$ids['purchase'], $encrypted, $now]);

            $hook = static fn (string $public, string $name, array $hookIds, array $facts, ?string $fanned): int => DB::table('hook_outbox')->insertGetId(['public_id' => $public, 'name' => $name, 'version' => 1, 'happened_at' => $now, 'ids' => json_encode((object) $hookIds), 'changed_fields' => '[]', 'facts' => json_encode((object) $facts), 'fanned_out_at' => $fanned, 'created_at' => $now]);
            $hook('HookSignedOldShape0001', 'agreement.signed', ['personId' => 'PersonPortal0000000000'], ['agreementKey' => 'liabilityWaiver', 'versionNumber' => 2], null);
            $hook('HookPublishedOldShape1', 'agreement.versionPublished', [], ['agreementKey' => 'liabilityWaiver', 'versionNumber' => 2, 'signAgainBy' => $this->day(-5)], null);
            $hook('HookDueOldShape0000001', 'agreement.signAgainDue', ['personId' => 'PersonBeforeDay0000000'], ['agreementKey' => 'liabilityWaiver', 'versionNumber' => 2, 'signAgainBy' => $this->day(-5)], null);
            $fanned = $hook('HookFannedOldShape0001', 'agreement.signed', ['personId' => 'PersonPortal0000000000'], ['agreementKey' => 'liabilityWaiver', 'versionNumber' => 2], $now->format('Y-m-d H:i:s.uP'));
            $subscription = DB::table('webhook_subscriptions')->insertGetId(['public_id' => 'SubscriptionOldShape01', 'address' => 'https://hooks.example.org/in', 'hooks' => '["agreement.signed"]', 'carries_personal_data' => true, 'created_at' => $now, 'updated_at' => $now]);
            $body = json_encode(['id' => 'HookFannedOldShape0001', 'name' => 'agreement.signed', 'version' => 1, 'happenedAt' => $this->stoppedAt()->format('Y-m-d\TH:i:s\Z'), 'ids' => ['personId' => 'PersonPortal0000000000'], 'changedFields' => [], 'facts' => ['agreementKey' => 'liabilityWaiver', 'versionNumber' => 2]], JSON_THROW_ON_ERROR);
            DB::table('hook_deliveries')->insert(['public_id' => $ids['delivery'] = 'DeliveryOldShape000001', 'webhook_subscription_id' => $subscription, 'hook_outbox_id' => $fanned, 'hook_name' => 'agreement.signed', 'body' => $body, 'state' => 'waiting', 'attempts' => 0, 'created_at' => $now, 'updated_at' => $now]);

            foreach (['listAgreements', 'createAgreement', 'changeAgreement', 'publishAgreementVersion', 'readAgreementVersion', 'signAgreement', 'recordPaperSignature', 'startEventPurchase', 'createDocument', 'publishDocumentVersion', 'readEvent'] as $operation) {
                DB::table('idempotency_keys')->insert(['caller' => 'person:PersonPortal0000000000', 'operation_id' => $operation, 'key' => 'kept-'.$operation, 'request_fingerprint' => str_repeat('d', 64), 'status' => 201, 'body' => '{}', 'created_at' => $now]);
            }

            return $ids;
        });
    }

    /**
     * Do some work in a scratch database made from every migration before the one under test, then drop it.
     *
     * @param  \Closure(): void  $work  The work.
     */
    private function inScratchDatabase(\Closure $work): void
    {
        $scratch = TestRun::current()->name.'g';
        $server = $this->lockedServerConnection($scratch);
        $connectionName = DB::getDefaultConnection();
        $setting = "database.connections.{$connectionName}.database";
        $original = config($setting);
        try {
            $server->exec('CREATE DATABASE "'.$scratch.'"');
            config([$setting => $scratch]);
            DB::purge($connectionName);
            $this->migrateAnOlderSchema(array_values(array_filter($this->migrationFiles(), static fn (string $file): bool => strcmp(basename($file), self::MIGRATION) < 0)));
            $this->assertTrue(DB::getSchemaBuilder()->hasTable('agreements'), 'The scratch database holds the agreements\' tables.');
            $work();
        } finally {
            DB::disconnect($connectionName);
            config([$setting => $original]);
            DB::purge($connectionName);
            $server->exec('DROP DATABASE IF EXISTS "'.$scratch.'" WITH (FORCE)');
        }
    }

    /**
     * Run some work in the window the migrator opens, where plain statements may write any table.
     *
     * @template TResult
     *
     * @param  \Closure(): TResult  $work  The work.
     * @return TResult
     */
    private function window(\Closure $work): mixed
    {
        return $this->app->make(MigrationWindow::class)->during($work);
    }

    /**
     * A moment some days from the stopped clock.
     *
     * @param  int  $days  How many days on; negative for before.
     */
    private function at(int $days): \DateTimeImmutable
    {
        return $this->stoppedAt()->addDays($days)->toDateTimeImmutable();
    }

    /**
     * The organization's day some days from the stopped clock, `Y-m-d`.
     *
     * @param  int  $days  How many days on; negative for before.
     */
    private function day(int $days): string
    {
        return $this->stoppedAt()->setTimezone(self::ZONE)->addDays($days)->format('Y-m-d');
    }

    /**
     * The migration's name, its file's without the suffix, as its entry and its deferred steps name it.
     */
    private function migrationName(): string
    {
        return substr(self::MIGRATION, 0, -4);
    }

    /**
     * The moment the clock is stopped at: the clock's day, at 20:00 UTC, taken once.
     */
    private function stoppedAt(): CarbonImmutable
    {
        return $this->stopped ??= CarbonImmutable::now('UTC')->setTime(20, 0);
    }

    /**
     * The time now, by the stopped clock.
     */
    private function now(): \DateTimeImmutable
    {
        return $this->at(0);
    }

    /**
     * Every migration file of the application, in the order they apply.
     *
     * @return list<string>
     */
    private function migrationFiles(): array
    {
        $files = glob(database_path('migrations/*.php')) ?: [];
        sort($files);

        return $files;
    }

    /**
     * Run some migrations on the default connection, as the mh db commands run them.
     *
     * @param  list<string>  $files  The migrations, by their full paths.
     */
    private function migrate(array $files): void
    {
        $console = $this->app->make(Kernel::class);
        $exitCode = $this->app->make(MigrationWindow::class)->during(static fn (): int => $console->call('migrate', ['--path' => $files, '--realpath' => true, '--force' => true]));
        if ($exitCode !== 0) {
            throw new \RuntimeException($console->output());
        }
    }

    /**
     * A connection to the database server itself, holding a lock on a scratch database's name for as long
     * as it is open, so no other run takes the name.
     *
     * @param  string  $name  The scratch database's name.
     */
    private function lockedServerConnection(string $name): \PDO
    {
        $connection = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname=postgres',
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $connection->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$name]);

        return $connection;
    }
}
