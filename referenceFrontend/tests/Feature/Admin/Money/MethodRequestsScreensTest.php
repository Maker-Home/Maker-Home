<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Money;

use Tests\Feature\Admin\AdminScreenTestCase;
use Tests\Support\Admin\BillingAnswers as B;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * The admin's requests to save a payment method (docs/design.md PAY-49, MIG-5, PAY-59), with the client
 * faked: the list with its two filters, a reminder sent once under its key, people found and asked for a
 * reason, and a form with nobody ticked that sends nothing.
 */
final class MethodRequestsScreensTest extends AdminScreenTestCase
{
    /** Everything the admin who moves members to the new payment company does. */
    private const array MOVER = ['money.recovery.list', 'money.recovery.manage', 'members.person.list'];

    public function test_the_list_shows_who_was_asked_and_who_saved_with_its_filters(): void
    {
        $this->signInHolding(self::MOVER);
        $this->api->answer('GET', '/api/v1/methodRequests', 200, A::list([
            B::methodRequest('waiting', ['linkOpenedAt' => A::MOMENT, 'linkExpiresAt' => A::MOMENT]),
            B::methodRequest('saved', ['state' => 'saved', 'savedAt' => A::MOMENT, 'reason' => 'cardNotTakenOver']),
        ], 'nextRequests'));
        $this->api->answer('GET', '/api/v1/methodRequests', 200, A::list([]));

        $page = $this->get('/admin/methodRequests');
        $filtered = $this->get('/admin/methodRequests?state=pending&reason=legacySubscriber');

        self::assertAdminPage($page);
        self::assertMenuOffers($page, 'Payment method requests');
        $page->assertSeeInOrder(['Person', 'Reason', 'Asked', 'Status', 'Link last opened', 'Link expires',
            'Sample Payer', 'Their payment company is being replaced', 'Waiting', 'Send a reminder', 'Sample Payer', 'Their card was not moved over', 'Saved', 'Never', 'No link sent']);
        $this->assertSame(1, substr_count((string) $page->getContent(), 'data-testid="sendReminder"'), 'A request saved offers no reminder.');
        $page->assertSee('href="http://localhost/admin/methodRequests?cursor=nextRequests"', false)->assertSee('data-testid="askPeople"', false);
        $this->assertSame(['state' => 'pending', 'reason' => 'legacySubscriber'], $this->api->callsTo('GET', '/api/v1/methodRequests')[1]['query']);
        $filtered->assertSee('No request is in this list.');
    }

    public function test_a_person_who_may_only_list_is_offered_nothing_to_send(): void
    {
        $this->signInHolding(['money.recovery.list']);
        $this->api->answer('GET', '/api/v1/methodRequests', 200, A::list([B::methodRequest('waiting')]));

        $page = $this->get('/admin/methodRequests');

        $page->assertDontSee('data-testid="sendReminder"', false)->assertDontSee('data-testid="askPeople"', false);
    }

    public function test_a_reminder_is_sent_with_its_key_and_a_refusal_is_shown_in_the_apis_words(): void
    {
        $this->signInHolding(self::MOVER);
        $path = '/api/v1/methodRequests/'.A::id('waiting').'/reminders';
        $this->api->answer('POST', $path, 202, B::methodRequest('waiting'));
        $this->api->answer('POST', $path, 403, A::refusal('permissionMissing', 'You may not manage requests. Ask for a role that holds the permission.', permission: 'money.recovery.manage'));
        $this->api->fallback('GET', '/api/v1/methodRequests', 200, A::list([B::methodRequest('waiting')]));

        $this->post('/admin/methodRequests/'.A::id('waiting').'/reminders', ['idempotencyKey' => str_repeat('r', 32)])->assertRedirect('http://localhost/admin/methodRequests');
        $this->assertSame(str_repeat('r', 32), $this->api->callsTo('POST', $path)[0]['headers']['Idempotency-Key']);
        $this->assertSame('A reminder is on its way to Sample Payer.', session('admin.done'));

        $this->assertBackWithRefusal($this->post('/admin/methodRequests/'.A::id('waiting').'/reminders', ['idempotencyKey' => str_repeat('s', 32)]),
            '/admin/methodRequests', 'You may not manage requests. Ask for a role that holds the permission.');
    }

    public function test_people_are_found_and_those_ticked_are_asked_for_the_reason_chosen(): void
    {
        $this->signInHolding(self::MOVER);
        $this->api->fallback('GET', '/api/v1/people', 200, A::list([A::person('one', 'First Sample'), A::person('two', 'Second Sample')]));
        $this->api->answer('POST', '/api/v1/methodRequests', 202, ['requests' => [B::methodRequest('one'), B::methodRequest('two')]]);

        $form = $this->get('/admin/methodRequests/new?search=Sample&standing=good');
        self::assertAdminPage($form);
        $this->assertSame(['search' => 'Sample', 'standing' => 'good', 'limit' => '50'], $this->api->callsTo('GET', '/api/v1/people')[0]['query']);
        $form->assertSeeInOrder(['Why they are asked', 'Their payment company is being replaced', 'Who is asked', 'First Sample', 'Second Sample', 'Ask the people ticked']);

        $this->post('/admin/methodRequests', ['reason' => 'pluginClosing', 'personIds' => [A::id('one'), A::id('two')], 'idempotencyKey' => str_repeat('t', 32)])
            ->assertRedirect('http://localhost/admin/methodRequests');
        $sent = $this->api->callsTo('POST', '/api/v1/methodRequests')[0];
        $this->assertSame(['reason' => 'pluginClosing', 'personIds' => [A::id('one'), A::id('two')]], $sent['body']);
        $this->assertSame(str_repeat('t', 32), $sent['headers']['Idempotency-Key']);
        $this->assertSame('2 people are asked to save a payment method. The messages go out shortly.', session('admin.done'));
    }

    public function test_nobody_ticked_sends_nothing_and_says_why(): void
    {
        $this->signInHolding(self::MOVER);
        $this->api->fallback('GET', '/api/v1/people', 200, A::list([A::person('one', 'First Sample')]));

        $this->post('/admin/methodRequests', ['reason' => 'pluginClosing', 'idempotencyKey' => str_repeat('u', 32)])->assertRedirect('http://localhost/admin/methodRequests/new');
        $this->get('/admin/methodRequests/new')->assertSee('Nothing was sent. Correct the fields marked.')->assertSee('Tick at least one person to ask.')->assertSee('value="pluginClosing" checked', false);
        $this->assertCount(0, $this->api->callsTo('POST', '/api/v1/methodRequests'));
    }
}
