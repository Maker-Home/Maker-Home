<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use Illuminate\Support\Facades\Blade;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;

/**
 * Messaging the instructor (docs/design.md EVT-46, W-136), with the client faked: Message the instructor on a
 * registration where the server says its person may write, and "Messages closed {day}." once the class's time
 * for messages has passed; the thread, newest first, with "You" for the person's own and "Instructor" for an
 * instructor the server names to nobody; Send, which sends the words once with the form's key; the thread under
 * Teaching with whom it is and Reply, or Message where nobody has written yet; the admin's thread with whom each message went to, Send drawn
 * disabled for an admin without the permission to write; and the roster's count and Messages on a person's
 * sheet.
 */
final class RegistrationMessagesTest extends PortalTestCase
{
    /** The registration every test reads. */
    private const string REGISTRATION = 'registration';

    /**
     * The registration as its read answers it with its messages: an instructor's answer, then the person's own
     * question, newest first.
     *
     * @param  bool  $mayMessage  Whether the person may write now.
     * @param  ?string  $until  When the class's time for messages ends.
     * @param  list<array<string, mixed>>  $deliveries  Whom the newest message went to, as an admin is given it.
     * @return array<string, mixed>
     */
    private function registrationRead(bool $mayMessage = true, ?string $until = '2031-01-15T09:30:00Z', array $deliveries = []): array
    {
        return ['etag' => '"rc76d7828a2dbbfd68826069ec81b4311"', ...C::registrationRead(), 'mayMessage' => $mayMessage, 'mayMessageUntil' => $until, 'messageCount' => 0,
            'included' => ['messages' => A::list([
                $this->message('answer', null, 'instructor', 'Yes, bring a pair.', $deliveries === [] ? null : $deliveries),
                $this->message('question', A::personSummary('signedIn', 'Sample Member'), 'student', 'Do I need safety glasses?', $deliveries === [] ? null : []),
            ])],
            'includable' => ['messages'], 'includeWaiting' => []];
    }

    /**
     * One message as the API answers it.
     *
     * @param  string  $word  Its id's word.
     * @param  ?array<string, mixed>  $writtenBy  Who wrote it, where the caller is given them.
     * @param  string  $writtenAs  What they were to the registration.
     * @param  string  $text  Its words.
     * @param  ?list<array<string, mixed>>  $deliveries  Whom it went to, where the caller is given it.
     * @return array<string, mixed>
     */
    private function message(string $word, ?array $writtenBy, string $writtenAs, string $text, ?array $deliveries = null): array
    {
        return ['id' => A::id($word), 'etag' => '"r'.md5($word).'"', 'registrationId' => A::id(self::REGISTRATION), 'writtenBy' => $writtenBy, 'writtenByIntegrationKey' => null,
            'writtenAs' => $writtenAs, 'arrivedBy' => 'portal', 'text' => $text, 'attachmentsDropped' => $writtenAs === 'instructor' ? 2 : 0, 'createdAt' => A::MOMENT,
            ...($deliveries === null ? [] : ['deliveries' => $deliveries])];
    }

    public function test_the_thread_names_the_person_s_own_as_you_and_an_unnamed_writer_by_what_they_are_and_asks_the_message(): void
    {
        $this->signInAsMember();
        $this->api->respond('GET', '/api/v1/registrations/'.A::id(self::REGISTRATION), 200, $this->registrationRead());

        $page = $this->get('/portal/registrations/'.A::id(self::REGISTRATION).'/messages')->assertOk();

        $page->assertSeeTextInOrder(['Messages about Sample class', 'Instructor', 'Yes, bring a pair.', '2 attachments were not kept.', 'You', 'Do I need safety glasses?', 'Your message', 'Send']);
        $page->assertSee('name="text"', false)->assertSee('maxlength="4000"', false);
        $this->assertSame(['messages'], [$this->api->callsTo('GET', '/api/v1/registrations/'.A::id(self::REGISTRATION))[0]['query']['include'] ?? null]);
    }

    public function test_once_the_time_for_messages_has_passed_the_thread_says_so_and_draws_no_send(): void
    {
        $this->signInAsMember();
        $this->api->respond('GET', '/api/v1/registrations/'.A::id(self::REGISTRATION), 200, $this->registrationRead(false, '2020-01-15T09:30:00Z'));

        $page = $this->get('/portal/registrations/'.A::id(self::REGISTRATION).'/messages')->assertOk();

        $page->assertSee('data-testid="messagesClosed"', false)->assertSeeText('Messages closed Wed 15 Jan.')->assertDontSee('name="text"', false);
    }

    public function test_send_sends_the_words_once_with_the_form_s_key_and_lands_on_the_thread(): void
    {
        $this->signInAsMember();
        $this->api->respond('POST', '/api/v1/registrations/'.A::id(self::REGISTRATION).'/messages', 201, $this->message('sent', A::personSummary('signedIn', 'Sample Member'), 'student', 'Can I come late?'));

        $this->post('/portal/registrations/'.A::id(self::REGISTRATION).'/messages', ['idempotencyKey' => str_repeat('b', 32), 'text' => "Can I come late?\nAround seven."])
            ->assertRedirect('/portal/registrations/'.A::id(self::REGISTRATION).'/messages');

        $sends = $this->api->callsTo('POST', '/api/v1/registrations/'.A::id(self::REGISTRATION).'/messages');
        $this->assertCount(1, $sends);
        $this->assertSame(['text' => "Can I come late?\nAround seven."], $sends[0]['body']);
        $this->assertSame(str_repeat('b', 32), $sends[0]['headers']['Idempotency-Key'] ?? null);
    }

