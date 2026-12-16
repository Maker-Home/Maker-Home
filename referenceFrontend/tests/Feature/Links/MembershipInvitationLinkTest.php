<?php

declare(strict_types=1);

namespace Tests\Feature\Links;

use App\Services\Links\LinkTokens;
use Illuminate\Contracts\Session\Session;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Portal\PortalTestCase;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * The pages an invitation to take a place on a plan opens (docs/design.md MEM-2, D271, SEC-32), with the client
 * faked: the landing exchanges the secret and goes on to an address with none; the page says who invited the
 * person to which plan, asks a date of birth and offers Accept and Decline; each press answers with the link's
 * token and the page then says what became of it; a refusal is shown in its own words, the date typed kept; and a
 * link that no longer works leads to the page that says so. Where the person pays for a membership of their own,
 * the page says what accepting does to it from the read alone, and Accept sends the refund the page showed.
 */
final class MembershipInvitationLinkTest extends PortalTestCase
{
    private const string LINK_SECRET = 'anInvitationLinkSecretOfAtLeastOneHundredTwentyEightBits';

    private const string LINK_TOKEN = 'theInvitationLinksOwnTokenGivenOnce';

    private string $invitationId;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->invitationId = A::id('invitation');
    }

    public function test_the_landing_exchanges_the_secret_and_goes_on_to_an_address_without_it(): void
    {
        $this->api->respond('POST', '/api/v1/linkSessions', 201, $this->exchanged());

        $this->get('/membership-invitation?link='.self::LINK_SECRET)->assertStatus(303)->assertRedirect('/membership-invitation/'.$this->invitationId)->assertHeader('Referrer-Policy', 'no-referrer');

        $session = (string) json_encode($this->app->make(Session::class)->all());
        $this->assertStringContainsString(self::LINK_TOKEN, $session);
        $this->assertStringNotContainsString(self::LINK_SECRET, $session, 'The secret is kept nowhere.');
        $this->assertSame([], [...$this->api->callsTo('POST', $this->response()), ...$this->api->callsTo('POST', $this->response('decline'))], 'Opening the link answers nothing.');
    }

    public function test_a_link_of_another_type_is_said_at_its_address_to_no_longer_work(): void
    {
        $this->api->respond('POST', '/api/v1/linkSessions', 201, $this->exchanged('payOverdue'));

        $this->get('/membership-invitation?link='.self::LINK_SECRET)->assertOk()->assertSee('data-testid="membershipInvitationNotWorking"', false);
        $this->get('/membership-invitation')->assertOk()->assertSee('data-testid="membershipInvitationNotWorking"', false);
    }

    public function test_the_page_says_who_invited_them_to_which_plan_and_offers_accept_and_decline(): void
    {
        $this->holdToken();
        $this->api->respond('GET', '/api/v1/membershipInvitations/'.$this->invitationId, 200, $this->invitation());

        $page = $this->get('/membership-invitation/'.$this->invitationId)->assertOk()->assertHeader('Cache-Control', 'no-store, private');

        $page->assertSeeText('Sample Payer invited you to their Family membership with Sample organization. The adults on this plan can see each other\'s payments, classes and visits.')
            ->assertSeeText('Date of birth')->assertSee('value="accepted"', false)->assertSee('>Accept</button>', false)->assertSee('>Decline</button>', false)
            ->assertDontSee('membershipInvitationOwnMembership', false)->assertDontSee('name="refundAmount"', false);
    }

    /**
     * What is left of the person's own membership, as the read splits it, and the lines the page then says.
     *
     * @return array<string, array{0: int, 1: int, 2: int, 3: list<string>, 4: list<string>}>
     */
    public static function ownMemberships(): array
    {
        $refund = '$12.50 goes back to the payment method that paid for it.';
        $credit = 'can\'t go back to that payment method, so it is kept as your credit here. It shows on your Billing page.';
        $nothing = 'Nothing is left of its present term to give back.';

        return [
            'all of it refunded' => [1250, 1250, 0, [$refund], ['can\'t go back', $nothing]],
            'part refunded and the rest kept as credit' => [2000, 1250, 750, [$refund, '$7.50 '.$credit], [$nothing]],
            'all of it kept as credit' => [900, 0, 900, ['$9.00 '.$credit], ['goes back to the payment method', $nothing]],
            'all of it back to another person who paid for it' => [800, 0, 0, ['$8.00 goes back to the person who paid for it.'], ['goes back to the payment method', 'can\'t go back', $nothing]],
            'nothing left' => [0, 0, 0, [$nothing], ['goes back to the payment method', 'can\'t go back']],
        ];
    }

    /**
     * @param  list<string>  $said  The lines the page says.
     * @param  list<string>  $unsaid  What it does not say.
     */
    #[DataProvider('ownMemberships')]
    public function test_the_page_says_what_accepting_does_to_their_own_membership_and_offers_no_choice(int $unused, int $refund, int $credit, array $said, array $unsaid): void
    {
        $this->holdToken();
        $this->api->respond('GET', '/api/v1/membershipInvitations/'.$this->invitationId, 200, $this->invitation($this->own($unused, $refund, $credit)));

        $page = $this->get('/membership-invitation/'.$this->invitationId)->assertOk()
            ->assertSeeText('Accepting ends your own Individual membership, and your place on this one starts today.');
        foreach ($said as $line) {
            $page->assertSeeText($line);
        }
        foreach ($unsaid as $line) {
            $page->assertDontSeeText($line);
        }
        $page->assertSee('name="refundAmount" value="'.$refund.'"', false)->assertDontSee('type="radio"', false)->assertDontSee('<select', false);
    }

    public function test_accepting_sends_the_refund_the_page_showed_and_then_says_their_own_membership_ended(): void
    {
        $own = $this->own(2000, 1250, 750);
        $this->holdToken();
        $this->api->respond('GET', '/api/v1/membershipInvitations/'.$this->invitationId, 200, $this->invitation($own));
        $this->api->respond('POST', $this->response(), 200, ['state' => 'accepted'] + $this->invitation($own));

        $this->post('/membership-invitation/'.$this->invitationId.'/response', ['etag' => '"rTestTag"', 'response' => 'accepted', 'dateOfBirth' => '1990-04-02', 'refundAmount' => '1250', 'refundCurrency' => 'USD']);

        $this->assertSame(['dateOfBirth' => '1990-04-02', 'refundAmount' => ['amount' => 1250, 'currency' => 'USD']], $this->api->callsTo('POST', $this->response())[0]['body']);
        $this->get('/membership-invitation/'.$this->invitationId)->assertOk()
            ->assertSeeText('You are now on Sample Payer\'s Family membership. Your own Individual membership has ended. $12.50 goes back to the payment method that paid for it. $7.50 can\'t go back');
    }

    public function test_a_refund_that_changed_draws_the_page_again_from_a_fresh_read_with_the_server_s_words(): void
    {
        $this->holdToken();
        // The press reads the invitation first, and the page drawn again reads it afresh.
        $this->api->respond('GET', '/api/v1/membershipInvitations/'.$this->invitationId, 200, $this->invitation($this->own(2000, 1250, 750)))
            ->respond('GET', '/api/v1/membershipInvitations/'.$this->invitationId, 200, $this->invitation($this->own(1900, 1100, 800)));
        $this->api->respond('POST', $this->response(), 400, A::refusal('invalidArgument', 'The refund is now $11.00. Review it again.', ['refundAmount' => 'The refund is now $11.00. Review it again.']));
        $this->post('/membership-invitation/'.$this->invitationId.'/response', ['etag' => '"rTestTag"', 'response' => 'accepted', 'dateOfBirth' => '1990-04-02', 'refundAmount' => '1250', 'refundCurrency' => 'USD']);

        $this->get('/membership-invitation/'.$this->invitationId)->assertOk()
            ->assertSeeText('The refund is now $11.00. Review it again.')->assertSeeText('$11.00 goes back to the payment method that paid for it.')
            ->assertSee('name="refundAmount" value="1100"', false)->assertSee('value="1990-04-02"', false)->assertDontSeeText('$12.50');
    }

    public function test_accepting_sends_the_date_of_birth_with_the_link_s_token_and_the_page_then_says_where_they_are(): void
    {
        $this->holdToken();
        $tag = $this->invitation()['etag'];
        $this->api->respond('GET', '/api/v1/membershipInvitations/'.$this->invitationId, 200, $this->invitation());
        $this->api->respond('GET', '/api/v1/membershipInvitations/'.$this->invitationId, 200, [...$this->invitation(), 'etag' => '"r7e7e7e7e7e7e7e7e7e7e7e7e7e7e7e7e"']);
        $this->api->respond('POST', $this->response(), 200, ['state' => 'accepted', 'payer' => null] + $this->invitation());

        $this->get('/membership-invitation/'.$this->invitationId)->assertOk()->assertSee('<input type="hidden" name="etag" value="'.e($tag).'">', false);
        $this->post('/membership-invitation/'.$this->invitationId.'/response', ['etag' => $tag, 'response' => 'accepted', 'dateOfBirth' => '1990-04-02'])->assertRedirect('/membership-invitation/'.$this->invitationId);

        $sent = $this->api->callsTo('POST', $this->response());
        $this->assertSame(['dateOfBirth' => '1990-04-02'], $sent[0]['body']);
        $this->assertSame($tag, $sent[0]['headers']['If-Match'] ?? null, 'The answer goes with the tag of the invitation the page showed, never the read made at the press.');
        $this->assertNull(session(LinkTokens::SESSION.'.membershipInvitation '.$this->invitationId), 'The link\'s token is forgotten once it is answered.');
        $this->get('/membership-invitation/'.$this->invitationId)->assertOk()->assertSeeText('You are now on Sample Payer\'s Family membership.');
    }

    public function test_declining_sends_no_date_and_says_the_payer_was_told(): void
    {
        $this->holdToken();
        $this->api->respond('GET', '/api/v1/membershipInvitations/'.$this->invitationId, 200, $this->invitation());
        $this->api->respond('POST', $this->response('decline'), 200, ['state' => 'declined', 'payer' => null] + $this->invitation());

        $this->post('/membership-invitation/'.$this->invitationId.'/response', ['etag' => '"rTestTag"', 'response' => 'declined', 'dateOfBirth' => '1990-04-02']);

        $this->assertNull($this->api->callsTo('POST', $this->response('decline'))[0]['body'] ?? null);
        $this->assertSame([], $this->api->callsTo('POST', $this->response()));
        $this->get('/membership-invitation/'.$this->invitationId)->assertOk()->assertSeeText('You declined the invitation. Sample Payer has been told.');
    }

    public function test_a_person_who_pays_for_their_own_membership_is_told_so_and_the_date_is_kept(): void
    {
        $this->holdToken();
        $this->api->respond('GET', '/api/v1/membershipInvitations/'.$this->invitationId, 200, $this->invitation());
        $this->api->respond('POST', $this->response(), 409, A::refusal('alreadyMember', 'You pay for a membership of your own, so you cannot take this place yet. Ask an admin to end your membership first.'));

        $this->post('/membership-invitation/'.$this->invitationId.'/response', ['etag' => '"rTestTag"', 'response' => 'accepted', 'dateOfBirth' => '1990-04-02'])->assertRedirect('/membership-invitation/'.$this->invitationId);

        $this->get('/membership-invitation/'.$this->invitationId)->assertOk()
            ->assertSeeText('You pay for a membership of your own, so you cannot take this place yet.')->assertSee('value="1990-04-02"', false);
    }

    public function test_one_answered_already_is_said_on_its_page_to_no_longer_work(): void
    {
        $this->holdToken();
        $this->api->respond('GET', '/api/v1/membershipInvitations/'.$this->invitationId, 401, A::refusal('noCredential', 'Sign in first.'));

        $this->get('/membership-invitation/'.$this->invitationId)->assertOk()->assertSee('data-testid="membershipInvitationNotWorking"', false)->assertSeeText('This invitation was answered or canceled, or it has run out.');
        $this->get('/membership-invitation/'.$this->invitationId)->assertOk()->assertSeeText('This page needs the link from your message. Open that link again.');
    }

    public function test_an_answer_refused_at_the_records_comes_back_to_its_page_which_says_it_no_longer_works(): void
    {
        $this->holdToken();
        $this->api->respond('GET', '/api/v1/membershipInvitations/'.$this->invitationId, 403, A::refusal('permissionMissing', 'You can\'t do that, or it doesn\'t exist.', [], 'members.membershipInvitation.view'));

        $this->post('/membership-invitation/'.$this->invitationId.'/response', ['etag' => '"rTestTag"', 'response' => 'declined'])->assertRedirect('/membership-invitation/'.$this->invitationId);
        $this->get('/membership-invitation/'.$this->invitationId)->assertOk()->assertSee('data-testid="membershipInvitationNotWorking"', false)->assertSeeText('This invitation was answered or canceled, or it has run out.');
        $this->get('/membership-invitation/'.$this->invitationId)->assertOk()->assertSeeText('This page needs the link from your message. Open that link again.');

        $this->assertNull(session(LinkTokens::SESSION.'.membershipInvitation '.$this->invitationId), 'The link\'s token is forgotten.');
    }

    /**
     * The invitation's accept or decline at the API.
     *
     * @param  string  $verb  `accept` or `decline`.
     */
    private function response(string $verb = 'accept'): string
    {
        return '/api/v1/membershipInvitations/'.$this->invitationId.'/'.$verb;
    }

    /**
     * The membership of their own that accepting ends, as the read gives it.
     *
     * @param  int  $unused  What is left of its present term.
     * @param  int  $refund  How much of it goes back to the payment method.
     * @param  int  $credit  How much of it is kept as credit.
     * @return array<string, mixed>
     */
    private function own(int $unused, int $refund, int $credit): array
    {
        $money = static fn (int $amount): array => ['amount' => $amount, 'currency' => 'USD'];

        return ['membershipId' => A::id('ownMembership'), 'plan' => ['id' => A::id('ownPlan'), 'etag' => '"rbbcea86dec00727737d4e877b057ce61"', 'name' => 'Individual'],
            'unusedPart' => $money($unused), 'refundAmount' => $money($refund), 'creditAmount' => $money($credit)];
    }

    /**
     * The invitation as its link reads it.
     *
     * @param  ?array<string, mixed>  $own  The membership of their own that accepting ends; null for none.
     * @return array<string, mixed>
     */
    private function invitation(?array $own = null): array
    {
        return ['id' => $this->invitationId, 'etag' => '"r292090d7ce2ee6d25e3ec6fbf5ec071a"', 'membershipId' => A::id('membership'), 'legalName' => 'Sam Example', 'email' => 'sam@example.org',
            'ageBand' => 18, 'payer' => A::personSummary('payer', 'Sample Payer'), 'plan' => ['id' => A::id('plan'), 'etag' => '"r0e2c17574768f58c53350a0616ab37ae"', 'name' => 'Family'],
            'state' => 'pending', 'expiresAt' => A::MOMENT, 'createdAt' => A::MOMENT, 'ownMembership' => $own];
    }

    /**
     * What the exchange answers.
     *
     * @param  string  $type  The link's type.
     * @return array<string, mixed>
     */
    private function exchanged(string $type = 'membershipInvitation'): array
    {
        return ['token' => self::LINK_TOKEN, 'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 900), 'type' => $type, 'recordId' => $this->invitationId];
    }

    /**
     * Keep the link's token in this browser's session, as the landing does.
     */
    private function holdToken(): void
    {
        $this->withSession([LinkTokens::SESSION => ['membershipInvitation '.$this->invitationId => ['token' => self::LINK_TOKEN, 'type' => 'membershipInvitation', 'recordId' => $this->invitationId, 'expiresAt' => time() + 900]]]);
    }
}
