<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Models\Access\AccessRecord;
use App\Models\Hardware\Hardware;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Services\Audit\MigrationWindow;
use App\Services\Certifications\Certifications;
use App\Support\Certifications\CertificationFacts;
use Illuminate\Support\Facades\DB;

/**
 * The database change that takes out the printed code (docs/design.md D308, ACC-4), on a database seeded as
 * one made before it: the table of codes with a row, an access record of a printed code beside one of a
 * badge, a reader that read the type with others and one that read it alone, a role that held a permission
 * of the printed code apart, a certification that carried one beside another, a key given one, and answers
 * kept for a repeat of making a code and of each operation whose answer could name the type. It drops the
 * table, deletes that record alone, takes the type out of each reader, giving the one left with none the
 * codes a new reader starts from, takes the permissions out of the role, the certification and the key and
 * keeps the rest, forgets those kept answers alone, and writes the check on a check-in's type without it.
 * Run twice it finds nothing more. The rows are written inside a transaction the test rolls back. A
 * check-in of the type is {@see PrintedCodeCheckInMigrationTest}'s.
 */
final class PrintedCodeMigrationTest extends AccessTestCase
{
    /** The migration under test, by its file name. */
    private const string MIGRATION = '2026_11_19_704101_take_out_the_printed_code.php';

    /** The migration that made the table of codes. */
    private const string TABLE_MIGRATION = '2026_11_14_540201_create_printed_code_tables.php';

    /** The operations whose kept answers the change forgets: making a code, and each whose answer could name the type. */
    private const array FORGOTTEN = ['makePrintedCode', 'addHardware', 'setHardwareCredentialTypes', 'checkInRegistration'];

    public function test_it_takes_out_every_row_and_value_of_the_printed_code_and_leaves_the_rest(): void
    {
        $admin = $this->admin();
        $member = $this->states->inGoodStanding();
        $mixed = $this->setUpReader($admin['headers']);
        $alone = $this->setUpReader($admin['headers']);
        $key = $this->makeKey($admin['headers']);
        $certification = $this->app->make(Certifications::class)->create(new CertificationFacts('Sample certification '.bin2hex(random_bytes(3)), '', null, null, 30, 30, [], null, null, true));
        $window = $this->app->make(MigrationWindow::class);
        DB::beginTransaction();
        try {
            $now = now();
            $gone = $this->record($member->id, 'printedCode');
            $kept = $this->record($member->id, 'badge');
            $code = ['public_id' => $this->ids->next()->value, 'person_id' => $member->id, 'label' => 'Sample tag', 'fingerprint' => str_repeat('a', 64), 'created_at' => $now, 'updated_at' => $now];
            $apart = ['public_id' => $this->ids->next()->value, 'role_id' => $admin['grant']->role_id, 'permission' => 'access.printedCode.manage', 'created_at' => $now, 'updated_at' => $now];
            $carried = [];
            foreach (['access.printedCode.view', 'access.accessCard.assign'] as $permission) {
                $carried[] = ['public_id' => $this->ids->next()->value, 'certification_id' => $certification->id, 'permission' => $permission, 'created_at' => $now, 'updated_at' => $now];
            }
            // The rows as a database made before the change holds them, written as the change itself writes.
            $window->during(static function () use ($code, $apart, $carried, $mixed, $alone, $key, $member, $now): void {
                (require database_path('migrations/'.self::TABLE_MIGRATION))->up();
                DB::table('printed_codes')->insert($code);
                DB::table('hardware')->where('public_id', $mixed['id'])->update(['credential_types' => json_encode(['printedCode', 'badge', 'accessCard'])]);
                DB::table('hardware')->where('public_id', $alone['id'])->update(['credential_types' => json_encode(['printedCode'])]);
                DB::table('role_permissions_apart')->insert($apart);
                DB::table('certification_permissions_apart')->insert($carried);
                DB::table('integration_keys')->where('public_id', $key['id'])->update(['permissions' => json_encode(['access.check.start', 'access.printedCode.view'])]);
                foreach ([...self::FORGOTTEN, 'checkAccess'] as $operation) {
                    DB::table('idempotency_keys')->insert(['caller' => 'person:'.$member->public_id, 'operation_id' => $operation, 'key' => "kept-{$operation}", 'request_fingerprint' => str_repeat('d', 64), 'status' => 201, 'body' => '{}', 'created_at' => $now]);
                }
            });

            foreach ([1, 2] as $run) {
                $window->during(static function (): void {
                    (require database_path('migrations/'.self::MIGRATION))->up();
                });
            }

            $this->assertFalse(DB::getSchemaBuilder()->hasTable('printed_codes'), 'The table of codes is dropped.');
            $this->assertSame(0, DB::table('access_records')->where('credential_type', 'printedCode')->count(), 'No record of a printed code is left.');
            $this->assertSame([false, true], [$this->stored(AccessRecord::class)->whereKey($gone)->exists(), $this->stored(AccessRecord::class)->whereKey($kept)->exists()]);
            $this->assertSame(['badge', 'accessCard'], $this->stored(Hardware::class)->where('public_id', $mixed['id'])->sole()->credential_types);
            $this->assertSame(['badge', 'classPass'], $this->stored(Hardware::class)->where('public_id', $alone['id'])->sole()->credential_types, 'A reader left reading nothing reads what a new reader starts from.');
            $this->assertSame(0, DB::table('role_permissions_apart')->where('permission', 'like', 'access.printedCode.%')->count());
            $this->assertSame(0, DB::table('certification_permissions_apart')->where('permission', 'like', 'access.printedCode.%')->count());
            $this->assertSame(['access.accessCard.assign'], DB::table('certification_permissions_apart')->where('certification_id', $certification->id)->pluck('permission')->all(), 'The certification keeps what else it carries.');
            $this->assertSame(['access.check.start'], $this->stored(IntegrationKey::class)->where('public_id', $key['id'])->sole()->permissions);
            $left = DB::table('idempotency_keys')->where('caller', 'person:'.$member->public_id)->pluck('operation_id')->all();
            foreach (self::FORGOTTEN as $operation) {
                $this->assertNotContains($operation, $left, "The answer kept for a repeat of {$operation} is forgotten.");
            }
            $this->assertSame(['checkAccess'], $left, 'An answer kept for another operation stays.');
            $check = (string) (DB::selectOne("SELECT pg_get_constraintdef(oid) AS definition FROM pg_constraint WHERE conname = 'event_check_ins_credential_type'")->definition ?? '');
            $this->assertStringContainsString('classPass', $check);
            $this->assertStringNotContainsString('printedCode', $check, 'A check-in no longer takes the type.');
        } finally {
            DB::rollBack();
        }
    }

    /**
     * Write an access record of a person, of a type of credential as it is stored, through the audit path.
     *
     * @param  int  $personKey  The person's row key.
     * @param  string  $type  The type, as the column stores it.
     * @return int The record's row key.
     */
    private function record(int $personKey, string $type): int
    {
        $record = new AccessRecord;
        $record->mergeCasts(['credential_type' => 'string']);
        $record->fill(['person_id' => $personKey, 'credential_type' => $type, 'allowed' => true, 'reason' => null, 'checked_at' => now(), 'waiver_not_asked' => false]);
        $record->save();

        return (int) $record->getKey();
    }
}
