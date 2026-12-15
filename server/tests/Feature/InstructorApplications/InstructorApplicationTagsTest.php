<?php

declare(strict_types=1);

namespace Tests\Feature\InstructorApplications;

use App\Models\InstructorApplications\InstructorApplication;
use App\Models\People\Person;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Api\GuardedWrites;
use Tests\Support\FakeActorContext;

/**
 * The writes of an application to teach take the tag of its row, since it has no read of one (docs/design.md
 * API-26, EVT-41), the clock stopped: accepting and declining it, and the person's withdrawing it, are each
 * refused without the tag, and from a tag a change of what it shows moved past, here the applicant's name, with
 * nothing written and no audit entry, and taken from the current one, answering it with its new tag.
 *
 * Its tests take seconds, so they are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
#[Group('slow')]
final class InstructorApplicationTagsTest extends InstructorApplicationsTestCase
{
    use GuardedWrites;

    public function test_accepting_and_declining_are_refused_without_the_tag_and_from_a_stale_one_and_taken_from_the_current_one(): void
    {
        [, $as] = $this->sessionsAdmin();
        $record = fn (): string => '/api/v1/instructorApplications/'.$this->opened()[0];
        $writes = [
            'acceptInstructorApplication' => ['record' => $record, 'write' => fn (string $read, array $headers): TestResponse => $this->callOperation('POST', $read.'/accept', null, [...$headers, 'Idempotency-Key' => 'accept-'.$this->unknownId()->value]), 'meanwhile' => $this->renamed(...), 'stored' => $this->storedOf(...), 'row' => '/api/v1/instructorApplications'],
            'declineInstructorApplication' => ['record' => $record, 'write' => fn (string $read, array $headers): TestResponse => $this->callOperation('POST', $read.'/decline', ['reason' => 'We need someone who has used it for a year.'], [...$headers, 'Idempotency-Key' => 'decline-'.$this->unknownId()->value]), 'meanwhile' => $this->renamed(...), 'stored' => $this->storedOf(...), 'row' => '/api/v1/instructorApplications'],
        ];

        $this->assertRefusedWithoutTag($writes, $as);
        $this->assertStaleRefusedAndCurrentTaken($writes, $as);
    }

    public function test_withdrawing_is_refused_without_the_tag_and_from_a_stale_one_and_taken_from_the_current_one(): void
    {
        [$person, $as] = $this->member();
        $writes = ['withdrawInstructorApplication' => [
            'record' => fn (): string => '/api/v1/instructorApplications/'.$this->apply($person, ['programId' => $this->neededProgram()->public_id, 'note' => 'I have used it for years.'], $as)->assertStatus(201)->json('id'),
            'write' => fn (string $read, array $headers): TestResponse => $this->callOperation('DELETE', $read, headers: $headers),
            'meanwhile' => $this->renamed(...),
            'stored' => $this->storedOf(...),
            'row' => '/api/v1/people/'.$person->public_id.'/instructorApplications',
        ]];

        $this->assertRefusedWithoutTag($writes, $as);
        $this->assertStaleRefusedAndCurrentTaken($writes, $as);
    }

    /**
     * Rename the person who applied, meanwhile, as a change of their details does.
     *
     * @param  string  $read  The path of the application.
     */
    private function renamed(string $read): void
    {
        $personKey = (new InstructorApplication)->newQuery()->where('public_id', basename($read))->sole()->person_id;
        $this->actors->actingAs(FakeActorContext::person(), static fn (): mixed => DB::transaction(static fn (): bool => (new Person)->newQuery()->whereKey($personKey)->sole()->update(['display_name' => 'Renamed '.bin2hex(random_bytes(3))])));
    }

    /**
     * What is stored of an application.
     *
     * @param  string  $read  The path of the application.
     * @return array<string, mixed>
     */
    private function storedOf(string $read): array
    {
        return (array) DB::table('instructor_applications')->where('public_id', basename($read))->first();
    }
}
