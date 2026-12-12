<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Support\Admin\Lists\ListBar;
use App\Support\Kit\NoPermission;
use Dom\HTMLDocument;
use Tests\Support\InPlace;

/**
 * The Messages page under Communications (docs/design.md MSG-8, ADM-1, W-142): the list of every message sent to
 * a person with its bar, each row naming who it is from and whom it went to; a filter redraws the list in place
 * and is sent to the API; a row opens the message in the window with its text, or "Not kept.", and a class
 * message with its whole conversation; the menu's entry is drawn disabled for a person who may not list them.
 */
final class MessagesPageTest extends AdminTestCase
{
    private const string LIST = '/api/v1/messages';

    public function test_the_page_draws_the_bar_and_rows_and_a_filter_redraws_the_list_in_place(): void
    {
        $this->holding(PermissionKey::MessagesMessageView, PermissionKey::MembersPersonView);
        $this->api->always('GET', self::LIST, 200, self::page([PersonMessagesCardTest::message('MessageMessageMessag01', ['source' => 'admin', 'sender' => 'The admins', 'subject' => 'The admins wrote to you'])]));

        $page = $this->get('/admin/messages')->assertOk();
        $redrawn = (string) $this->get('/admin/messages?source=admin', InPlace::read(ListBar::TARGET))->assertOk()->getContent();

        $page->assertSee('data-testid="listBar"', false)->assertSeeInOrder(['Recipient', 'Source', 'Channel', 'Status', 'When'], false);
        $page->assertSeeInOrder(['The admins', 'Sample Person', 'The admins wrote to you', 'Email', 'Sent'], false);
        $page->assertSee('href="http://localhost/admin/messages/MessageMessageMessag01" data-mh-modal="" data-mh-page=""', false);
        $this->assertSame(['source' => 'admin', 'limit' => '50', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', self::LIST)[1]['query'] ?? null);
        $this->assertStringContainsString('The admins wrote to you', InPlace::part($redrawn, ListBar::RESULTS));
    }

    public function test_a_row_opens_the_message_with_its_text_and_a_class_message_with_its_conversation(): void
    {
        $this->holding(PermissionKey::MessagesMessageView, PermissionKey::MembersPersonView, PermissionKey::EventsEventRegistrationMessageView);
        $this->api->respond('GET', self::LIST.'/MessageMessageMessag02', 200, PersonMessagesCardTest::message('MessageMessageMessag02', ['source' => 'student', 'notificationKey' => 'registration.messageFromStudent', 'subject' => 'A question about the class', 'eventRegistrationId' => 'RegistrationRegistra01', 'body' => "Hello.\nDo I bring glasses?"]));
        $this->api->respond('GET', '/api/v1/eventRegistrations/RegistrationRegistra01/messages', 200, self::page([
            ['id' => 'RegMessageRegMessage01', 'etag' => '"r5d4c3b2a1f0e9d8c7b6a5f4e3d2c1b0a"', 'eventRegistrationId' => 'RegistrationRegistra01', 'writtenBy' => ['id' => self::OTHER, 'etag' => '"r01b2c3d4e5f60718293a4b5c6d7e8f90"', 'name' => 'Sample Person'], 'writtenByIntegrationKey' => null, 'writtenAs' => 'student', 'arrivedBy' => 'portal', 'text' => 'Do I bring glasses?', 'attachmentsDropped' => 0, 'createdAt' => self::at('-1 hour'), 'deliveries' => null],
        ]));
        $this->api->respond('GET', self::LIST.'/MessageMessageMessag03', 200, PersonMessagesCardTest::message('MessageMessageMessag03', ['body' => null]));

        $window = $this->get('/admin/messages/MessageMessageMessag02')->assertOk();
        $notKept = $this->get('/admin/messages/MessageMessageMessag03')->assertOk();

        $window->assertSee('data-mh-modal-body', false)->assertSee('A question about the class')->assertSee('Do I bring glasses?')->assertSee('data-testid="messageBody"', false);
        $window->assertSeeInOrder(['Conversation', 'Sample Person', '(Student)', 'Do I bring glasses?'], false);
        $window->assertDontSee('<form class="mh-modal__form"', false)->assertSee('data-testid="modalClose"', false);
        $notKept->assertSee('Not kept.')->assertDontSee('Conversation');
    }

    public function test_the_menu_entry_is_drawn_disabled_for_a_person_who_may_not_list_messages(): void
    {
        $this->holding(PermissionKey::MembersPersonView);
        $this->api->always('GET', '/api/v1/people', 200, self::page([]));

        $page = $this->get('/admin/people')->assertOk();

        $document = HTMLDocument::createFromString((string) $page->getContent(), LIBXML_NOERROR);
        $disabled = false;
        foreach ($document->querySelectorAll('.nav-link-title') as $title) {
            if ($title->textContent === 'Messages') {
                $this->assertNull($title->closest('a'), 'The menu draws no link of Messages.');
                $entry = $title->closest('span[aria-disabled="true"]');
                $disabled = $disabled || ($entry !== null && $entry->getAttribute('title') === NoPermission::WORDS);
            }
        }
        $this->assertTrue($disabled, 'The menu draws Messages disabled, saying the person does not have permission for it.');
    }
}
