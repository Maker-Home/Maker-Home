<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\SignIn\SignInFactor;
use App\Models\People\Person;
use App\Models\Sessions\Session;
use App\Services\Sessions\SessionInstructors;
use App\Services\Sessions\SessionResources;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Why a class is closed to its instructor (docs/design.md EVT-11, POR-12): the session's read tells a person
 * named to teach it, who holds no role, why they take no attendance at it, in the sentence the teaching card
 * shows: a draft, which its named instructor reads, and one past the organization's days after it ended. One
 * in their reach says nothing, and a draft is still refused to a person who does not teach it.
 */
final class TeachingClosedReasonTest extends AttendanceTestCase
{
    public function test_a_draft_is_read_by_its_named_instructor_with_why_and_refused_to_anyone_else(): void
    {
        [$session, $teacher] = $this->taughtClass();
        // No operation takes a published session back to a draft; the row is written so.
        $session->published_at = null;
        $this->assertTrue(DB::transaction(static fn (): bool => $session->save()));

        $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $this->live($teacher))->assertStatus(200)
            ->assertJsonPath('teachingClosedReason', SessionResources::DRAFT_CLOSED)
            ->assertJsonPath('yours.mayTakeAttendance', false);
        $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $this->live($this->member(null)))->assertStatus(403)
            ->assertJsonPath('error.code', 'permissionMissing');
    }

    public function test_a_class_past_the_days_after_it_ended_says_so_and_one_in_reach_says_nothing(): void
    {
        [$session, $teacher] = $this->taughtClass();
        $instructors = $this->app->make(SessionInstructors::class);
        $closes = $instructors->getAuthorizationEndsAt($session->ends_at);

        $this->travelTo(CarbonImmutable::instance($closes)->subSecond());
        $this->assertArrayNotHasKey('teachingClosedReason', (array) $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $this->live($teacher))->assertStatus(200)->json());

        $this->travelTo(CarbonImmutable::instance($closes));
        $days = $instructors->getDaysAfterEnd();
        $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $this->live($teacher))->assertStatus(200)
            ->assertJsonPath('teachingClosedReason', 'This session ended more than '.$days.' '.($days === 1 ? 'day' : 'days').' ago. An admin takes its attendance now.');
    }

    /**
     * A class its instructor, a member who holds no role, teaches, with one person registered.
     *
     * @return array{0: Session, 1: Person}
     */
    private function taughtClass(): array
    {
        $session = $this->aClass();
        $teacher = $this->member(null);
        $this->teach($session, [$teacher]);
        $this->registered($session);

        return [$session, $teacher];
    }

    /**
     * A person signed in with a second factor just proven, so the relationship `instructor` holds where it can.
     *
     * @param  Person  $person  The person.
     * @return array<string, string> The header that names them.
     */
    private function live(Person $person): array
    {
        $made = $this->callers->signedIn($person);
        $this->app->make(SignInSessionRepository::class)->verifyFactor($made['session'], SignInFactor::AuthenticatorCode);

        return $made['headers'];
    }
}
