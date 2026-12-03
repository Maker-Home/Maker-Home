<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\People\PersonMessagesReader;
use App\Http\Controllers\Admin\People\SendAdminMessage;
use App\Http\Middleware\AnswerModal;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Kit\NoPermission;
use Tests\Support\InPlace;

/**
 * An admin messages a person from the Messages section of their page (docs/design.md ADM-2, MSG-8): the
 * Messages card's Message opens its form in a modal; Send sends the text with the form's idempotency key and
 * redraws the card with the done line; a refusal stands in the form in the server's words; Message is drawn
 * disabled, and a press is refused, for a caller who may not send it. The card draws the messages admins wrote
 * above the messages sent, each with its writer as a link, its text and when, and a later page of each from
 * its own list by its own cursor.
 */
final class AdminMessageTest extends AdminTestCase
{
    private const string PERSON = '/api/v1/people/'.self::OTHER;

    private const string PAGE = '/admin/people/'.self::OTHER;

    /** Where a sent message leads back to: the page, at the Messages section. */
    private const string MESSAGES = '/admin/people/'.self::OTHER.'#messages';

    public function test_message_opens_its_form_and_send_sends_the_text_with_a_key_and_redraws_the_card_in_place(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MessagesMessageView, PermissionKey::MembersAdminMessageCreate, PermissionKey::MembersAdminMessageView);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER, self::given([], [])));
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->answer('POST', self::PERSON.'/adminMessages', 201, self::adminMessage('AdminMessageAdminMes01', 'See you <Saturday>.'));
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER, self::given([self::adminMessage('AdminMessageAdminMes01', 'See you <Saturday>.')], [])));

        $page = $this->get(self::PAGE)->assertOk();
        $form = $this->get(self::PAGE.'/adminMessages/new')->assertOk();
        $this->call('POST', self::PAGE.'/adminMessages', ['text' => 'See you <Saturday>.', IdempotencyKeys::FIELD => 'key-one'], [], [], InPlace::fromModal('http://localhost'.self::PAGE))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, 'http://localhost'.self::MESSAGES);
        $redrawn = (string) $this->get(self::PAGE, InPlace::read(PersonMessagesReader::MESSAGES))->assertOk()->getContent();

        $page->assertSee('href="http://localhost'.self::PAGE.'/adminMessages/new" data-mh-modal data-mh-target="'.PersonMessagesReader::MESSAGES.'" data-testid="messagePerson"', false);
        $page->assertSeeInOrder(['From admins', 'No messages from admins.', 'All messages'], false);
        $form->assertSee('data-mh-modal-body', false)->assertSee('Sample Person')->assertSee('maxlength="4000"', false)->assertSee('>Send</button>', false);
        $form->assertSee('name="'.IdempotencyKeys::FIELD.'"', false);
        $this->assertSame([['text' => 'See you <Saturday>.']], array_column($this->api->callsTo('POST', self::PERSON.'/adminMessages'), 'body'));
        $this->assertSame('key-one', $this->api->callsTo('POST', self::PERSON.'/adminMessages')[0]['headers']['Idempotency-Key'] ?? null);
        $card = InPlace::part($redrawn, 'messagesList');
        $this->assertStringContainsString('data-mh-notice data-testid="done">'.SendAdminMessage::SENT.'</div>', $redrawn);
        $this->assertStringContainsString('See you &lt;Saturday&gt;.', $card, 'The text is drawn as plain text.');
    }

    public function test_a_refusal_stands_in_the_form_in_the_servers_words_with_what_was_typed(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersAdminMessageCreate);
        $this->api->always('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->answer('POST', self::PERSON.'/adminMessages', 422, self::refusal('noWorkingChannel', "You can't message this person. They have no email or chat account that works."));
        $form = self::PAGE.'/adminMessages/new';

        $this->post(self::PAGE.'/adminMessages', ['text' => 'Are you there?', IdempotencyKeys::FIELD => 'key-two'])->assertRedirect('http://localhost'.$form);
        $again = $this->get($form)->assertOk();

        $again->assertSee("You can't message this person. They have no email or chat account that works.")->assertSee('Are you there?');
    }

    public function test_message_is_drawn_disabled_and_a_press_is_refused_for_a_caller_who_may_not_send_it(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MessagesMessageView);
        $this->api->always('GET', self::PERSON, 200, self::person(self::OTHER, ['included' => ['messages' => self::page([])], 'includable' => ['messages'], 'includeWaiting' => []]));

        $page = $this->get(self::PAGE)->assertOk();
        $this->post(self::PAGE.'/adminMessages', ['text' => 'Hello.', IdempotencyKeys::FIELD => 'key-three'])->assertRedirect('http://localhost'.self::PAGE.'/adminMessages/new');

        self::assertControlDisabled($page, 'messagePerson');
        $page->assertSeeInOrder(['From admins', 'You do not have permission to see the messages from admins.'], false);
        $this->assertSame([], $this->api->callsTo('POST', self::PERSON.'/adminMessages'), 'Nothing is sent.');
        $this->get(self::PAGE.'/adminMessages/new')->assertOk()->assertSee(NoPermission::WORDS);
    }

    public function test_a_caller_shown_neither_list_who_may_send_is_drawn_the_card_with_message_to_press(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersAdminMessageCreate);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER, ['included' => new \stdClass, 'includable' => [], 'includeWaiting' => []]));

        $page = $this->get(self::PAGE)->assertOk();

        $page->assertSee('href="http://localhost'.self::PAGE.'/adminMessages/new" data-mh-modal', false);
        $page->assertSee('data-testid="adminMessagesClosed"', false)->assertSee('data-testid="messagesClosed"', false);
    }

    public function test_a_caller_who_reads_only_the_admin_messages_is_drawn_the_card_with_message_disabled(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersAdminMessageView);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER, ['included' => ['adminMessages' => self::page([])], 'includable' => ['adminMessages'], 'includeWaiting' => []]));

        $page = $this->get(self::PAGE)->assertOk();

        self::assertControlDisabled($page, 'messagePerson');
        $page->assertSee('No messages from admins.')->assertSee('data-testid="messagesClosed"', false);
    }

    public function test_the_card_shows_each_admin_message_above_its_delivery_and_a_later_page_of_each_by_its_cursor(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MessagesMessageView, PermissionKey::MembersAdminMessageView);
        $delivery = ['id' => 'MessageMessageMessag01', 'etag' => '"ra6b9b61048505b015dd6ea3aa6111696"', 'broadcast' => null, 'notificationKey' => 'person.messageFromAdmin', 'channel' => 'email', 'sentAt' => self::at('-1 hour'), 'state' => 'sent', 'test' => false];
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER, self::given([self::adminMessage('AdminMessageAdminMes01', 'Your locker is ready.', [$delivery])], [$delivery], 'adminTwo', 'sentTwo')));
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER, self::given([], [], 'adminTwo', 'sentTwo')));
        $this->api->answer('GET', self::PERSON.'/adminMessages', 200, self::page([self::adminMessage('AdminMessageAdminMes02', 'An older note.')]));
        $this->api->answer('GET', self::PERSON.'/messages', 200, self::page([$delivery]));

        $first = $this->get(self::PAGE)->assertOk();
        $later = $this->get(self::PAGE.'?adminMessagesCursor=adminTwo&messagesCursor=sentTwo')->assertOk();

        $first->assertSeeInOrder(['From admins', 'From', 'Message', 'Sent', 'Sample Admin', 'Your locker is ready.', 'All messages', 'Message from an admin', 'Email', 'Sent'], false);
        $first->assertSee('href="http://localhost/admin/people/'.self::ME.'" data-testid="adminMessageWriter"', false);
        $first->assertSee('adminMessagesCursor=adminTwo', false)->assertSee('messagesCursor=sentTwo', false);
        $later->assertSee('An older note.');
        $this->assertSame([['cursor' => 'adminTwo', 'limit' => '10', 'returnTotalSize' => 'true']], array_column($this->api->callsTo('GET', self::PERSON.'/adminMessages'), 'query'));
        $this->assertSame([['cursor' => 'sentTwo', 'limit' => '10', 'returnTotalSize' => 'true']], array_column($this->api->callsTo('GET', self::PERSON.'/messages'), 'query'));
    }

    /**
     * What a person's read carries beside the record: the two lists of the Messages card.
     *
     * @param  list<array<string, mixed>>  $adminMessages  The messages admins wrote.
     * @param  list<array<string, mixed>>  $messages  The messages sent.
     * @param  ?string  $adminNext  The cursor of the next page of the messages admins wrote.
     * @param  ?string  $messagesNext  The cursor of the next page of the messages sent.
     * @return array<string, mixed>
     */
    private static function given(array $adminMessages, array $messages, ?string $adminNext = null, ?string $messagesNext = null): array
    {
        return ['included' => ['messages' => self::page($messages, $messagesNext), 'adminMessages' => self::page($adminMessages, $adminNext)], 'includable' => ['messages', 'adminMessages'], 'includeWaiting' => []];
    }

    /**
     * A message an admin wrote, as the API answers it.
     *
     * @param  string  $id  Its id.
     * @param  string  $text  Its words.
     * @param  list<array<string, mixed>>  $deliveries  Its deliveries.
     * @return array<string, mixed>
     */
    private static function adminMessage(string $id, string $text, array $deliveries = []): array
    {
        return ['id' => $id, 'etag' => '"r1c2d3e4f5a6b7c8d9e0f1a2b3c4d5e6f"', 'personId' => self::OTHER, 'writtenBy' => ['id' => self::ME, 'etag' => '"r31bf57d709879d129fd52a9d829b0685"', 'name' => 'Sample Admin'], 'writtenByIntegrationKey' => null, 'text' => $text, 'createdAt' => self::at('-1 hour'), 'deliveries' => $deliveries];
    }
}
