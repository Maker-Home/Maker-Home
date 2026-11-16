<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use Tests\Support\Admin\ContractAnswers as A;

/**
 * The claiming pages (docs/design.md MIG-4, W-72), with the client faked: the Claiming page with each
 * state of a row in plain words and the reason a person is held back; the button that sends one person
 * the link, drawn only where a link can go; a run counted first by a dry run that sends nothing, whose
 * counts the run's page then shows, and sent after the person confirms it is them; and the menu entry,
 * which a role without the permission is not shown, with the refusal in the API's words.
 */
final class ClaimingScreensTest extends AdminScreenTestCase
{
    public function test_each_state_of_a_row_is_said_in_words_and_only_a_row_a_link_can_go_to_offers_one(): void
    {
        $this->signInHolding(['members.claim.view', 'members.claim.invite']);
        $this->api->answer('GET', '/api/v1/claimStates', 200, A::list([
            self::entry('ada', 'Ada Claimed', 'claimed', invitedAt: A::MOMENT),
            self::entry('ben', 'Ben Invited', 'invited', invitedAt: A::MOMENT, linkExpiresAt: A::MOMENT),
            self::entry('cy', 'Cy Sending', 'sending'),
            self::entry('dee', 'Dee Ranout', 'linkRanOut', invitedAt: A::MOMENT, linkExpiresAt: A::MOMENT),
            self::entry('eve', 'Eve Notinvited', 'notInvited'),
            self::entry('fay', 'Fay Heldback', 'heldBack', heldBack: 'noAddressOnFile'),
            self::entry('gus', 'Gus Unseen', 'heldBack', heldBack: 'notSeenRecently'),
        ]));

        $page = $this->get('/admin/claiming');

        self::assertAdminPage($page);
        self::assertMenuOffers($page, 'Claiming');
        $page->assertSeeInOrder(['Person', 'Status', 'Invited', 'Link works until']);
        $page->assertSeeInOrder(['Ada Claimed', 'Claimed', 'Ben Invited', 'Invited', 'Cy Sending', 'Sending', 'Dee Ranout', 'Link ran out', 'Send a new link',
            'Eve Notinvited', 'Not invited', 'Send the link', 'Fay Heldback', 'Held back', 'No email address on file', 'Give them a sign-in at the door after checking a photo ID.',
            'Gus Unseen', 'Not seen for too long']);
        $this->assertSame(2, substr_count((string) $page->getContent(), 'data-testid="sendClaimLink"'), 'Only a person nobody invited, or whose link ran out, is offered a link.');
        $this->assertSame(1, substr_count((string) $page->getContent(), 'href="http://localhost/admin/claiming/run" data-mh-modal'));
        $page->assertSee('href="http://localhost/admin/people/'.A::id('ada').'"', false);
        $page->assertDontSee('heldBack')->assertDontSee('noAddressOnFile');
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/claimStates'), 'The page reads the list once.');
    }

    public function test_a_viewer_who_may_not_invite_is_offered_no_run_and_no_link(): void
    {
        $this->signInHolding(['members.claim.view']);
        $this->api->answer('GET', '/api/v1/claimStates', 200, A::list([self::entry('eve', 'Eve Notinvited', 'notInvited')]));

        $page = $this->get('/admin/claiming');

        $page->assertSee('Eve Notinvited')->assertDontSee('data-testid="sendClaimLink"', false)->assertDontSee('data-testid="startClaimRun"', false);
    }

    public function test_an_empty_list_says_nobody_was_brought_over(): void
    {
        $this->signInHolding(['members.claim.view']);
        $this->api->answer('GET', '/api/v1/claimStates', 200, A::list([]));

        $this->get('/admin/claiming')->assertSee('Nobody was brought over in the move, so nobody has a record to claim.');
    }

    public function test_a_role_without_the_permission_is_shown_no_entry_and_the_refusal_in_plain_words(): void
    {
        $this->signInHolding(['members.person.list']);
        $this->api->answer('GET', '/api/v1/claimStates', 403, A::refusal('permissionMissing', 'You may not see who has claimed their record.', permission: 'members.claim.view'));

        $page = $this->get('/admin/claiming');

        $page->assertForbidden()->assertSee('You may not see who has claimed their record.')->assertDontSee('A developer\'s message the page never shows.');
        self::assertMenuLacks($page, 'Claiming');
    }

