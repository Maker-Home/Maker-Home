<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Http\Controllers\Portal\Teaching\SetSessionNote;
use App\Http\Controllers\Portal\Teaching\ShowTeachingCard;
use App\Http\Middleware\RespondToModal;
use App\Services\SignIn\SessionSignInStore;
use App\Support\Kit\NoPermission;
use App\Support\SignIn\TokenGrant;
use Carbon\CarbonImmutable;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;
use Tests\Support\InPlace;

/**
 * A session's note on an instructor's card of the session (docs/design.md EVT-11; answer 7 of the shape), with
 * the client faked: Note in the card's foot opens the form in the modal, whose Save sends changeSession with
 * the note alone and the session's tag, and lands on the card saying the note was saved; for a person the
 * session's read does not name among its instructors, who may not change every session, Note is drawn
 * disabled with the kit's sentence and the form draws no field.
 */
final class SessionNoteTest extends PortalTestCase
{
    /** The session every test opens. */
    private const string SESSION_WORD = 'woodClass';

    /** The session's version tag, as its read gives it. */
    private const string TAG = '"r5a1e0c6a4b2d8f9e7c3b1a0d9e8f7c6b"';

    /** Now, for every test: noon of today, where the organization is. */
    private CarbonImmutable $now;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->api->fallback('GET', '/api/v1/sessions/'.A::id(self::SESSION_WORD).'/checkInTablets', 200, ['items' => []]);
        $this->api->fallback('GET', '/api/v1/people/'.A::id('signedIn').'/reimbursementRequests', 200, ['items' => [], 'nextCursor' => null, 'previousCursor' => null]);
        $this->api->fallback('GET', '/api/v1/programs/'.A::id('program'), 404, A::refusal('notFound', 'This was not found.'));
        $this->now = CarbonImmutable::now('UTC')->setTime(12, 0);
        $this->travelTo($this->now);
        $this->api->fallback('GET', '/api/v1/sessions/'.A::id(self::SESSION_WORD).'/timeEntries', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/sessions/'.A::id(self::SESSION_WORD).'/walkInCodes', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/sessions/'.A::id(self::SESSION_WORD).'/registrations', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/sessions/'.A::id(self::SESSION_WORD).'/checkIns', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/programs', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId.'/instructorApplications', 200, A::list([]));
    }

    public function test_note_sends_the_note_alone_with_the_sessions_tag_and_lands_on_the_card_saying_note_saved(): void
    {
        $this->signInTeaching();
        $this->api->fallback('GET', '/api/v1/sessions/'.A::id(self::SESSION_WORD), 200, $this->taught());
        $this->api->respond('PATCH', '/api/v1/sessions/'.A::id(self::SESSION_WORD), 200, $this->taught(['note' => 'Bring a pencil.']));

        $card = (string) $this->get(self::card('/options'))->assertOk()->getContent();
        $form = (string) $this->get(self::card('/note'))->assertOk()->getContent();
        $this->call('PATCH', self::card('/note'), ['etag' => self::TAG, SetSessionNote::FIELD => 'Bring a pencil.'], [], [], InPlace::fromModal(self::card()))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, self::card());
        $after = (string) $this->get(self::card(), InPlace::read(ShowTeachingCard::LINKS))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#href="'.preg_quote(self::card('/note'), '#').'" data-mh-modal(="")? data-mh-target="'.ShowTeachingCard::LINKS.'" data-testid="sessionNote">Note</a>#', InPlace::part($card, 'cardFoot'), 'Note, among the class\'s options, opens its form in the modal.');
        $this->assertStringContainsString('action="'.self::card('/note').'"', $form);
        $this->assertStringContainsString('name="_method" value="PATCH"', $form);
        $this->assertStringContainsString('value="'.e(self::TAG).'"', $form);
        $this->assertStringContainsString('Bring safety glasses.</textarea>', $form, 'The form starts with the session\'s note.');
        $changes = $this->api->callsTo('PATCH', '/api/v1/sessions/'.A::id(self::SESSION_WORD));
        $this->assertCount(1, $changes);
        $this->assertSame(['note' => 'Bring a pencil.'], $changes[0]['body'], 'The note alone.');
        $this->assertSame(self::TAG, $changes[0]['headers']['If-Match'] ?? null);
        $this->assertStringContainsString('data-mh-notice data-testid="done">'.SetSessionNote::SAVED.'</div>', $after);
    }

    public function test_note_is_drawn_disabled_with_the_kits_sentence_for_a_person_the_session_does_not_name_who_may_not_change_sessions(): void
    {
        $this->signInTeaching();
        $notTheirs = $this->taught(['instructors' => [['id' => A::id('another'), 'etag' => '"rdca38957793b630deedc159ce6e52fee"', 'name' => 'Another Teacher', 'photoUrl' => null]]]);
        $this->api->fallback('GET', '/api/v1/sessions/'.A::id(self::SESSION_WORD), 200, $notTheirs);

        $card = (string) $this->get(self::card('/options'))->assertOk()->getContent();
        $form = (string) $this->get(self::card('/note'))->assertOk()->getContent();

        InPlace::assertDisabledIn(InPlace::part($card, 'cardFoot'), 'sessionNote');
        $this->assertStringNotContainsString('href="'.self::card('/note').'"', $card);
        $this->assertStringContainsString('data-testid="sessionNoteNotAllowed">'.NoPermission::WORDS, $form, 'The form says only that.');
        $this->assertStringNotContainsString('name="note"', $form, 'And draws no field.');
        $this->assertSame([], $this->api->callsTo('PATCH', '/api/v1/sessions/'.A::id(self::SESSION_WORD)));
    }

    public function test_a_host_of_an_event_on_no_programs_list_of_instructors_is_offered_note(): void
    {
        $this->signInTeaching(false);
        $this->api->fallback('GET', '/api/v1/sessions/'.A::id(self::SESSION_WORD), 200, $this->taught(['type' => 'event']));

        $card = (string) $this->get(self::card('/options'))->assertOk()->getContent();
        $form = (string) $this->get(self::card('/note'))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#href="'.preg_quote(self::card('/note'), '#').'" data-mh-modal(="")? data-mh-target="'.ShowTeachingCard::LINKS.'" data-testid="sessionNote">Note</a>#', InPlace::part($card, 'cardFoot'), 'The session names them its host, which is enough.');
        $this->assertStringContainsString('Bring safety glasses.</textarea>', $form);
    }

    /**
     * Sign an instructor in, or a host of an event who is on no program's list of instructors.
     *
     * @param  bool  $teaching  Whether they are on a program's list of instructors.
     */
    private function signInTeaching(bool $teaching = true): void
    {
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('access', 'refresh', time() + 600))->toArray()]);
        $this->api->respond('GET', '/api/v1/tokens/current', 200, ['teaching' => $teaching] + A::currentToken($this->personId, $this->signInSessionId, [], 'Sample Member', 'member@example.org'));
        $this->api->respond('GET', '/api/v1/organization', 200, A::organization('UTC'));
        $this->api->respond('GET', '/api/v1/people/'.$this->personId, 200, self::personResponse($this->personId, ['memberships' => [], ...self::agreementsIncluded([])]));
    }

    /**
     * The session, from tomorrow evening, as the server answers it to its instructor, with its note.
     *
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    private function taught(array $fields = []): array
    {
        return C::session(self::SESSION_WORD, 'Woodshop basics', $this->now->addDay()->setTime(18, 0), [
            'etag' => self::TAG,
            'priceFor' => 'member',
            'note' => 'Bring safety glasses.',
            'yours' => ['registration' => null, 'mayRegister' => false, 'missing' => null, 'toSign' => [], 'paymentUnderWay' => false, 'waitlistEntry' => null, 'mayMoveOrCancel' => false, 'mayMessage' => true, 'maySetLinks' => true, 'mayTakeAttendance' => true, 'maySubmitAttendance' => true],
            'instructors' => [['id' => $this->personId, 'etag' => '"rdca38957793b630deedc159ce6e52fed"', 'name' => 'Sample Member', 'photoUrl' => null]],
            ...$fields,
        ]);
    }

    /**
     * The address of the session's card, or of a page under it.
     *
     * @param  string  $under  The path under the card; empty for the card.
     */
    private static function card(string $under = ''): string
    {
        return 'http://localhost/portal/teaching/'.A::id(self::SESSION_WORD).$under;
    }
}
