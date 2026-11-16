<?php

declare(strict_types=1);

namespace Tests\Feature\Claims;

use App\Contracts\People\PersonRecords;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Models\Claims\ClaimInvitation;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Services\Claims\ClaimInvitations;
use App\Support\Claims\ClaimsSettings;
use App\Support\People\NewPerson;
use App\Support\SignInPages\SignInPagesNotices;
use Illuminate\Support\Facades\DB;

/**
 * The claims operations (docs/design.md MIG-4, W-72): the list of where each person the move brought
 * stands, one invitation to one person, and a run of invitations in order of need, a dry run by
 * default. A person the caller may not be given is in no row and answered as an id nobody has; no
 * invitation goes to a person past the not-seen limit; an invitation asked in a change that rolls back
 * sends nothing.
 */
final class ClaimOperationsTest extends ClaimsTestCase
{
    public function test_the_list_says_where_each_person_the_move_brought_stands(): void
    {
        [, $headers] = $this->signedIn([Permission::MembersClaimView, Permission::MembersClaimInvite]);
        $plan = $this->fixture->plan();
        $claimed = $this->brought($this->people->withSignIn());
        $notInvited = $this->brought($this->holderOf($this->fixture->inGoodStanding($plan)));
        $invited = $this->brought($this->holderOf($this->fixture->inGoodStanding($plan)));
        $noAddress = $this->brought($this->app->make(PersonRecords::class)->create(new NewPerson(name: 'No Address Sample')));
        $unseen = $this->brought();
        $notBrought = $this->people->person();
        $this->callOperation('POST', '/api/v1/people/'.$invited->public_id.'/claimInvitations', null, $this->keyed($headers))->assertStatus(202)->assertJsonPath('state', 'sending');
        $this->workQueue();

        $listed = $this->callOperation('GET', '/api/v1/claimStates', null, $headers)->assertStatus(200);

        $states = [];
        foreach ((array) $listed->json('items') as $item) {
            $this->assertIsArray($item);
            $states[$item['person']['id']] = [$item['state'], $item['heldBack']];
        }
        $this->assertSame(['claimed', null], $states[$claimed->public_id]);
        $this->assertSame(['notInvited', null], $states[$notInvited->public_id]);
        $this->assertSame(['invited', null], $states[$invited->public_id]);
        $this->assertSame(['heldBack', 'noAddressOnFile'], $states[$noAddress->public_id]);
        $this->assertSame(['heldBack', 'notSeenRecently'], $states[$unseen->public_id], 'A person no membership ever covered was never seen.');
        $this->assertArrayNotHasKey($notBrought->public_id, $states, 'Only the people the move brought are listed.');
        $this->assertStringContainsString('no-store', (string) $listed->headers->get('Cache-Control'));
    }

    public function test_a_person_the_caller_may_not_be_given_is_in_no_row_and_is_not_found(): void
    {
        [, $headers] = $this->signedIn([Permission::MembersClaimView, Permission::MembersClaimInvite]);
        $plan = $this->fixture->plan();
        $hidden = $this->brought($this->holderOf($this->fixture->inGoodStanding($plan)));
        $shown = $this->brought($this->holderOf($this->fixture->inGoodStanding($plan)));
        $this->hiding()->hide($hidden->publicId(), VisibilityClass::Name);

        $ids = array_map(static fn (array $item): string => $item['person']['id'], (array) $this->callOperation('GET', '/api/v1/claimStates', null, $headers)->json('items'));
        $this->assertContains($shown->public_id, $ids);
        $this->assertNotContains($hidden->public_id, $ids);

        $asHidden = $this->callOperation('POST', '/api/v1/people/'.$hidden->public_id.'/claimInvitations', null, $this->keyed($headers));
        $asNobody = $this->callOperation('POST', '/api/v1/people/'.$this->unknownId()->value.'/claimInvitations', null, $this->keyed($headers));
        $asHidden->assertStatus(404);
        $this->assertSame($asNobody->getStatusCode(), $asHidden->getStatusCode());
        $this->assertSame($asNobody->json('error.code'), $asHidden->json('error.code'));
        $this->assertSame(0, $this->stored(ClaimInvitation::class)->where('person_id', $hidden->id)->count());
    }

