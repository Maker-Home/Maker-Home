<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\AuditAction;
use App\Models\Agreements\AgreementSignature;
use App\Models\Events\Event;
use App\Models\Registrations\SignatureRequest;
use App\Services\Audit\AuditedConnection;
use App\Services\Audit\MigrationWindow;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;

/**
 * The migration that lets a signature request be made for a person (database/migrations/
 * 2026_11_19_489101_make_signature_requests_for_a_person.php, docs/design.md MEM-22, AGR-6), run on a
 * database that holds check-ins' requests as they were: one signed through, one not, and one whose class
 * asks no waiver now. Each is given its check-in's person; the signed one the agreement it was signed in,
 * the other the waiver its class asks now; the third has neither, so it is deleted, as the system's doing,
 * through the audit path. Both columns are then required, and a check-in may be null.
 *
 * The older shape is made inside a transaction, in the window the migrator opens, by dropping the two
 * columns and requiring a check-in again; the waiver is an agreement of the old tables as the migration
 * found them then, named by its key in the stored setting, and the signature given through a request names
 * its version there. The transaction is rolled back at the end.
 */
final class PersonSignatureRequestMigrationTest extends SignatureRequestsTestCase
{
    /** The migration under test, by its file name. */
    private const string MIGRATION = '2026_11_19_489101_make_signature_requests_for_a_person.php';

    public function test_each_request_is_given_its_person_and_agreement_and_one_with_no_agreement_is_deleted(): void
    {
        $signed = $this->arrivedWaiting();
        $signedCode = $this->press($signed['checkInId'], $signed['as'])->assertStatus(201);
        $this->sign($signedCode)->assertStatus(200);
        $unsigned = $this->arrivedWaiting();
        $unsignedLink = $this->email($unsigned['checkInId'], $unsigned['as'])->assertStatus(201);
        $noWaiver = $this->arrivedWaiting();
        $noWaiverCode = $this->press($noWaiver['checkInId'], $noWaiver['as'])->assertStatus(201);
        $ids = [(string) $signedCode->json('id'), (string) $unsignedLink->json('id'), (string) $noWaiverCode->json('id')];
        $noWaiverEvent = $this->stored(Event::class)->whereKey($noWaiver['event']->id)->sole();

        $through = $this->stored(SignatureRequest::class)->where('public_id', (string) $signedCode->json('id'))->value('id');
        $signature = $this->stored(AgreementSignature::class)->where('signature_request_id', $through)->orderByDesc('id')->firstOrFail();

        $window = $this->app->make(MigrationWindow::class);
        DB::beginTransaction();
        try {
            $old = $window->during(static function () use ($noWaiverEvent, $signature): int {
                $now = now();
                $key = 'oldWaiver'.bin2hex(random_bytes(4));
                $agreement = DB::table('agreements')->insertGetId(['public_id' => substr('OldWaiver'.bin2hex(random_bytes(8)), 0, 22), 'key' => $key, 'name' => 'Liability waiver', 'holds_memberships_from' => null, 'signature_lifetime_days' => null, 'created_at' => $now, 'updated_at' => $now]);
                $version = DB::table('agreement_versions')->insertGetId(['public_id' => substr('OldVersion'.bin2hex(random_bytes(8)), 0, 22), 'agreement_id' => $agreement, 'number' => 1, 'text' => 'The waiver.', 'takes_effect_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
                DB::table('agreement_signatures')->where('id', $signature->id)->update(['agreement_version_id' => $version]);
                DB::table('settings')->upsert([['public_id' => substr('Setting'.bin2hex(random_bytes(8)), 0, 22), 'name' => 'eventWaiverAgreement', 'value' => json_encode($key), 'created_at' => $now, 'updated_at' => $now]], ['name'], ['value']);
                DB::statement('ALTER TABLE signature_requests DROP COLUMN person_id');
                DB::statement('ALTER TABLE signature_requests DROP COLUMN agreement_id');
                // Requests made for a person with no check-in, which other tests of the run leave, had no
                // place in the older shape; they go with the rest of this transaction's work.
                $forAPerson = DB::table('signature_requests')->select('id')->whereNull('event_check_in_id');
                DB::table('agreement_signatures')->whereIn('signature_request_id', $forAPerson)->update(['signature_request_id' => null]);
                DB::table('signature_requests')->whereNull('event_check_in_id')->delete();
                DB::statement('ALTER TABLE signature_requests ALTER COLUMN event_check_in_id SET NOT NULL');
                DB::table('courses')->where('id', $noWaiverEvent->course_id)->update(['waiver_asked' => false]);
                DB::table('events')->where('id', $noWaiverEvent->id)->whereNotNull('waiver_asked')->update(['waiver_asked' => false]);

                return $agreement;
            });
            $window->during(static function (): void {
                (require database_path('migrations/'.self::MIGRATION))->up();
            });

            $rows = DB::table('signature_requests')->whereIn('public_id', $ids)->get(['public_id', 'person_id', 'agreement_id'])->keyBy('public_id')->all();
            $this->assertSame([$signed['person']->id, $old], [(int) $rows[$ids[0]]->person_id, (int) $rows[$ids[0]]->agreement_id], 'The agreement it was signed in.');
            $this->assertSame([$unsigned['person']->id, $old], [(int) $rows[$ids[1]]->person_id, (int) $rows[$ids[1]]->agreement_id], 'The waiver its class asks now.');
            $this->assertArrayNotHasKey($ids[2], $rows, 'With no agreement it is deleted.');
            $connection = DB::connection();
            $this->assertInstanceOf(AuditedConnection::class, $connection);
            $deleted = [];
            foreach ($connection->heldAuditEntries() as $entry) {
                if ($entry->actor->cause === 'migration:signatureRequestsForAPerson' && $entry->action === AuditAction::Deleted) {
                    $deleted[] = [$entry->recordType, $entry->recordPublicId];
                }
            }
            $this->assertSame([['signatureRequest', $ids[2]]], $deleted, 'Deleted through the audit path, as the system\'s doing.');
            $nullable = DB::table('information_schema.columns')->where('table_name', 'signature_requests')->whereIn('column_name', ['person_id', 'agreement_id', 'event_check_in_id'])->pluck('is_nullable', 'column_name')->all();
            $this->assertSame(['agreement_id' => 'NO', 'event_check_in_id' => 'YES', 'person_id' => 'NO'], ApiTestCase::withoutTags((function (array $columns): array {
                ksort($columns);

                return $columns;
            })($nullable)));
        } finally {
            DB::rollBack();
        }
        $this->assertSame(3, $this->stored(SignatureRequest::class)->whereIn('public_id', $ids)->count(), 'Rolled back.');
    }
}
