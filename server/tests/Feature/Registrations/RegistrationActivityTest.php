<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\People\PersonMerger;
use App\Enums\Activity\ActivityType;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Registrations\RegistrationActivity;
use App\Http\Requests\Activity\ListPersonActivityRequest;
use App\Listeners\Registrations\CancelRegistrationsOfCanceledSession;
use App\Models\People\Person;
use App\Models\Registrations\CheckIn;
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use App\Services\Activity\ActivitySources;
use App\Services\Sessions\SessionRepository;
use App\Services\Sessions\SessionRules;
use App\Support\Activity\ActivityLine;
use App\Support\Api\MergedBound;
use App\Support\Hooks\HookAnnouncement;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;
use Tests\Feature\NoShows\NoShowsTestCase;
use Tests\Support\Activity\ReadsUnderMirrors;

/**
 * The registration lines of a person's activity (docs/design.md ADM-2, R525, EVT-7, EVT-9, EVT-10,
 * EVT-21, MEM-14): a registration made, canceled and completed, each check-in, and each
 * no-show as the ladder works it out from the submitted attendance, newest first, each with its session; a registration of a canceled session; a guest, who has no line of their own;
 * a child's lines under the child and not the guardian who registered them; two pages that neither repeat
 * nor skip a line; a caller without the permission to see the person's registrations is given none and is
 * not offered the type; a merged person's lines are read under the person kept; and a page is read in the
 * same statements whatever its limit.
 *
 * The tests that take seconds, checking people in at classes days apart, are in the group `slow`.
 */
final class RegistrationActivityTest extends NoShowsTestCase
{
    use ReadsUnderMirrors;

