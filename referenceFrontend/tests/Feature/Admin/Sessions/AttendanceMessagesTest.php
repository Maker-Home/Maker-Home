<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Sessions;

use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;
use Tests\Support\InPlace;

/**
 * The messages about a registration on the admin's side (docs/design.md EVT-46), with the client faked: the
 * thread, with whom each message went to, on which channel and where it stands, as the server gives it to an
 * admin who reads every registration, and Send, drawn disabled with the kit's sentence for an admin who may
 * not write about registrations.
 */
final class AttendanceMessagesTest extends SessionsScreenTestCase
{
    /**
     * The thread's page.
     */
    private static function page(): string
    {
        return '/admin/sessions/'.A::id('event').'/attendance/registrations/'.A::id('registration').'/messages';
    }

    /**
     * Script the registration, read with its messages: one, sent to an instructor by email; and the mark of the
     * thread read, which each read of the page sends.
     */
    private function scriptThread(): void
    {
        $this->api->respond('GET', '/api/v1/registrations/'.A::id('registration'), 200, ['etag' => '"r160b83287ce2c4827abacc58991409ab"', ...C::registrationRead(), 'mayMessage' => true, 'mayMessageUntil' => null, 'messageCount' => 0,
            'included' => ['messages' => A::list([[
                'id' => A::id('message'), 'etag' => '"r6f1ed002ab5595859014ebf0951522d9"', 'registrationId' => A::id('registration'), 'writtenBy' => A::personSummary('member', 'Sample Member'),
                'writtenByIntegrationKey' => null, 'writtenAs' => 'student', 'arrivedBy' => 'reply', 'text' => 'Is parking free?', 'attachmentsDropped' => 0, 'createdAt' => A::MOMENT,
                'deliveries' => [['recipient' => A::personSummary('teacher', 'Sample Instructor'), 'channel' => 'email', 'state' => 'sent', 'sentAt' => A::MOMENT]],
            ]])], 'includable' => ['messages'], 'includeWaiting' => []]);
        $this->api->respond('PUT', '/api/v1/registrations/'.A::id('registration').'/messages/readMark', 204);
    }

    public function test_the_thread_says_whom_each_message_went_to_and_send_is_offered_to_an_admin_who_writes(): void
    {
        $this->signInHolding(['events.registration.view', 'events.registrationMessage.view', 'events.registrationMessage.create']);
        $this->scriptThread();

        $page = $this->get(self::page())->assertOk();

        $page->assertSeeTextInOrder(['Messages about Sample class', 'With Sample Member', 'Sample Member', 'Is parking free?', 'Sample Instructor, Email: Sent', 'Your message', 'Send']);
        $this->assertStringNotContainsString('data-testid="modalSave"', (string) $page->getContent(), 'Send is drawn to press.');
        $this->assertCount(1, $this->api->callsTo('PUT', '/api/v1/registrations/'.A::id('registration').'/messages/readMark'), 'Reading the thread marks it read.');
    }

    public function test_send_is_drawn_disabled_for_an_admin_who_may_not_write(): void
    {
        $this->signInHolding(['events.registration.view', 'events.registrationMessage.view']);
        $this->scriptThread();

        $page = $this->get(self::page())->assertOk();

        InPlace::assertDisabledIn((string) $page->getContent(), 'modalSave');
    }
}