    public function test_sending_one_person_the_link_sends_the_key_and_says_so(): void
    {
        $this->signInHolding(['members.claim.view', 'members.claim.invite']);
        $id = A::id('eve');
        $this->api->answer('POST', '/api/v1/people/'.$id.'/claimInvitations', 202, self::entry('eve', 'Eve Notinvited', 'sending'));

        $this->from('/admin/claiming')->post('/admin/claiming/people/'.$id.'/invitation', ['idempotencyKey' => str_repeat('a', 32)])->assertRedirect('/admin/claiming');

        $sent = $this->api->callsTo('POST', '/api/v1/people/'.$id.'/claimInvitations');
        $this->assertCount(1, $sent);
        $this->assertSame(str_repeat('a', 32), $sent[0]['headers']['Idempotency-Key'] ?? null);
        $this->assertSame('The link is on its way to Eve Notinvited.', session('admin.done'));
    }

    public function test_a_refused_link_is_shown_at_the_top_of_the_page_in_the_apis_words(): void
    {
        $this->signInHolding(['members.claim.view', 'members.claim.invite']);
        $id = A::id('eve');
        $this->api->answer('POST', '/api/v1/people/'.$id.'/claimInvitations', 409, A::refusal('claimInvitationRefused', 'This person holds a link that still works.'));
        $this->api->answer('GET', '/api/v1/claimStates', 200, A::list([]));
        $this->from('/admin/claiming')->post('/admin/claiming/people/'.$id.'/invitation', ['idempotencyKey' => str_repeat('b', 32)])->assertRedirect('/admin/claiming');
        $this->get('/admin/claiming')->assertSee('This person holds a link that still works.');
    }

    public function test_a_dry_run_sends_nothing_and_the_runs_page_shows_its_counts_and_offers_to_send(): void
    {
        $this->signInHolding(['members.claim.view', 'members.claim.invite']);
        $form = $this->get('/admin/claiming/run');
        self::assertAdminPage($form);
        $form->assertSeeInOrder(['Start a run of invitations', 'Whom to send to', 'People nobody has invited yet', 'People whose link ran out', 'Both of them', 'The most to send', 'Count first']);
        $form->assertSee('name="idempotencyKey"', false)->assertSee('value="either" checked', false);
        $this->assertCount(0, $this->api->callsTo('POST', '/api/v1/claimInvitationRuns'), 'Opening the page calls nothing.');

        $this->api->answer('POST', '/api/v1/claimInvitationRuns', 202, self::claimRun(true, 40, 25, 5, [['reason' => 'noAddressOnFile', 'count' => 7], ['reason' => 'notSeenRecently', 'count' => 3]]));
        $this->post('/admin/claiming/runs', ['whom' => 'notInvited', 'most' => '25', 'idempotencyKey' => str_repeat('c', 32), 'dryRun' => '0'])->assertRedirect('/admin/claiming/run');

        $this->assertSame(['whom' => 'notInvited', 'most' => 25, 'dryRun' => true], $this->api->callsTo('POST', '/api/v1/claimInvitationRuns')[0]['body'], 'A count is a dry run, whatever the form sends.');
        $counted = $this->get('/admin/claiming/run');
        $counted->assertSeeInOrder(['Send the invitations', 'What the run would do', 'To people nobody has invited yet, at most 25. Nothing was sent.', 'Looked at', '40', 'Would be sent', '25', 'Left for a later run', '5',
            'Held back', 'No email address on file: 7', 'Not seen for too long', ': 3', 'Send 25 invitations']);
        $counted->assertSee('action="http://localhost/admin/claiming/runs/real"', false)->assertSee('name="whom" value="notInvited"', false)->assertSee('name="most" value="25"', false);
    }

    public function test_a_dry_run_that_would_send_nobody_offers_no_send(): void
    {
        $this->signInHolding(['members.claim.view', 'members.claim.invite']);
        $this->api->answer('POST', '/api/v1/claimInvitationRuns', 202, self::claimRun(true, 3, 0, 0, [['reason' => 'signsInAlready', 'count' => 3]]));

        $this->post('/admin/claiming/runs', ['whom' => 'either', 'most' => '10', 'idempotencyKey' => str_repeat('d', 32)]);
        $page = $this->get('/admin/claiming/run');

        $page->assertSee('Nobody would be sent a link now.')->assertSee('Count first')->assertDontSee('runs/real');
    }

