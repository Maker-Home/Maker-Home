<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Http\Controllers\Portal\Teaching\SendClassMessage;
use App\Http\Controllers\Portal\Teaching\ShowTeachingCard;
use App\Http\Middleware\AnswerModal;
use App\Services\SignIn\SessionSignInStore;
use App\Support\SignIn\TokenGrant;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;
use Tests\Support\InPlace;

/**
 * Message the class, on an instructor's card of a class (docs/design.md EVT-11, POR-12), with the client
 * faked: the button in the card's foot, drawn disabled where the class answers that the person may not
 * message its people, and absent on a canceled class and on the practice class; the form's line and
 * fields; Send, which sends the subject, the message, email and the form's key once and redraws the foot
 * with the notice; the same key after an unknown outcome; each refusal in the server's words with what
 * was typed kept; and no other press that sends anything.
 */
final class ClassMessageTest extends PortalTestCase
{
    /** The class every test opens. */
    private const string CLASS_WORD = 'woodClass';

    /** Now, for every test: noon of today, where the organization is. */
    private CarbonImmutable $now;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->api->fallback('GET', '/api/v1/events/'.A::id(self::CLASS_WORD).'/checkInTablets', 200, ['items' => []]);
        $this->api->fallback('GET', '/api/v1/people/'.A::id('signedIn').'/reimbursementRequests', 200, ['items' => [], 'nextCursor' => null, 'previousCursor' => null]);
        $this->api->fallback('GET', '/api/v1/courses/'.A::id('course'), 404, A::refusal('notFound', 'This was not found.'));
        $this->now = CarbonImmutable::now('UTC')->setTime(12, 0);
        $this->travelTo($this->now);
        $this->api->fallback('GET', '/api/v1/events/'.A::id(self::CLASS_WORD).'/timeEntries', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/events/'.A::id(self::CLASS_WORD).'/walkInCodes', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/courses', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId.'/instructorApplications', 200, A::list([]));
    }

    /**
     * Sign an instructor in.
     */
    private function signInTeaching(): void
    {
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('access', 'refresh', time() + 600))->toArray()]);
        $this->api->answer('GET', '/api/v1/tokens/current', 200, ['teaching' => true] + A::currentToken($this->personId, $this->sessionId, [], 'Sample Member', 'member@example.org'));
        $this->api->answer('GET', '/api/v1/organization', 200, A::organization('UTC'));
        $this->api->answer('GET', '/api/v1/people/'.$this->personId, 200, self::personAnswer($this->personId, ['memberships' => [], ...self::agreementsIncluded([])]));
    }

    /**
     * The class, from tomorrow evening, as the server answers it to its instructor.
     *
     * @param  bool  $mayMessage  Whether the instructor may message its people now.
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    private function taught(bool $mayMessage = true, array $fields = []): array
    {
        return C::event(self::CLASS_WORD, 'Woodshop basics', $this->now->addDay()->setTime(18, 0), [
            'priceFor' => 'member',
            'yours' => ['registration' => null, 'mayRegister' => false, 'missing' => null, 'toSign' => [], 'paymentUnderWay' => false, 'waitlistEntry' => null, 'mayMoveOrCancel' => false, 'mayMessage' => $mayMessage, 'maySetLinks' => false, 'mayTakeAttendance' => true, 'maySubmitAttendance' => true],
            'instructors' => [['id' => A::id('signedIn'), 'etag' => '"rdca38957793b630deedc159ce6e52fed"', 'name' => 'Sample Member', 'photoUrl' => null]],
            ...$fields,
        ]);
    }

    /**
     * Script the class's card: the class, with nobody registered.
     *
     * @param  array<string, mixed>  $event  The class.
     */
    private function scriptCard(array $event): void
    {
        $this->api->answer('GET', '/api/v1/events/'.A::id(self::CLASS_WORD), 200, $event);
        $this->api->answer('GET', '/api/v1/events/'.A::id(self::CLASS_WORD).'/registrations', 200, A::list([]));
        $this->api->answer('GET', '/api/v1/events/'.A::id(self::CLASS_WORD).'/checkIns', 200, A::list([]));
    }

    /**
     * The broadcast the server answers a message sent with, naming nobody.
     *
     * @return array<string, mixed>
     */
    private static function broadcast(): array
    {
        return [
            'id' => A::id('broadcast'), 'etag' => '"r943c7bdb5fd4a29432336e66989c2918"', 'name' => 'Woodshop basics', 'status' => 'scheduled', 'channels' => ['email'],
            'longVersion' => ['subject' => 'Bring safety glasses', 'body' => 'See you tomorrow.'], 'shortVersion' => null,
            'sendAt' => A::MOMENT, 'sendOrderedBy' => A::personSummary('signedIn', 'Sample Member'), 'startedAt' => null, 'finishedAt' => null, 'canceledAt' => null,
            'results' => [], 'createdAt' => A::MOMENT, 'announcementId' => null,
        ];
    }

    /**
     * The address of the class's card, or of a page under it.
     *
     * @param  string  $under  The path under the card; empty for the card.
     */
    private static function card(string $under = ''): string
    {
        return 'http://localhost/portal/teaching/'.A::id(self::CLASS_WORD).$under;
    }

    /**
     * The calls that sent a message to the class.
     *
     * @return list<array<string, mixed>>
     */
    private function sends(): array
    {
        return $this->api->callsTo('POST', '/api/v1/events/'.A::id(self::CLASS_WORD).'/message');
    }

    public function test_the_foot_offers_message_the_class_before_edit_the_course_and_opening_it_sends_nothing(): void
    {
        $this->signInTeaching();
        $this->scriptCard($this->taught());

        $html = (string) $this->get(self::card())->assertOk()->getContent();

        $foot = InPlace::part($html, 'cardFoot');
        $this->assertStringContainsString('href="'.self::card('/message').'" data-mh-modal data-mh-target="'.ShowTeachingCard::FOOT.'" data-testid="messageClass">Message the class</a>', $html);
        $this->assertLessThan(strpos($foot, 'data-testid="editCourse"'), strpos($foot, 'data-testid="messageClass"'));
        $this->api->answer('GET', '/api/v1/events/'.A::id(self::CLASS_WORD), 200, $this->taught());
        $this->get(self::card('/message'))->assertOk();
        $this->assertSame([], $this->sends());
    }

    public function test_where_the_class_says_the_person_may_not_message_it_the_button_is_drawn_disabled(): void
    {
        $this->signInTeaching();
        $this->scriptCard($this->taught(false));

        $html = (string) $this->get(self::card())->assertOk()->getContent();

        InPlace::assertDisabledIn(InPlace::part($html, 'cardFoot'), 'messageClass');
        $this->assertStringNotContainsString('href="'.self::card('/message').'"', $html);
    }

    public function test_a_canceled_class_draws_no_message_the_class(): void
    {
        $this->signInTeaching();
        $this->scriptCard($this->taught(false, ['cancellation' => ['canceledAt' => A::MOMENT, 'reason' => 'Snow.']]));

        $this->get(self::card())->assertOk()->assertDontSee('data-testid="messageClass"', false);
    }

    public function test_the_practice_class_draws_no_message_the_class(): void
    {
        $this->signInTeaching();

        $this->get('/portal/teaching/practice')->assertOk()->assertSee('data-testid="askToMove"', false)->assertDontSee('data-testid="messageClass"', false);
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/events/'.A::id(self::CLASS_WORD).'/message'));
    }

    public function test_the_form_says_who_it_goes_to_and_asks_the_subject_and_the_message(): void
    {
        $this->signInTeaching();
        $this->api->answer('GET', '/api/v1/events/'.A::id(self::CLASS_WORD), 200, $this->taught());

        $page = $this->get(self::card('/message'));

        self::assertPortalPage($page);
        $page->assertSeeTextInOrder(['Message the class', 'To everyone registered for Woodshop basics, by email. A parent or guardian of anyone under 18 gets it too.', 'Subject', 'Message', 'Send']);
        $page->assertSee('name="subject"', false)->assertSee('maxlength="200"', false)->assertSee('maxlength="20000"', false)
            ->assertSee('action="'.self::card('/message').'"', false);
        $page->assertSeeInOrder(['<textarea', 'name="body"'], false);
    }

    public function test_send_sends_the_message_once_with_its_key_and_redraws_the_foot_with_the_notice(): void
    {
        $this->signInTeaching();
        $meetingCard = self::card('/meetings/'.A::id(self::CLASS_WORD.'m0'));
        $this->api->answer('POST', '/api/v1/events/'.A::id(self::CLASS_WORD).'/message', 201, self::broadcast());

        $this->call('POST', self::card('/message'), ['idempotencyKey' => str_repeat('a', 32), 'subject' => 'Bring safety glasses', 'body' => "See you tomorrow.\nWear closed shoes."], [], [], InPlace::fromModal($meetingCard))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $meetingCard);

        $sends = $this->sends();
        $this->assertCount(1, $sends);
        $this->assertSame(['subject' => 'Bring safety glasses', 'body' => "See you tomorrow.\nWear closed shoes.", 'channels' => ['email']], $sends[0]['body']);
        $this->assertSame(str_repeat('a', 32), $sends[0]['headers']['Idempotency-Key'] ?? null);
        $this->scriptCard($this->taught());
        $html = (string) $this->get($meetingCard, InPlace::read(ShowTeachingCard::FOOT))->assertOk()->getContent();
        $this->assertStringContainsString('data-testid="messageClass"', InPlace::part($html, 'cardFoot'));
        $this->assertStringContainsString('data-mh-notice data-testid="done">'.SendClassMessage::SENT.'</div>', $html);
        $this->assertCount(1, $this->sends());
    }

    public function test_after_a_send_whose_outcome_is_not_known_the_form_draws_the_key_that_was_sent(): void
    {
        $this->signInTeaching();
        $this->api->answer('GET', '/api/v1/events/'.A::id(self::CLASS_WORD), 200, $this->taught());
        $this->api->answer('POST', '/api/v1/events/'.A::id(self::CLASS_WORD).'/message', 503, A::refusal('unavailable', 'The member system is busy. Try again in a minute.'));

        $first = (string) $this->get(self::card('/message'))->assertOk()->getContent();
        $this->assertSame(1, preg_match('/name="idempotencyKey" value="([0-9a-f]{32})"/', $first, $drawn));
        $key = $drawn[1] ?? '';
        $this->from(self::card('/message'))->post(self::card('/message'), ['idempotencyKey' => $key, 'subject' => 'Bring safety glasses', 'body' => 'See you tomorrow.'])->assertRedirect(self::card('/message'));
        $this->api->answer('GET', '/api/v1/events/'.A::id(self::CLASS_WORD), 200, $this->taught());
        $again = (string) $this->get(self::card('/message'))->assertOk()->getContent();

        $this->assertStringContainsString('name="idempotencyKey" value="'.$key.'"', $again, 'Pressing again repeats that sending.');
        $this->assertSame($key, $this->sends()[0]['headers']['Idempotency-Key'] ?? null);
    }

    /**
     * The refusals Send can be answered with: the status, the refusal and its words for the person.
     *
     * @return array<string, array{0: int, 1: array<string, mixed>, 2: string, 3: bool}>
     */
    public static function refusals(): array
    {
        return [
            'canceled' => [409, A::refusal('eventCanceled', 'You can\'t message the people of a canceled class.'), 'You can\'t message the people of a canceled class.', false],
            'no working channel' => [422, A::refusal('noWorkingChannel', 'Email is not set up, so messages can\'t be sent yet.'), 'Email is not set up, so messages can\'t be sent yet.', false],
            'a field' => [400, A::refusal('malformed', 'Some fields aren\'t valid. Check them and try again.', ['subject' => 'The subject must be one line.']), 'The subject must be one line.', true],
        ];
    }

    /**
     * @param  int  $status  The status the server answers with.
     * @param  array<string, mixed>  $refusal  The server's refusal.
     * @param  string  $words  Its words for the person.
     * @param  bool  $atField  Whether it names a field, and is drawn at it too.
     */
    #[DataProvider('refusals')]
    public function test_a_refusal_comes_back_to_the_form_in_the_servers_words_with_what_was_typed(int $status, array $refusal, string $words, bool $atField): void
    {
        $this->signInTeaching();
        $this->api->answer('POST', '/api/v1/events/'.A::id(self::CLASS_WORD).'/message', $status, $refusal);

        $this->from(self::card('/message'))->post(self::card('/message'), ['idempotencyKey' => str_repeat('b', 32), 'subject' => 'Bring glasses', 'body' => 'See you <soon>.'])
            ->assertRedirect(self::card('/message'));

        $this->api->answer('GET', '/api/v1/events/'.A::id(self::CLASS_WORD), 200, $this->taught());
        $page = $this->get(self::card('/message'))->assertOk();
        $page->assertSee('data-testid="refusal"', false)->assertSeeText($words);
        $page->assertSee('value="Bring glasses"', false)->assertSee('See you &lt;soon&gt;.</textarea>', false);
        if ($atField) {
            $page->assertSeeInOrder(['name="subject"', 'The subject must be one line.', 'name="body"'], false);
        }
    }
}