    /**
     * Call an operation, as the base class does, forgetting the form request of the list after it.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  ?array<string, mixed>  $body  The JSON body; null sends none.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    #[\Override]
    protected function callOperation(string $method, string $uri, ?array $body = null, array $headers = []): TestResponse
    {
        $response = parent::callOperation($method, $uri, $body, $headers);
        $this->app->forgetInstance(ListPersonActivityRequest::class);

        return $response;
    }

    #[Group('slow')]
    public function test_each_line_comes_from_its_record_with_its_facts_newest_first(): void
    {
        $person = $this->member(null);
        $made = $this->history($person);
        $source = $this->app->make(ActivitySources::class)->sourceOf(ActivityType::Registration);

        $lines = $source->listLines($person, MergedBound::newest(), 20);

        $this->assertSame([
            [RegistrationActivity::Completed, $made['twice']->public_id],
            [RegistrationActivity::Missed, $made['missed']->public_id],
            [RegistrationActivity::Attended, $made['checkIn']],
            [RegistrationActivity::Registered, $made['missed']->public_id],
            [RegistrationActivity::Canceled, $made['canceled']->public_id],
            [RegistrationActivity::Registered, $made['canceled']->public_id],
            [RegistrationActivity::Registered, $made['twice']->public_id],
        ], array_map(static fn (ActivityLine $line): array => [$line->what, $line->recordId->value], $lines));
        $twice = $this->sessionOf($made['twice']);
        $missed = $this->sessionOf($made['missed']);
        $this->assertSame(['sessionId' => $twice->public_id, 'event' => $this->titleOf($twice)], ApiTestCase::withoutTags($lines[0]->details));
        $this->assertSame(['sessionId' => $missed->public_id, 'event' => $this->titleOf($missed)], ApiTestCase::withoutTags($lines[1]->details));
        $this->assertEquals($missed->ends_at->toDateTimeImmutable(), $lines[1]->at, 'A no-show is at the end of the class missed.');
        $this->assertSame(['sessionId' => $twice->public_id, 'event' => $this->titleOf($twice)], ApiTestCase::withoutTags($lines[2]->details));
        $canceled = $this->sessionOf($made['canceled']);
        $this->assertSame(['sessionId' => $canceled->public_id, 'event' => $this->titleOf($canceled)], ApiTestCase::withoutTags($lines[4]->details));
        $this->assertSame([], $source->listLines($this->member(null), MergedBound::newest(), 20));
    }

    public function test_a_registration_of_a_canceled_event_gives_its_registered_and_canceled_lines_and_no_no_show(): void
    {
        $person = $this->member(null);
        $session = $this->aClass();
        $registration = $this->registered($session, $person);
        $this->travel(1)->minutes();
        $this->assertInstanceOf(Session::class, $this->app->make(SessionRepository::class)->cancel($session, 'The room flooded.'));
        // The registrations part cancels each registration of the session when the hook reaches it.
        $this->app->make(CancelRegistrationsOfCanceledSession::class)->handle(new HookAnnouncement($this->unknownId(), HookName::SessionCanceled, HookAnnouncement::VERSION, CarbonImmutable::now()->toDateTimeImmutable(), ['sessionId' => $session->public_id], [], [], null, null, null));
        $this->travelTo($session->ends_at->addDay());

        $lines = $this->app->make(ActivitySources::class)->sourceOf(ActivityType::Registration)->listLines($person, MergedBound::newest(), 20);

        $this->assertSame([[RegistrationActivity::Canceled, $registration->public_id], [RegistrationActivity::Registered, $registration->public_id]], array_map(static fn (ActivityLine $line): array => [$line->what, $line->recordId->value], $lines));
    }

    public function test_a_guest_has_no_line_of_their_own(): void
    {
        $person = $this->member(null);
        $session = $this->aClass();
        $registration = $this->registered($session, $person);
        DB::transaction(static function () use ($registration): void {
            $registration->guest_count = 2;
            $registration->save();
        });
        $this->attendAt($registration);

        $lines = $this->app->make(ActivitySources::class)->sourceOf(ActivityType::Registration)->listLines($person, MergedBound::newest(), 20);

        $this->assertSame([RegistrationActivity::Attended, RegistrationActivity::Registered], array_map(static fn (ActivityLine $line): \BackedEnum => $line->what, $lines), 'One line for each thing the person did, none for their guests.');
    }

    public function test_a_childs_lines_are_under_the_child_and_not_under_the_guardian_who_registered_them(): void
    {
        ['guardian' => $guardian, 'minor' => $child] = $this->people->guardianAndMinor(15);
        $this->signAgreement($guardian);
        $this->signAgreement($child, $guardian);
        $session = $this->sessions->twoPriceClass($this->ground->area(), $this->category, $this->ground->twoPriceProgram($this->money(0), $this->money(0), $this->money(0)), $this->at(3));
        $registration = $this->registrations->registered($session, $child, [], $guardian)->registrations[0];
        $source = $this->app->make(ActivitySources::class)->sourceOf(ActivityType::Registration);

        $this->assertSame([$registration->public_id], array_map(static fn (ActivityLine $line): string => $line->recordId->value, $source->listLines($child, MergedBound::newest(), 20)));
        $this->assertSame([], $source->listLines($guardian, MergedBound::newest(), 20));
    }

    #[Group('slow')]
    public function test_two_pages_neither_repeat_nor_skip_a_line(): void
    {
        $person = $this->member(null);
        $this->history($person);
        $as = $this->ownReader($person);
        $whole = $this->callOperation('GET', $this->activityOf($person).'?types=registration', headers: $as)->assertStatus(200);
        $this->assertCount(7, (array) $whole->json('items'));

        $walked = [];
        $cursor = null;
        $pages = 0;
        do {
            $page = $this->callOperation('GET', $this->activityOf($person).'?types=registration&limit=5'.($cursor === null ? '' : '&cursor='.urlencode($cursor)), headers: $as)->assertStatus(200);
            $walked = [...$walked, ...(array) $page->json('items')];
            $cursor = $page->json('nextCursor');
            $pages++;
        } while (is_string($cursor) && $pages < 4);

        $this->assertSame(2, $pages);
        $this->assertSame((array) $whole->json('items'), $walked);
        $whole->assertJsonPath('items.0.type', 'registration')->assertJsonPath('items.0.what', 'completed');

        $this->assertReadsUnderMirrors($this->app->make(ActivitySources::class)->sourceOf(ActivityType::Registration), $person);
    }

    public function test_a_caller_without_the_permission_to_see_the_registrations_is_given_none_and_not_offered_the_type(): void
    {
        $person = $this->member(null);
        $this->registered($this->aClass(), $person);
        // An admin of people, without the view level of sessions.
        [, $admin] = $this->signedIn([Permission::MembersActivityView, Permission::MembersPersonView, Permission::MembersPersonPhotoView], person: $this->member(null));

        $answer = $this->callOperation('GET', $this->activityOf($person), headers: $admin)->assertStatus(200);

        $this->assertNotContains('registration', (array) $answer->json('offeredTypes'));
        $this->assertNotContains('registration', array_column((array) $answer->json('items'), 'type'));
        // The person's own lines of other types (an agreement they signed, their membership) stand beside it.
        $own = $this->callOperation('GET', $this->activityOf($person), headers: $this->ownReader($person))->assertStatus(200);
        $registrations = array_values(array_filter((array) $own->json('items'), static fn (array $line): bool => $line['type'] === 'registration'));
        $this->assertSame('registered', $registrations[0]['what'] ?? null);
    }

    public function test_a_merged_persons_lines_are_read_under_the_person_kept(): void
    {
        $kept = $this->member(null);
        $merged = $this->member(null);
        $keptsOwn = $this->registered($this->aClass(3), $kept);
        $this->travel(1)->minutes();
        $mergedsOwn = $this->registered($this->aClass(4), $merged);

        $answer = $this->app->make(PersonMerger::class)->merge($kept, $merged, $kept);
        $this->assertInstanceOf(Person::class, $answer, $answer instanceof Person ? '' : $answer->devMessage);

        $lines = $this->app->make(ActivitySources::class)->sourceOf(ActivityType::Registration)->listLines($kept, MergedBound::newest(), 20);
        $this->assertSame([$mergedsOwn->public_id, $keptsOwn->public_id], array_map(static fn (ActivityLine $line): string => $line->recordId->value, $lines));
        $this->callOperation('GET', $this->activityOf($merged), headers: $this->ownReader($kept))->assertStatus(404);
    }

    #[Group('slow')]
    public function test_a_page_is_read_in_the_same_statements_whatever_its_limit(): void
    {
        $person = $this->member(null);
        $this->history($person);
        $as = $this->ownReader($person);

        $this->assertSame($this->statementsOf($this->activityOf($person).'?types=registration&limit=2', $as, 2), $this->statementsOf($this->activityOf($person).'?types=registration&limit=7', $as, 7));
    }

    /**
     * A person's registrations with one of each line: one checked in and completed; one canceled; and one a no-show once its attendance is submitted; each step a minute
     * or more after the last.
     *
     * @param  Person  $person  The person.
     * @return array{twice: Registration, canceled: Registration, missed: Registration, checkIn: string}
     */
    private function history(Person $person): array
    {
        $twice = $this->registered($this->aClass(3), $person);
        $this->travel(1)->minutes();
        $canceled = $this->registered($this->aClass(4), $person);
        $this->travel(1)->minutes();
        $this->registrations->canceled($canceled, $person);
        $this->travel(1)->minutes();
        $missed = $this->registered($this->aClass(5), $person);
        $checkIn = $this->attendAt($twice);
        // Never checked in, so submitting the session's attendance makes it a no-show.
        $this->submit($this->sessionOf($missed));
        $this->travelTo($this->sessionOf($missed)->ends_at->addMinute());
        $this->callOperationFromRead('PUT', '/api/v1/registrations/'.$twice->public_id.'/completion', ['status' => 'completed'], $this->attendanceTaker())->assertStatus(200);

        return ['twice' => $twice, 'canceled' => $canceled, 'missed' => $missed, 'checkIn' => $checkIn];
    }