    public function test_once_the_time_has_passed_a_registration_reads_messages_closed_and_before_it_nothing(): void
    {
        $closed = Blade::render("@include('portal.registrations.messagesClosed', ['open' => false, 'until' => new \\DateTimeImmutable('2020-01-15T09:30:00Z')])");
        $canceled = Blade::render("@include('portal.registrations.messagesClosed', ['open' => false, 'until' => new \\DateTimeImmutable('2999-01-15T09:30:00Z')])");

        $this->assertStringContainsString('Messages closed Wed 15 Jan.', $closed);
        $this->assertSame('', trim($canceled), 'A registration that may not be written about, before the time has passed, draws nothing.');
    }

    public function test_the_thread_under_teaching_says_whom_it_is_with_and_asks_a_reply(): void
    {
        $this->signInAsMember();
        $this->api->respond('GET', '/api/v1/sessions/'.A::id('event'), 200, C::session('event', 'Woodshop basics', new \DateTimeImmutable('2030-01-16 18:00', new \DateTimeZone('UTC'))));
        $this->api->respond('GET', '/api/v1/registrations/'.A::id(self::REGISTRATION).'/messages', 200, A::list([
            $this->message('question', A::personSummary('student', 'Sample Student'), 'student', 'Do I need safety glasses?'),
        ]));

        $this->api->respond('PUT', '/api/v1/registrations/'.A::id(self::REGISTRATION).'/messages/readMark', 204);

        $page = $this->get('/portal/teaching/'.A::id('event').'/registrations/'.A::id(self::REGISTRATION).'/messages')->assertOk();

        $page->assertSeeTextInOrder(['Messages about Woodshop basics, Wed 16 Jan', 'With Sample Student', 'Sample Student', 'Do I need safety glasses?', 'Reply', 'Send']);
        $page->assertSee('action="http://localhost/portal/teaching/'.A::id('event').'/registrations/'.A::id(self::REGISTRATION).'/messages"', false);
        $this->assertCount(1, $this->api->callsTo('PUT', '/api/v1/registrations/'.A::id(self::REGISTRATION).'/messages/readMark'), 'Opening the thread marks it read.');
        $this->assertMatchesRegularExpression('#data-mh-modal-stays data-mh-modal-changes#', (string) $page->getContent(), 'The card under the dialog is redrawn once it closes.');
    }

    public function test_an_empty_thread_under_teaching_asks_a_message(): void
    {
        $this->signInAsMember();
        $this->api->respond('GET', '/api/v1/sessions/'.A::id('event'), 200, C::session('event', 'Woodshop basics', new \DateTimeImmutable('2030-01-16 18:00', new \DateTimeZone('UTC'))));
        $this->api->respond('GET', '/api/v1/registrations/'.A::id(self::REGISTRATION).'/messages', 200, A::list([]));
        $this->api->respond('PUT', '/api/v1/registrations/'.A::id(self::REGISTRATION).'/messages/readMark', 204);

        $page = $this->get('/portal/teaching/'.A::id('event').'/registrations/'.A::id(self::REGISTRATION).'/messages')->assertOk();

        $page->assertSeeTextInOrder(['Messages about Woodshop basics, Wed 16 Jan', 'Message', 'Send']);
        $page->assertDontSeeText('Reply');
    }

    public function test_the_roster_row_draws_a_badge_of_the_messages_filled_while_one_is_unread_and_the_sheet_offers_messages(): void
    {
        $unread = Blade::render('<x-feature::sessions.roster.row name="Sample Person" :messages="2" :unread="1" messages-href="/thread" :editable="false" />');
        $read = Blade::render('<x-feature::sessions.roster.row name="Sample Person" :messages="1" messages-href="/thread" :editable="false" />');
        $none = Blade::render('<x-feature::sessions.roster.row name="Sample Person" messages-href="/thread" :editable="false" />');
        $sheet = Blade::render('<x-feature::sessions.roster.sheet name="Sample Person" back="/back" messages="/thread" :message-count="2" />');

        $this->assertMatchesRegularExpression('#<a class="btn mh-btn--soft mh-roster__messages" href="/thread" data-mh-modal aria-label="2 messages with Sample Person" data-mh-unread="true" data-mh-target="[^"]+" data-testid="rosterRowMessages">#', $unread, 'An unread message fills the badge.');
        $this->assertMatchesRegularExpression('#<a class="btn btn-outline-primary mh-roster__messages" href="/thread" data-mh-modal aria-label="1 message with Sample Person" data-mh-target="[^"]+" data-testid="rosterRowMessages">#', $read, 'All read, the badge is plain.');
        $this->assertStringNotContainsString('rosterRowMessages', $none);
        $this->assertStringNotContainsString('1 message<', $read, 'The count stands in the badge, not under the line.');
        $this->assertStringContainsString('href="/thread"', $sheet);
        $this->assertStringContainsString('Messages (2)', $sheet);
    }
}
