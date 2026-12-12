<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\People\PersonMessagesReader;
use App\Http\Controllers\Admin\People\SendAdminMessage;
use App\Http\Middleware\RespondToModal;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Kit\NoPermission;
use Tests\Support\InPlace;

/**
 * An admin messages a person from the Messages section of their page (docs/design.md ADM-2, MSG-8, W-141): the
 * Messages card's Message opens its form in a modal, with the choice of sending it under the admin's own name or
 * as the organization's general sender, the organization's setting ticked first; Send sends the text and the
 * choice with the form's idempotency key and redraws the card with the done line; a refusal stands in the form in
 * the server's words; Message is drawn disabled, and a press is refused, for a caller who may not send it.
 */
final class AdminMessageTest extends AdminTestCase
{
    private const string PERSON = '/api/v1/people/'.self::OTHER;

    private const string PAGE = '/admin/people/'.self::OTHER;

    /** Where a sent message leads back to: the page, at the Messages section. */
    private const string MESSAGES = '/admin/people/'.self::OTHER.'#messages';

    public function test_message_offers_the_sender_with_the_setting_s_choice_ticked_and_send_sends_it_and_redraws_the_card(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MessagesMessageView, PermissionKey::MembersAdminMessageCreate);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER, self::given()));
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->respond('POST', self::PERSON.'/adminMessages', 201, ['id' => 'AdminMessageAdminMes01', 'etag' => '"r1c2d3e4f5a6b7c8d9e0f1a2b3c4d5e6f"', 'personId' => self::OTHER, 'writtenBy' => ['id' => self::ME, 'etag' => '"r31bf57d709879d129fd52a9d829b0685"', 'name' => 'Sample Admin'], 'writtenByIntegrationKey' => null, 'text' => 'See you Saturday.', 'sentAs' => 'admin', 'senderShown' => 'Sample Admin', 'createdAt' => self::at('-1 minute')]);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER, self::given()));

        $page = $this->get(self::PAGE)->assertOk();
        $form = $this->get(self::PAGE.'/adminMessages/new')->assertOk();
        $this->call('POST', self::PAGE.'/adminMessages', ['text' => 'See you Saturday.', 'sentAs' => 'admin', IdempotencyKeys::FIELD => 'key-one'], [], [], InPlace::fromModal('http://localhost'.self::PAGE))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, 'http://localhost'.self::MESSAGES);
        $redrawn = (string) $this->get(self::PAGE, InPlace::read(PersonMessagesReader::MESSAGES))->assertOk()->getContent();

        $page->assertSee('href="http://localhost'.self::PAGE.'/adminMessages/new" data-mh-modal data-mh-target="'.PersonMessagesReader::MESSAGES.'" data-testid="messagePerson"', false);
        $form->assertSee('data-mh-modal-body', false)->assertSee('maxlength="4000"', false)->assertSee('>Send</button>', false)->assertSee('name="'.IdempotencyKeys::FIELD.'"', false);
        $form->assertSeeInOrder(['Send as', 'Account Holder', 'The admins'], false);
        $form->assertDontSee('Your name');
        $form->assertSee('value="organization" required checked', false)->assertDontSee('value="admin" required checked', false);
        $this->assertSame([['text' => 'See you Saturday.', 'sentAs' => 'admin']], array_column($this->api->callsTo('POST', self::PERSON.'/adminMessages'), 'body'));
        $this->assertSame('key-one', $this->api->callsTo('POST', self::PERSON.'/adminMessages')[0]['headers']['Idempotency-Key'] ?? null);
        $this->assertStringContainsString('data-mh-notice data-testid="done">'.SendAdminMessage::SENT.'</div>', $redrawn);
    }

    public function test_a_refusal_stands_in_the_form_in_the_servers_words_with_what_was_typed_and_chosen(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersAdminMessageCreate);
        $this->api->always('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->respond('POST', self::PERSON.'/adminMessages', 422, self::refusal('channelUnsupported', "You can't message this person. They have no email or chat account that works."));
        $form = self::PAGE.'/adminMessages/new';

        $this->post(self::PAGE.'/adminMessages', ['text' => 'Are you there?', 'sentAs' => 'admin', IdempotencyKeys::FIELD => 'key-two'])->assertRedirect('http://localhost'.$form);
        $again = $this->get($form)->assertOk();

        $again->assertSee("You can't message this person. They have no email or chat account that works.")->assertSee('Are you there?');
        $again->assertSee('value="admin" required checked', false);
    }

    public function test_message_is_drawn_disabled_and_a_press_is_refused_for_a_caller_who_may_not_send_it(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MessagesMessageView);
        $this->api->always('GET', self::PERSON, 200, self::person(self::OTHER, self::given()));

        $page = $this->get(self::PAGE)->assertOk();
        $this->post(self::PAGE.'/adminMessages', ['text' => 'Hello.', 'sentAs' => 'organization', IdempotencyKeys::FIELD => 'key-three'])->assertRedirect('http://localhost'.self::PAGE.'/adminMessages/new');

        self::assertControlDisabled($page, 'messagePerson');
        $this->assertSame([], $this->api->callsTo('POST', self::PERSON.'/adminMessages'), 'Nothing is sent.');
        $this->get(self::PAGE.'/adminMessages/new')->assertOk()->assertSee(NoPermission::WORDS);
    }

    /**
     * What a person's read carries beside the record: the first page of their messages, empty.
     *
     * @return array<string, mixed>
     */
    private static function given(): array
    {
        return ['included' => ['messages' => self::page([])], 'includable' => ['messages'], 'includeWaiting' => []];
    }
}
