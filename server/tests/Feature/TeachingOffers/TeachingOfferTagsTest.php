<?php

declare(strict_types=1);

namespace Tests\Feature\TeachingOffers;

use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\SignIn\SignInFactor;
use App\Models\People\Person;
use App\Models\TeachingOffers\TeachingOffer;
use App\Services\Programs\ProgramInstructors;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Api\GuardedWrites;
use Tests\Support\FakeActorContext;

/**
 * The writes of an offer to teach take the tag of its row, since it has no read of one (docs/design.md API-26,
 * EVT-42), the clock stopped: accepting and declining it, and its instructor's withdrawing it, are each refused
 * without the tag, and from a tag a change of what it shows moved past, here the instructor's name, with nothing
 * written and no audit entry, and taken from the current one, answering it with its new tag.
 *
 * Its tests take seconds, so they are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
#[Group('slow')]
final class TeachingOfferTagsTest extends TeachingOffersTestCase
{
    use GuardedWrites;

    public function test_accepting_and_declining_are_refused_without_the_tag_and_from_a_stale_one_and_taken_from_the_current_one(): void
    {
        [, $as] = $this->sessionsAdmin();
        $teacher = $this->people->withSignIn();
        $starts = $this->starts();
        $writes = [
            'acceptTeachingOffer' => ['record' => fn (): string => $this->offered($teacher), 'write' => fn (string $read, array $headers): TestResponse => $this->callOperation('POST', $read.'/accept', ['startsAt' => $starts[0]], [...$headers, 'Idempotency-Key' => 'accept-'.$this->unknownId()->value]), 'meanwhile' => $this->renamed(...), 'stored' => $this->storedOf(...), 'row' => '/api/v1/teachingOffers'],
            'declineTeachingOffer' => ['record' => fn (): string => $this->offered($teacher), 'write' => fn (string $read, array $headers): TestResponse => $this->callOperation('POST', $read.'/decline', ['reason' => 'Another instructor is teaching it this term.'], [...$headers, 'Idempotency-Key' => 'decline-'.$this->unknownId()->value]), 'meanwhile' => $this->renamed(...), 'stored' => $this->storedOf(...), 'row' => '/api/v1/teachingOffers'],
        ];

        $this->assertRefusedWithoutTag($writes, $as);
        $this->assertStaleRefusedAndCurrentTaken($writes, $as);
    }

    public function test_withdrawing_is_refused_without_the_tag_and_from_a_stale_one_and_taken_from_the_current_one(): void
    {
        $teacher = $this->people->withSignIn();
        $made = $this->callers->signedIn($teacher);
        $this->app->make(SignInSessionRepository::class)->verifyFactor($made['session'], SignInFactor::AuthenticatorCode);
        $writes = ['withdrawTeachingOffer' => [
            'record' => fn (): string => $this->offered($teacher),
            'write' => fn (string $read, array $headers): TestResponse => $this->callOperation('DELETE', $read, headers: $headers),
            'meanwhile' => $this->renamed(...),
            'stored' => $this->storedOf(...),
            'row' => '/api/v1/people/'.$teacher->public_id.'/teachingOffers',
        ]];

        $this->assertRefusedWithoutTag($writes, $made['headers']);
        $this->assertStaleRefusedAndCurrentTaken($writes, $made['headers']);
    }

    /**
     * An offer of an instructor's for a program of its own that needs a teacher, through the operation.
     *
     * @param  Person  $teacher  The instructor, made an instructor of the program.
     * @return string The path the offer's writes name it by.
     */
    private function offered(Person $teacher): string
    {
        $program = $this->neededProgram();
        $this->assertTrue($this->app->make(ProgramInstructors::class)->add(null, $program, $teacher));
        $made = $this->callers->signedIn($teacher);
        $this->app->make(SignInSessionRepository::class)->verifyFactor($made['session'], SignInFactor::AuthenticatorCode);

        return '/api/v1/teachingOffers/'.$this->offer($teacher, ['programId' => $program->public_id, 'starts' => $this->starts()], $made['headers'])->assertStatus(201)->json('id');
    }

    /**
     * Rename the instructor who offered, meanwhile, as a change of their details does.
     *
     * @param  string  $read  The path of the offer.
     */
    private function renamed(string $read): void
    {
        $personKey = (new TeachingOffer)->newQuery()->where('public_id', basename($read))->sole()->person_id;
        $this->actors->actingAs(FakeActorContext::person(), static fn (): mixed => DB::transaction(static fn (): bool => (new Person)->newQuery()->whereKey($personKey)->sole()->update(['display_name' => 'Renamed '.bin2hex(random_bytes(3))])));
    }

    /**
     * What is stored of an offer.
     *
     * @param  string  $read  The path of the offer.
     * @return array<string, mixed>
     */
    private function storedOf(string $read): array
    {
        return (array) DB::table('teaching_offers')->where('public_id', basename($read))->first();
    }
}