    public function test_the_real_run_asks_the_reauthentication_and_then_says_how_many_are_on_their_way(): void
    {
        $this->signInHolding(['members.claim.view', 'members.claim.invite']);

        $this->sendThroughReauthentication('POST', '/api/v1/claimInvitationRuns', 202, self::claimRun(false, 40, 25, 5, []), '/admin/claiming/run', 'POST', '/admin/claiming/runs/real',
            ['whom' => 'notInvited', 'most' => '25', 'idempotencyKey' => str_repeat('e', 32)], 'startClaimInvitationRun', [])
            ->assertRedirect('/admin/claiming');

        $this->assertSame(['whom' => 'notInvited', 'most' => 25, 'dryRun' => false], $this->api->callsTo('POST', '/api/v1/claimInvitationRuns')[1]['body']);
        $this->assertSame('25 invitations are on their way.', session('admin.done'));
    }

    public function test_a_run_with_no_choice_or_no_number_is_not_sent_and_is_marked_on_its_field(): void
    {
        $this->signInHolding(['members.claim.view', 'members.claim.invite']);

        $this->assertBackWithRefusal($this->post('/admin/claiming/runs', ['whom' => 'everyone', 'most' => '5', 'idempotencyKey' => str_repeat('f', 32)]), '/admin/claiming/run', 'Choose whom to send to.');
        $this->assertBackWithRefusal($this->post('/admin/claiming/runs', ['whom' => 'either', 'most' => 'lots', 'idempotencyKey' => str_repeat('f', 32)]), '/admin/claiming/run', 'Give the most invitations to send as a whole number.', 'claimRun-most');
        $this->assertCount(0, $this->api->callsTo('POST', '/api/v1/claimInvitationRuns'));
    }

    public function test_a_refused_run_goes_back_to_its_page_in_the_apis_words(): void
    {
        $this->signInHolding(['members.claim.view', 'members.claim.invite']);
        $this->api->answer('POST', '/api/v1/claimInvitationRuns', 400, A::refusal('malformed', 'Send at most 500 in one run.', ['most' => 'At most 500.']));

        $this->assertBackWithRefusal($this->post('/admin/claiming/runs', ['whom' => 'either', 'most' => '9000', 'idempotencyKey' => str_repeat('a', 32)]), '/admin/claiming/run', 'Send at most 500 in one run.', 'claimRun-most');
    }

    /**
     * A row of the list as the API answers it.
     *
     * @param  string  $word  The word the person's id is made from.
     * @param  string  $name  Their name.
     * @param  string  $state  Where they stand.
     * @param  ?string  $heldBack  Why they are held back; null for none.
     * @param  ?string  $invitedAt  When they were last invited; null for never.
     * @param  ?string  $linkExpiresAt  When their link stops working; null for none.
     * @return array<string, mixed>
     */
    private static function entry(string $word, string $name, string $state, ?string $heldBack = null, ?string $invitedAt = null, ?string $linkExpiresAt = null): array
    {
        return ['person' => A::personSummary($word, $name), 'state' => $state, 'heldBack' => $heldBack, 'invitedAt' => $invitedAt, 'linkExpiresAt' => $linkExpiresAt];
    }

    /**
     * A run as the API answers it.
     *
     * @param  bool  $dryRun  Whether it counted only.
     * @param  int  $considered  How many it looked at.
     * @param  int  $invited  How many it sent, or would send.
     * @param  int  $leftForLater  How many it left for a later run.
     * @param  list<array{reason: string, count: int}>  $heldBack  How many it held back, by reason.
     * @return array<string, mixed>
     */
    private static function claimRun(bool $dryRun, int $considered, int $invited, int $leftForLater, array $heldBack): array
    {
        return ['dryRun' => $dryRun, 'considered' => $considered, 'invited' => $invited, 'leftForLater' => $leftForLater, 'heldBack' => $heldBack];
    }
}