    /**
     * Check a registration in at its session's start.
     *
     * @param  Registration  $registration  The registration.
     * @return string The check-in's id.
     */
    private function attendAt(Registration $registration): string
    {
        $session = $this->sessionOf($registration);
        $this->travelTo($session->starts_at);
        $this->checkIn($session, $registration, $this->attendanceTaker())->assertStatus(201);

        return $this->stored(CheckIn::class)->where('registration_id', $registration->id)->sole()->public_id;
    }

    /**
     * The session of a registration.
     *
     * @param  Registration  $registration  The registration.
     */
    private function sessionOf(Registration $registration): Session
    {
        return $this->stored(Session::class)->whereKey($registration->session_id)->sole();
    }

    /**
     * The title of an event, a class's its program's name.
     *
     * @param  Session  $session  The session.
     */
    private function titleOf(Session $session): string
    {
        return $this->app->make(SessionRules::class)->of([$session])[$session->id]->title;
    }

    /**
     * The headers of an admin who takes attendance, signed in now.
     *
     * @return array<string, string>
     */
    private function attendanceTaker(): array
    {
        return $this->signedIn([Permission::EventsSessionSubmitAttendance, Permission::EventsAttendanceEdit, Permission::EventsCheckInDelete, Permission::EventsCheckInEdit, Permission::EventsSessionPurchaseView, Permission::EventsRegistrationView, Permission::EventsSessionWaitlistEntryView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::EventsCheckInCreate, Permission::EventsRegistrationSearchView, Permission::EventsRosterView, Permission::EventsSessionView, Permission::EventsCheckInSignatureRequestCreate], person: $this->member(null))[1];
    }

    /**
     * The headers of the person, signed in now with a role that reads people's activity, who sees their
     * own registrations through being that person.
     *
     * @param  Person  $person  The person.
     * @return array<string, string>
     */
    private function ownReader(Person $person): array
    {
        return $this->signedIn([Permission::MembersActivityView, Permission::MembersPersonView, Permission::MembersPersonPhotoView], person: $person)[1];
    }

    /**
     * The path of a person's activity.
     *
     * @param  Person  $person  The person.
     */
    private function activityOf(Person $person): string
    {
        return '/api/v1/people/'.$person->public_id.'/activity';
    }

    /**
     * How many statements one read of a list makes, after the same read once before.
     *
     * @param  string  $path  The list's path.
     * @param  array<string, string>  $headers  The caller's.
     * @param  int  $items  How many items it must give.
     */
    private function statementsOf(string $path, array $headers, int $items): int
    {
        $this->callOperation('GET', $path, headers: $headers)->assertStatus(200)->assertJsonCount($items, 'items');
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $this->callOperation('GET', $path, headers: $headers)->assertStatus(200)->assertJsonCount($items, 'items');

            return count(DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }
}