    public function test_one_invitation_sends_a_link_to_the_address_on_file_and_a_second_waits_for_it_to_run_out(): void
    {
        [, $headers] = $this->signedIn([Permission::MembersClaimInvite]);
        $person = $this->brought($this->holderOf($this->fixture->inGoodStanding()));
        $address = (string) $this->app->make(PersonRecords::class)->email($person)?->value;
        $uri = '/api/v1/people/'.$person->public_id.'/claimInvitations';

        $sent = $this->callOperation('POST', $uri, null, $this->keyed($headers));
        $sent->assertStatus(202)->assertJsonPath('person.id', $person->public_id)->assertJsonPath('state', 'sending');
        $this->assertStringContainsString('no-store', (string) $sent->headers->get('Cache-Control'));
        $this->assertSame([], $this->notifier->sent, 'Nothing is sent before the worker runs.');
        $this->workQueue();
        $this->assertCount(1, $this->notifier->to(SignInPagesNotices::CLAIM_LINK, $address));
        $this->assertNotNull($this->stored(ClaimInvitation::class)->where('person_id', $person->id)->sole()->sign_in_link_id);

        $again = $this->callOperation('POST', $uri, null, $this->keyed($headers));
        $again->assertStatus(409)->assertJsonPath('error.code', 'claimInvitationRefused');
        $this->travel(15)->days();
        $this->assertSame('linkRanOut', $this->app->make(ClaimInvitations::class)->state($person)->state->value);
        [, $headers] = $this->signedIn([Permission::MembersClaimInvite]);
        $this->callOperation('POST', $uri, null, $this->keyed($headers))->assertStatus(202);
        $this->workQueue();
        $this->assertCount(2, $this->notifier->to(SignInPagesNotices::CLAIM_LINK, $address));
    }

    public function test_one_invitation_needs_a_key_takes_no_body_and_is_made_once_for_one_key(): void
    {
        [, $headers] = $this->signedIn([Permission::MembersClaimInvite]);
        $person = $this->brought($this->holderOf($this->fixture->inGoodStanding()));
        $uri = '/api/v1/people/'.$person->public_id.'/claimInvitations';

        $this->callOperation('POST', $uri, null, $headers)->assertStatus(400)->assertJsonPath('error.code', 'idempotencyKeyNeeded');
        $this->callOperation('POST', $uri, ['address' => 'someone@example.org'], $this->keyed($headers))->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $keyed = $this->keyed($headers);
        $this->callOperation('POST', $uri, null, $keyed)->assertStatus(202);
        $this->callOperation('POST', $uri, null, $keyed)->assertStatus(202);

        $this->assertSame(1, $this->stored(ClaimInvitation::class)->where('person_id', $person->id)->count());
        $this->assertSame(1, $this->waitingJobs());
    }

    public function test_a_run_is_a_dry_run_by_default_and_sends_in_order_of_need_up_to_the_most(): void
    {
        [, $headers] = $this->signedIn([Permission::MembersClaimInvite]);
        $this->settings->set(ClaimsSettings::NOT_SEEN_DAYS, 365);
        $lapsed = $this->brought($this->holderOf($this->fixture->lapsed()));
        $grace = $this->brought($this->holderOf($this->fixture->inGrace()));
        $good = $this->brought($this->holderOf($this->fixture->inGoodStanding()));
        $this->onlyThisTestBrought();

        $dry = $this->callOperation('POST', '/api/v1/claimInvitationRuns', ['whom' => 'notInvited', 'most' => 2], $this->keyed($headers));
        $dry->assertStatus(202)->assertJson(['dryRun' => true, 'considered' => 3, 'invited' => 2, 'leftForLater' => 1, 'heldBack' => []]);
        $mine = [$lapsed->id, $grace->id, $good->id];
        $this->assertSame(0, $this->stored(ClaimInvitation::class)->whereIn('person_id', $mine)->count(), 'A dry run writes nothing.');
        $this->assertSame(0, $this->waitingJobs());

        $this->callOperation('POST', '/api/v1/claimInvitationRuns', ['whom' => 'notInvited', 'most' => 2, 'dryRun' => false], $this->keyed($headers))
            ->assertStatus(202)->assertJson(['dryRun' => false, 'invited' => 2, 'leftForLater' => 1]);

        $invited = $this->stored(ClaimInvitation::class)->whereIn('person_id', $mine)->orderBy('id')->pluck('person_id')->all();
        $this->assertSame([$good->id, $grace->id], $invited, 'Members in good standing first, then grace.');
        $this->workQueue();
        $this->callOperation('POST', '/api/v1/claimInvitationRuns', ['whom' => 'notInvited', 'most' => 10, 'dryRun' => false], $this->keyed($headers))
            ->assertStatus(202)->assertJson(['considered' => 1, 'invited' => 1]);
        $this->assertSame(1, $this->stored(ClaimInvitation::class)->where('person_id', $lapsed->id)->count());
    }

