<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Models\Badges\BadgeEnrollment;
use App\Services\Api\IdempotencyKeyStore;
use App\Services\Api\ResponseAuthorizationsColumn;
use App\Services\Audit\MigrationWindow;
use App\Services\Badges\BadgeEnrollments;
use App\Services\Badges\NewPhoneNoticeColumn;
use App\Services\Registrations\CheckInCredentialTypeColumn;
use App\Services\Registrations\ClassPasses;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use Tests\Support\Badges\PhoneKey;

/**
 * A check-in by a scanned code while the migrations of its columns are pending (docs/design.md EVT-9,
 * API-4, ACC-26; docs/codingStandards.md, Database changes): each column is taken away inside a
 * transaction that is rolled back, and the server's code, asked afresh whether the column is there, works
 * as it did before the column. A check-in is written and answered without the type scanned; an answer is
 * kept, and a repeat answered from it, without the people a rule named; and a badge's first accepted code
 * is claimed, and its notice told, as before.
 */
final class CheckInColumnsPendingTest extends AttendanceTestCase
{
    public function test_a_check_in_is_written_and_answered_and_its_repeat_served_while_both_columns_are_pending(): void
    {
        $event = $this->eventWithAgeLines([], $this->at(3));
        $teacher = $this->people->withSignIn();
        $this->teach($event, [$teacher]);
        $guest = $this->registrations->registered($event, $this->people->person(name: 'Sample Guest One'))->registrations[0];
        $pass = $this->app->make(ClassPasses::class)->issue($guest)->text();
        [$meeting] = $this->meetings($event);
        $this->travelTo($meeting->starts_at);
        [, $as] = $this->signedIn(person: $teacher);
        $call = ['credential' => $pass, 'meetingId' => $meeting->public_id];
        $headers = [...$as, 'Idempotency-Key' => 'scan-'.$this->unknownId()->value];

        DB::beginTransaction();
        try {
            $this->withoutColumns(['ALTER TABLE event_check_ins DROP COLUMN credential_type', 'ALTER TABLE idempotency_keys DROP COLUMN response_authorizations']);
            $this->swap(CheckInCredentialTypeColumn::class, new CheckInCredentialTypeColumn($this->app->make(ConnectionResolverInterface::class)));
            $this->swap(ResponseAuthorizationsColumn::class, new ResponseAuthorizationsColumn($this->app->make(ConnectionResolverInterface::class)));
            $this->app->forgetInstance(IdempotencyKeyStore::class);

            $first = $this->callOperation('POST', '/api/v1/events/'.$event->public_id.'/checkIns', $call, $headers)->assertStatus(201)
                ->assertJsonPath('person.name', 'Sample Guest One')->assertJsonPath('credentialType', null);
            $this->callOperation('POST', '/api/v1/events/'.$event->public_id.'/checkIns', $call, $headers)->assertStatus(201)->assertJsonPath('id', $first->json('id'));
        } finally {
            DB::rollBack();
        }
    }

    public function test_a_badges_first_code_is_claimed_and_tells_its_notice_as_before_while_its_column_is_pending(): void
    {
        $person = $this->member(null);
        $key = PhoneKey::make();
        $enrollment = $this->app->make(BadgeEnrollments::class)->enroll($person, $key->publicKey(), 'Sample phone');
        $this->assertInstanceOf(BadgeEnrollment::class, $enrollment);
        // A code says the second it was made, and no part of one.
        $now = now()->startOfSecond()->toDateTimeImmutable();

        DB::beginTransaction();
        try {
            $this->withoutColumns(['ALTER TABLE badge_enrollment_uses DROP COLUMN new_phone_notice_owed']);
            $enrollments = $this->app->make(BadgeEnrollments::class, ['noticeColumn' => new NewPhoneNoticeColumn($this->app->make(ConnectionResolverInterface::class))]);

            $this->assertTrue($enrollments->claimUse($enrollment->id, $now->modify('-3 seconds'), $now, false), 'The first accepted code tells the notice, whoever took it.');
            $this->assertFalse($enrollments->claimUse($enrollment->id, $now->modify('-2 seconds'), $now));
            $this->assertNull($enrollments->claimUse($enrollment->id, $now->modify('-2 seconds'), $now), 'A code used already is refused.');
        } finally {
            DB::rollBack();
        }
    }

    /**
     * Take columns away as a pending migration leaves them, inside the test's own transaction.
     *
     * @param  list<string>  $statements  The statements that take them away.
     */
    private function withoutColumns(array $statements): void
    {
        $this->app->make(MigrationWindow::class)->during(static function () use ($statements): void {
            foreach ($statements as $statement) {
                DB::statement($statement);
            }
        });
    }
}
