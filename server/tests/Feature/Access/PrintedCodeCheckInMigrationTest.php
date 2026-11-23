<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Models\Registrations\EventCheckIn;
use App\Models\Registrations\SignatureRequest;
use App\Services\Audit\MigrationWindow;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Registrations\SignatureRequestsTestCase;

/**
 * The database change that takes out the printed code (docs/design.md D308, ACC-4), for the check-ins:
 * two people arrived at a class waiting on the agreement, one scanned in by a printed code with a signature
 * request made at that check-in, the other by a badge. The check-in of the printed code is deleted, and
 * the request first lets go of it and stays the person's; the check-in of the badge stays as it was. The
 * type is written as a database made before the change held it, under the check on a check-in's type as
 * it stood then, inside a transaction the test rolls back.
 */
final class PrintedCodeCheckInMigrationTest extends SignatureRequestsTestCase
{
    /** The migration under test, by its file name. */
    private const string MIGRATION = '2026_11_19_704101_take_out_the_printed_code.php';

    public function test_a_check_in_of_the_type_goes_and_its_signature_request_stays_the_persons(): void
    {
        $gone = $this->arrivedWaiting();
        $made = $this->press($gone['checkInId'], $gone['as'])->assertStatus(201);
        $kept = $this->arrivedWaiting();
        $goneKey = (int) $this->stored(EventCheckIn::class)->where('public_id', $gone['checkInId'])->value('id');
        $keptKey = (int) $this->stored(EventCheckIn::class)->where('public_id', $kept['checkInId'])->value('id');

        $window = $this->app->make(MigrationWindow::class);
        DB::beginTransaction();
        try {
            $window->during(static function () use ($goneKey, $keptKey): void {
                DB::statement('ALTER TABLE event_check_ins DROP CONSTRAINT event_check_ins_credential_type');
                DB::statement("ALTER TABLE event_check_ins ADD CONSTRAINT event_check_ins_credential_type CHECK (credential_type IN ('printedCode', 'badge', 'classPass', 'accessCard'))");
                DB::table('event_check_ins')->where('id', $goneKey)->update(['credential_type' => 'printedCode']);
                DB::table('event_check_ins')->where('id', $keptKey)->update(['credential_type' => 'badge']);
            });

            $window->during(static function (): void {
                (require database_path('migrations/'.self::MIGRATION))->up();
            });

            $this->assertFalse(DB::table('event_check_ins')->where('id', $goneKey)->exists(), 'The check-in of a printed code is deleted.');
            $this->assertSame('badge', DB::table('event_check_ins')->where('id', $keptKey)->value('credential_type'), 'A check-in of another type stays.');
            $request = $this->stored(SignatureRequest::class)->where('public_id', (string) $made->json('id'))->sole();
            $this->assertSame([null, $gone['person']->id], [$request->event_check_in_id, $request->person_id], 'The request lets go of the check-in and stays the person\'s.');
        } finally {
            DB::rollBack();
        }
    }
}