    public function test_no_invitation_goes_to_a_person_past_the_not_seen_limit(): void
    {
        [, $headers] = $this->signedIn([Permission::MembersClaimInvite]);
        $this->settings->set(ClaimsSettings::NOT_SEEN_DAYS, 10);
        $unseen = $this->brought($this->holderOf($this->fixture->lapsed()));
        $seen = $this->brought($this->holderOf($this->fixture->inGoodStanding()));
        $this->onlyThisTestBrought();

        $this->callOperation('POST', '/api/v1/claimInvitationRuns', ['whom' => 'either', 'most' => 10, 'dryRun' => false], $this->keyed($headers))
            ->assertStatus(202)->assertJson(['considered' => 2, 'invited' => 1, 'heldBack' => [['reason' => 'notSeenRecently', 'count' => 1]]]);
        $this->callOperation('POST', '/api/v1/people/'.$unseen->public_id.'/claimInvitations', null, $this->keyed($headers))
            ->assertStatus(409)->assertJsonPath('error.code', 'claimInvitationRefused');
        $this->assertSame(0, $this->stored(ClaimInvitation::class)->where('person_id', $unseen->id)->count());

        $this->settings->set(ClaimsSettings::NOT_SEEN_DAYS, 365);
        $this->callOperation('POST', '/api/v1/people/'.$unseen->public_id.'/claimInvitations', null, $this->keyed($headers))->assertStatus(202);
        $this->settings->set(ClaimsSettings::NOT_SEEN_DAYS, 10);
        $this->workQueue();
        $held = $this->stored(ClaimInvitation::class)->where('person_id', $unseen->id)->sole();
        $this->assertNull($held->sign_in_link_id, 'The worker asks again, and sends nothing to a person gone unseen meanwhile.');
        $this->assertSame('notSeenRecently', $held->held_back?->value);
        $this->assertCount(1, array_filter($this->notifier->sent, static fn (array $sent): bool => $sent['key'] === SignInPagesNotices::CLAIM_LINK));
        $this->assertSame($seen->id, $this->stored(ClaimInvitation::class)->whereIn('person_id', [$seen->id, $unseen->id])->whereNotNull('sign_in_link_id')->sole()->person_id);
    }

    public function test_a_run_asks_a_recent_reauthentication_and_a_key_and_refuses_what_it_does_not_declare(): void
    {
        [, $headers] = $this->signedIn([Permission::MembersClaimInvite]);
        $person = $this->brought($this->holderOf($this->fixture->inGoodStanding()));

        $this->callOperation('POST', '/api/v1/claimInvitationRuns', ['whom' => 'notInvited', 'most' => 5], $headers)->assertStatus(400)->assertJsonPath('error.code', 'idempotencyKeyNeeded');
        $this->callOperation('POST', '/api/v1/claimInvitationRuns', ['whom' => 'notInvited', 'most' => 5, 'everyone' => true], $this->keyed($headers))->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->callOperation('POST', '/api/v1/claimInvitationRuns', ['whom' => 'notInvited'], $this->keyed($headers))->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->reauthentications->given = false;
        $this->callOperation('POST', '/api/v1/claimInvitationRuns', ['whom' => 'notInvited', 'most' => 5, 'dryRun' => false], $this->keyed($headers))->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');

        $this->assertSame(0, $this->stored(ClaimInvitation::class)->where('person_id', $person->id)->count());
    }

    public function test_a_caller_without_the_permission_is_refused(): void
    {
        [, $headers] = $this->signedIn();
        $person = $this->brought();

        $this->callOperation('GET', '/api/v1/claimStates', null, $headers)->assertStatus(403);
        $this->callOperation('POST', '/api/v1/claimInvitationRuns', ['whom' => 'notInvited', 'most' => 5], $this->keyed($headers))->assertStatus(403);
        $this->callOperation('POST', '/api/v1/people/'.$person->public_id.'/claimInvitations', null, $this->keyed($headers))->assertStatus(403);
    }

    public function test_an_invitation_asked_in_a_change_that_rolls_back_sends_nothing(): void
    {
        $person = $this->brought($this->holderOf($this->fixture->inGoodStanding()));
        $invitations = $this->app->make(ClaimInvitations::class);
        try {
            DB::transaction(static function () use ($invitations, $person): void {
                $invitations->invite($person);

                throw new \RuntimeException('The change rolls back.');
            });
        } catch (\RuntimeException) {
        }

        $this->assertSame(0, $this->stored(ClaimInvitation::class)->where('person_id', $person->id)->count());
        $this->assertSame(0, $this->waitingJobs());
        $this->assertSame('notInvited', $invitations->state($this->stored(Person::class)->whereKey($person->id)->sole())->state->value);
    }

    /**
     * The person who holds a membership.
     *
     * @param  Membership  $membership  The membership.
     */
    private function holderOf(Membership $membership): Person
    {
        return $this->stored(Person::class)->whereKey($membership->person_id)->sole();
    }
}
