<?php

declare(strict_types=1);

namespace Tests\Feature\Memberships;

use App\Contracts\Memberships\FreeMonths;
use App\Contracts\Memberships\Memberships;
use App\Contracts\People\PersonMerger;
use App\Enums\Catalogue\Permission;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Enums\Memberships\MembershipWriter;
use App\Jobs\Memberships\SendFreeMonthsNotice;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Memberships\FreeMonthGrant;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPeriod;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Services\Memberships\FreeMonthNotices;
use App\Services\Memberships\FreeMonthService;
use App\Services\SecondFactor\SecondFactorService;
use App\Support\ActedBy;
use App\Support\IntegrationKeys\MadeKey;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\LineTerm;
use App\Support\Ledger\NewInvoice;
use App\Support\Ledger\PriceAdjustment;
use App\Support\Ledger\PricedLine;
use App\Support\Memberships\NewMembership;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PragmaRX\Google2FA\Google2FA;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Ledger\LedgerTestCase;
use Tests\Support\IntegrationKeys\KeysAlone;
use Tests\Support\MemoryLogger;

/**
 * giveFreeMonths, listFreeMonthGrants and revokeFreeMonthGrant (docs/design.md PAY-73, PRM-15, API-22,
 * API-26): an admin who may assign memberships gives one free months with a reason written for the member,
 * after a recent reauthentication and under an idempotency key; the payer is told once; the membership's read
 * counts the months left, worked out from the grants and the term lines that used one, oldest grant first; a
 * grant with no month used is taken back whole from its version tag, and one with a month used is refused.
 * Nobody gives free months to a membership they hold, are covered by or pay for. Giving and taking back charge, raise and credit nothing. The system's door
 * gives once for a record. Payments and permissions, so each protection has its test.
 */
final class FreeMonthsTest extends LedgerTestCase
{
    /** What an admin who gives free months holds, with the classes that read the answer whole. */
    private const array ADMIN = [Permission::MembersFreeMonthGrantCreate, Permission::MembersFreeMonthGrantDelete, Permission::MembersMembershipCreate, Permission::MembersMembershipEnd, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView];

    /** The reason given. */
    private const string REASON = 'Thank you for running the open house.';

    /** The tables of the ledger and of charges, which giving and taking back never write. */
    private const array MONEY_TABLES = ['invoices', 'invoice_lines', 'invoice_line_price_changes', 'invoice_adjustments', 'payments', 'payment_allocations', 'credits', 'refunds', 'charges'];

    public function test_an_admin_gives_free_months_the_membership_counts_them_the_payer_is_told_once_and_nothing_moves(): void
    {
        $membership = $this->fixture->inGoodStanding();
        $holder = $this->holderOf($membership);
        [$admin, $as] = $this->signedIn(self::ADMIN);
        $money = $this->moneyRows();
        $key = ['Idempotency-Key' => 'give-'.$this->unknownId()->value];

        $given = $this->giveMonths($membership, 2, [...$as, ...$key]);

        $given->assertStatus(201)->assertHeader('Cache-Control', 'no-store')
            ->assertJsonPath('membershipId', $membership->public_id)->assertJsonPath('months', 2)->assertJsonPath('reason', self::REASON)
            ->assertJsonPath('monthsUsed', 0)->assertJsonPath('takenBackAt', null)->assertJsonPath('givenBy.id', $admin->public_id);
        $grant = $this->stored(FreeMonthGrant::class)->where('public_id', $given->json('id'))->sole();
        $this->assertSame([$admin->id, null, null], [$grant->given_by_person_id, $grant->given_by_integration_key_id, $grant->source_record]);
        $entry = DB::table('audit_entries')->where('record_public_id', $grant->public_id)->sole();
        $this->assertSame(['created', $admin->public_id, 'giveFreeMonths'], [$entry->action, $entry->actor_person_id, $entry->operation_id]);
        $this->read($membership, $as)->assertJsonPath('freeMonthsLeft', 2);
        $this->assertSame($money, $this->moneyRows(), 'Giving charges, raises and credits nothing.');
        $this->assertSame([$grant->public_id], $this->freeMonthNoticesQueued($membership), 'The payer is told once.');

        $this->giveMonths($membership, 2, [...$as, ...$key])->assertStatus(201)->assertJsonPath('id', $grant->public_id);
        $this->assertSame(1, $this->stored(FreeMonthGrant::class)->where('membership_id', $membership->id)->count(), 'A repeat under the same key gives once.');
        $this->assertSame([$grant->public_id], $this->freeMonthNoticesQueued($membership), 'A repeat tells nobody again.');

        $this->sendNotices($membership);
        $told = array_values(array_filter($this->notifier->sent, static fn (array $sent): bool => $sent['key'] === FreeMonthNotices::GIVEN && $sent['origin'] === FreeMonthNotices::GIVEN.'.'.$grant->public_id));
        $this->assertCount(1, $told);
        $this->assertSame($holder->id, $told[0]['target']->recipient->person?->id);
        $this->assertSame(['2 free months', self::REASON], [$told[0]['target']->parameters['freeMonths'], $told[0]['target']->parameters['reason']], 'A reason that ends a sentence is given as it was written.');
    }

    public function test_the_permission_a_recent_reauthentication_and_an_idempotency_key_are_asked_and_the_input_is_checked(): void
    {
        $membership = $this->fixture->inGoodStanding();
        [, $as] = $this->signedIn(self::ADMIN);
        [, $unable] = $this->signedIn([Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        [, $holder] = $this->signedIn(person: $this->holderOf($membership));

        $this->giveMonths($membership, 1, $unable)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->giveMonths($membership, 1, $holder)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->reauthentications->given = false;
        $this->giveMonths($membership, 1, $as)->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->reauthentications->given = true;
        $this->freshKeyForEachWrite = false;
        $this->giveMonths($membership, 1, $as)->assertStatus(400)->assertJsonPath('error.code', 'idempotencyKeyNeeded');
        $this->freshKeyForEachWrite = true;
        foreach ([['months' => 0, 'reason' => self::REASON], ['months' => 13, 'reason' => self::REASON], ['months' => '2', 'reason' => self::REASON], ['months' => 2, 'reason' => ' '], ['months' => 2, 'reason' => str_repeat('a', 501)], ['months' => 2], ['months' => 2, 'reason' => self::REASON, 'other' => 1]] as $body) {
            $this->callOperation('POST', $this->path($membership), $body, $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        }
        $this->callOperation('POST', '/api/v1/memberships/'.$this->unknownId()->value.'/freeMonthGrants', ['months' => 1, 'reason' => self::REASON], $as)->assertStatus(404);

        $this->assertSame(0, $this->stored(FreeMonthGrant::class)->where('membership_id', $membership->id)->count());
        $this->assertSame([], $this->freeMonthNoticesQueued($membership));
    }

    public function test_a_membership_that_does_not_renew_or_has_lapsed_or_ended_is_refused(): void
    {
        [$admin, $as] = $this->signedIn(self::ADMIN);
        $memberships = $this->app->make(Memberships::class);
        $sponsored = $this->fixture->assigned($this->people->person());
        $canceled = $this->fixture->inGoodStanding();
        $this->assertNotInstanceOf(Refusal::class, $memberships->cancel($canceled, ActedBy::person($admin)));
        $lapsed = $this->fixture->lapsed();
        $ended = $this->fixture->inGoodStanding();
        $this->assertNotInstanceOf(Refusal::class, $memberships->end($ended, $this->fixture->day(-1), 'Moved away.', ActedBy::person($admin)));

        $refused = $this->giveMonths($sponsored, 1, $as)->assertStatus(409)->assertJsonPath('error.code', 'notRenewing');
        $this->giveMonths($canceled, 1, $as)->assertStatus(409)->assertJsonPath('error.code', 'notRenewing');
        $this->giveMonths($lapsed, 1, $as)->assertStatus(409)->assertJsonPath('error.code', 'membershipEnded');
        $this->giveMonths($ended, 1, $as)->assertStatus(409)->assertJsonPath('error.code', 'membershipEnded');

        $this->assertSame("You can't give free months to a membership that does not renew.", $refused->json('error.message'));
        $this->assertSame(0, $this->stored(FreeMonthGrant::class)->whereIn('membership_id', [$sponsored->id, $canceled->id, $lapsed->id, $ended->id])->count());
    }

    public function test_nobody_gives_their_own_membership_or_their_households_free_months_and_a_key_is_refused_its_makers(): void
    {
        [$admin, $as] = $this->signedIn(self::ADMIN);
        $own = $this->fixture->inGoodStanding(holder: $admin);
        $made = KeysAlone::make($this->app, $this->people, self::ADMIN);
        $makers = $this->fixture->inGoodStanding(holder: $this->stored(Person::class)->where('public_id', $made->key->made_by_person)->sole());
        ['membership' => $family, 'adult' => $adult] = $this->fixture->family();
        [, $asAdult] = $this->signedIn(self::ADMIN, person: $adult);

        $refused = $this->giveMonths($own, 1, $as)->assertStatus(422)->assertJsonPath('error.code', 'ownRecord');
        $byKey = $this->giveMonths($makers, 1, KeysAlone::headers($made))->assertJsonPath('error.code', 'ownRecord');
        $this->giveMonths($family, 1, $asAdult)->assertJsonPath('error.code', 'ownRecord');

        $this->assertSame($refused->getStatusCode(), $byKey->getStatusCode());
        $this->assertSame("You can't give free months to a membership you hold or pay for. Another admin does.", $refused->json('error.message'));
        $this->assertSame(0, $this->stored(FreeMonthGrant::class)->whereIn('membership_id', [$own->id, $makers->id, $family->id])->count());
    }

    public function test_nobody_gives_free_months_to_a_membership_they_pay_for_or_whose_household_they_pay_for_and_anyone_else_and_a_key_give_as_before(): void
    {
        [$admin, $as] = $this->signedIn(self::ADMIN);
        $memberships = $this->app->make(Memberships::class);
        $paidFor = $memberships->open(new NewMembership($this->people->person(), $this->fixture->plan(), payer: $admin));
        $this->assertInstanceOf(Membership::class, $paidFor);
        $this->assertInstanceOf(MembershipPeriod::class, $memberships->recordPeriod($paidFor, $this->fixture->day(-10), $this->fixture->day(20), MembershipWriter::Payment));
        ['membership' => $family, 'payer' => $householdPayer] = $this->fixture->family();
        [, $asHouseholdPayer] = $this->signedIn(self::ADMIN, person: $householdPayer);
        [, $asOther] = $this->signedIn(self::ADMIN);
        $made = KeysAlone::make($this->app, $this->people, self::ADMIN);

        $refused = $this->giveMonths($paidFor, 1, $as)->assertStatus(422)->assertJsonPath('error.code', 'ownRecord');
        $this->giveMonths($family, 1, $asHouseholdPayer)->assertStatus(422)->assertJsonPath('error.code', 'ownRecord');
        $this->assertSame("You can't give free months to a membership you hold or pay for. Another admin does.", $refused->json('error.message'));
        $this->assertSame(0, $this->stored(FreeMonthGrant::class)->whereIn('membership_id', [$paidFor->id, $family->id])->count());

        $this->giveMonths($paidFor, 1, $asOther)->assertStatus(201);
        $this->giveMonths($family, 1, KeysAlone::headers($made))->assertStatus(201);
        $this->assertSame(2, $this->stored(FreeMonthGrant::class)->whereIn('membership_id', [$paidFor->id, $family->id])->count());
        foreach ($this->stored(FreeMonthGrant::class)->whereIn('membership_id', [$paidFor->id, $family->id])->pluck('public_id') as $grantId) {
            DB::table('jobs')->where('payload', 'like', '%SendFreeMonthsNotice%')->where('payload', 'like', '%'.$grantId.'%')->delete();
        }
    }

    public function test_the_payer_and_the_holder_list_their_grants_newest_first_and_only_an_admin_is_shown_who_gave_them(): void
    {
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);
        ['membership' => $family, 'payer' => $payer, 'adult' => $adult] = $this->fixture->family();
        [$admin, $as] = $this->signedIn(self::ADMIN);
        $first = $this->giveMonths($family, 1, $as)->assertStatus(201)->json('id');
        $second = $this->giveMonths($family, 3, $as)->assertStatus(201)->json('id');
        [, $asPayer] = $this->signedIn(person: $payer);
        [, $asAdult] = $this->signedIn(person: $adult);
        [, $stranger] = $this->signedIn();

        $listed = $this->list($family, $asPayer)->assertStatus(200)->assertHeader('Cache-Control', 'no-store');

        $this->assertSame([$second, $first], array_column($listed->json('items'), 'id'));
        $listed->assertJsonPath('items.0.months', 3)->assertJsonPath('items.0.reason', self::REASON)->assertJsonMissingPath('items.0.givenBy');
        $this->list($family, $asAdult)->assertStatus(200)->assertJsonPath('items.1.id', $first);
        $this->list($family, $as)->assertJsonPath('items.0.givenBy.id', $admin->public_id)->assertJsonPath('items.0.givenByIntegrationKeyId', null);
        $this->list($family, $stranger)->assertStatus(404);
        $paged = $this->callOperation('GET', $this->path($family).'?limit=1', headers: $as)->assertStatus(200)->assertJsonPath('items.0.id', $second);
        $this->callOperation('GET', $this->path($family).'?limit=1&cursor='.rawurlencode((string) $paged->json('nextCursor')), headers: $as)->assertJsonPath('items.0.id', $first);
        $this->read($family, $asPayer)->assertJsonPath('freeMonthsLeft', 4);
        $this->assertStringNotContainsString(self::REASON, json_encode($log->entries(), JSON_THROW_ON_ERROR), 'The reason is never logged.');
        $this->assertStringContainsString($first, json_encode($log->entries(), JSON_THROW_ON_ERROR), 'The search of the log finds what is put there on purpose.');
    }

    public function test_a_grant_with_nothing_used_is_taken_back_whole_and_counts_no_more_and_a_stale_tag_is_refused(): void
    {
        $membership = $this->fixture->inGoodStanding();
        [$admin, $as] = $this->signedIn(self::ADMIN);
        $kept = $this->giveMonths($membership, 1, $as)->json('id');
        $grantId = (string) $this->giveMonths($membership, 2, $as)->json('id');
        $stale = $this->tagOf($membership, $grantId, $as);
        $money = $this->moneyRows();

        $taken = $this->takeBack($grantId, $as);

        $taken->assertStatus(200)->assertHeader('Cache-Control', 'no-store')->assertJsonPath('id', $grantId)->assertJsonPath('takenBackBy.id', $admin->public_id)->assertJsonPath('monthsUsed', 0);
        $this->assertNotNull($taken->json('takenBackAt'));
        $this->read($membership, $as)->assertJsonPath('freeMonthsLeft', 1);
        $this->assertSame($money, $this->moneyRows(), 'Taking back gives nothing to anyone.');
        $row = $this->stored(FreeMonthGrant::class)->where('public_id', $grantId)->sole();
        $this->assertSame([2, $admin->id], [$row->months, $row->taken_back_by_person_id], 'It is kept on record, marked.');
        $entry = DB::table('audit_entries')->where('record_public_id', $grantId)->where('action', 'updated')->sole();
        $this->assertSame([$admin->public_id, 'revokeFreeMonthGrant'], [$entry->actor_person_id, $entry->operation_id]);
        $this->callOperation('DELETE', $this->grantPath($kept), null, [...$as, 'If-Match' => $stale])->assertStatus(412);
        $this->callOperation('DELETE', $this->grantPath($grantId), null, [...$as, 'If-Match' => $stale])->assertStatus(412);
        $this->callOperation('DELETE', $this->grantPath($grantId), null, $as)->assertStatus(428);
        $this->takeBack($grantId, $as)->assertStatus(200)->assertJsonPath('takenBackAt', $taken->json('takenBackAt'));
        $this->assertSame(1, DB::table('audit_entries')->where('record_public_id', $grantId)->where('action', 'updated')->count(), 'A repeat is answered as it stands.');
        $this->assertNull($this->stored(FreeMonthGrant::class)->where('public_id', $kept)->sole()->taken_back_at);
    }

    public function test_taking_back_asks_the_permission_and_another_memberships_grant_is_not_reached_by_a_member(): void
    {
        $membership = $this->fixture->inGoodStanding();
        [, $as] = $this->signedIn(self::ADMIN);
        $grantId = (string) $this->giveMonths($membership, 1, $as)->json('id');
        [, $holder] = $this->signedIn(person: $this->holderOf($membership));
        [, $viewer] = $this->signedIn([Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);

        $this->callOperation('DELETE', $this->grantPath($grantId), null, [...$holder, 'If-Match' => $this->tagOf($membership, $grantId, $holder)])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('DELETE', $this->grantPath($grantId), null, [...$viewer, 'If-Match' => $this->tagOf($membership, $grantId, $viewer)])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('DELETE', $this->grantPath($this->unknownId()->value), null, [...$as, 'If-Match' => '"x"'])->assertStatus(404);

        $this->assertNull($this->stored(FreeMonthGrant::class)->where('public_id', $grantId)->sole()->taken_back_at);
    }

    public function test_months_used_are_counted_against_the_oldest_grants_first_and_a_used_grant_is_not_taken_back(): void
    {
        $membership = $this->fixture->inGoodStanding();
        [, $as] = $this->signedIn(self::ADMIN);
        $older = (string) $this->giveMonths($membership, 2, $as)->json('id');
        $newer = (string) $this->giveMonths($membership, 1, $as)->json('id');

        $this->usedLine($membership, 2500);

        $this->read($membership, $as)->assertJsonPath('freeMonthsLeft', 2);
        $listed = $this->list($membership, $as)->json('items');
        $this->assertSame([[$newer, 0], [$older, 1]], array_map(static fn (array $item): array => [$item['id'], $item['monthsUsed']], $listed));
        $refused = $this->takeBack($older, $as)->assertStatus(409)->assertJsonPath('error.code', 'freeMonthsUsed');
        $this->assertSame("You can't take these free months back: one of them has been used.", $refused->json('error.message'));
        $this->assertNull($this->stored(FreeMonthGrant::class)->where('public_id', $older)->sole()->taken_back_at);

        $this->takeBack($newer, $as)->assertStatus(200);
        $this->read($membership, $as)->assertJsonPath('freeMonthsLeft', 1);
        $this->usedLine($membership, 2500);
        $this->usedLine($membership, 2500);
        // More used than given leaves none, never fewer.
        $this->read($membership, $as)->assertJsonPath('freeMonthsLeft', 0);
    }

    public function test_the_systems_door_gives_once_for_a_record_names_nobody_and_tells_nobody(): void
    {
        $membership = $this->fixture->inGoodStanding();
        $other = $this->fixture->inGoodStanding();
        $door = $this->app->make(FreeMonths::class);
        $source = 'referral:'.$this->unknownId()->value;

        $first = $door->give($membership, 1, 'For bringing a new member.', ActedBy::system(), $source);
        $again = $door->give($membership, 1, 'For bringing a new member.', ActedBy::system(), $source);
        $elsewhere = $door->give($other, 3, 'For bringing a new member.', ActedBy::system(), $source);

        $this->assertInstanceOf(FreeMonthGrant::class, $first);
        $this->assertInstanceOf(FreeMonthGrant::class, $again);
        $this->assertInstanceOf(FreeMonthGrant::class, $elsewhere);
        $this->assertSame([$first->public_id, $first->public_id], [$again->public_id, $elsewhere->public_id], 'A repeat names the first grant.');
        $this->assertSame(1, $this->stored(FreeMonthGrant::class)->whereIn('membership_id', [$membership->id, $other->id])->count());
        $this->assertSame([null, null], [$first->given_by_person_id, $first->given_by_integration_key_id]);
        $this->assertSame([1, 0], array_values($door->leftOf([$membership, $other])));
        $this->assertSame([], $this->freeMonthNoticesQueued($membership, $other), 'What the system gives for a record is told by the part that owns the record.');
        [, $as] = $this->signedIn(self::ADMIN);
        $this->list($membership, $as)->assertJsonPath('items.0.givenBy', null)->assertJsonPath('items.0.givenByIntegrationKeyId', null);
    }

    public function test_a_key_gives_and_takes_back_and_each_act_names_the_key_and_a_personal_token_its_person(): void
    {
        $membership = $this->fixture->inGoodStanding();
        $made = KeysAlone::make($this->app, $this->people, self::ADMIN);
        [, $seeing] = $this->signedIn([...self::ADMIN, Permission::SystemIntegrationKeyView]);

        $grantId = (string) $this->giveMonths($membership, 1, KeysAlone::headers($made))->assertStatus(201)->assertJsonPath('givenBy', null)->json('id');
        $this->callOperation('DELETE', $this->grantPath($grantId), null, [...KeysAlone::headers($made), 'If-Match' => $this->tagOf($membership, $grantId, KeysAlone::headers($made))])->assertStatus(200);

        $row = $this->stored(FreeMonthGrant::class)->where('public_id', $grantId)->sole();
        $this->assertSame([null, $made->key->id, null, $made->key->id], [$row->given_by_person_id, $row->given_by_integration_key_id, $row->taken_back_by_person_id, $row->taken_back_by_integration_key_id]);
        $this->assertActorIsTheKey($grantId, $made);
        $this->list($membership, $seeing)->assertJsonPath('items.0.givenByIntegrationKeyId', $made->key->public_id)->assertJsonPath('items.0.takenBackByIntegrationKeyId', $made->key->public_id);
        $this->assertSame([$grantId], $this->freeMonthNoticesQueued($membership), 'A key\'s giving tells the payer, as an admin\'s does.');

        $person = $this->people->withSignIn();
        $factors = $this->app->make(SecondFactorService::class);
        $secret = $factors->newAuthenticator($person)->secret;
        $this->assertNotInstanceOf(Refusal::class, $factors->setUpAuthenticator($person, 'Phone', $secret, $this->app->make(Google2FA::class)->getCurrentOtp($secret)));
        [, $token] = $this->signedInWithPersonalToken(self::ADMIN, $person);
        $byToken = (string) $this->giveMonths($membership, 1, $token)->assertStatus(201)->json('id');
        $this->assertSame([$person->id, null], [$this->stored(FreeMonthGrant::class)->where('public_id', $byToken)->sole()->given_by_person_id, $this->stored(FreeMonthGrant::class)->where('public_id', $byToken)->sole()->given_by_integration_key_id]);
    }

    public function test_a_merge_moves_who_gave_and_who_took_back_a_grant_to_the_person_kept(): void
    {
        $membership = $this->fixture->inGoodStanding();
        $kept = $this->people->person();
        $merged = $this->people->person();
        $grants = $this->app->make(FreeMonthService::class);
        $grant = $grants->give($membership, 1, self::REASON, ActedBy::person($merged), null);
        $this->assertInstanceOf(FreeMonthGrant::class, $grant);
        $this->assertInstanceOf(FreeMonthGrant::class, $grants->takeBack($grant, ActedBy::person($merged)));

        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $merged));

        $row = $this->stored(FreeMonthGrant::class)->whereKey($grant->id)->sole();
        $this->assertSame([$kept->id, $kept->id], [$row->given_by_person_id, $row->taken_back_by_person_id]);
    }

    public function test_the_statements_of_a_memberships_read_and_of_a_page_of_memberships_do_not_grow_with_their_grants(): void
    {
        [, $as] = $this->signedIn([...self::ADMIN, Permission::MembersMembershipView, Permission::MembersReferralView]);
        $memberships = [$this->fixture->inGoodStanding(), $this->fixture->inGoodStanding(), $this->fixture->inGoodStanding(), $this->fixture->inGoodStanding()];
        $first = $memberships[0];
        $this->giveMonths($first, 1, $as)->assertStatus(201);
        $read = fn (): TestResponse => $this->read($first, $as)->assertStatus(200);
        $list = fn (): TestResponse => $this->callOperation('GET', '/api/v1/memberships?limit=50', headers: $as)->assertStatus(200);
        $read();
        $list();
        $oneRead = $this->statementsOf($read);
        $oneList = $this->statementsOf($list);
        foreach ($memberships as $membership) {
            foreach (range(1, 2) as $more) {
                $this->giveMonths($membership, $more, $as)->assertStatus(201);
            }
        }

        $this->assertSame($oneRead, $this->statementsOf($read), 'Three grants cost what one does.');
        $this->assertSame($oneList, $this->statementsOf($list), 'The grants of four memberships cost what one\'s do.');
        $read()->assertJsonPath('freeMonthsLeft', 4);
    }

    /**
     * Give a membership free months through the API.
     *
     * @param  Membership  $membership  The membership.
     * @param  int  $months  How many.
     * @param  array<string, string>  $headers  The caller.
     * @return TestResponse<Response>
     */
    private function giveMonths(Membership $membership, int $months, array $headers): TestResponse
    {
        return $this->callOperation('POST', $this->path($membership), ['months' => $months, 'reason' => self::REASON], $headers);
    }

    /**
     * Take a grant back through the API, from the tag its row gives the caller.
     *
     * @param  string  $grantId  The grant's public id.
     * @param  array<string, string>  $headers  The caller.
     * @return TestResponse<Response>
     */
    private function takeBack(string $grantId, array $headers): TestResponse
    {
        return $this->callOperationFromRead('DELETE', $this->grantPath($grantId), null, $headers);
    }

    /**
     * List a membership's grants through the API.
     *
     * @param  Membership  $membership  The membership.
     * @param  array<string, string>  $headers  The caller.
     * @return TestResponse<Response>
     */
    private function list(Membership $membership, array $headers): TestResponse
    {
        return $this->callOperation('GET', $this->path($membership).'?limit=50', null, $headers);
    }

    /**
     * Read a membership through the API.
     *
     * @param  Membership  $membership  The membership.
     * @param  array<string, string>  $headers  The caller.
     * @return TestResponse<Response>
     */
    private function read(Membership $membership, array $headers): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/memberships/'.$membership->public_id, null, $headers);
    }

    /**
     * The tag a grant's row gives a caller now, read as the admin's list gives it.
     *
     * @param  Membership  $membership  The grant's membership.
     * @param  string  $grantId  The grant's public id.
     * @param  array<string, string>  $headers  The caller.
     */
    private function tagOf(Membership $membership, string $grantId, array $headers): string
    {
        [, $as] = $this->signedIn(self::ADMIN);
        $items = $this->list($membership, $as)->json('items');
        foreach (is_array($items) ? $items : [] as $item) {
            if (is_array($item) && ($item['id'] ?? null) === $grantId && is_string($item['etag'] ?? null)) {
                return $item['etag'];
            }
        }
        $this->fail('The grant is not in its membership\'s list.');
    }

    /**
     * The path of a membership's grants.
     *
     * @param  Membership  $membership  The membership.
     */
    private function path(Membership $membership): string
    {
        return '/api/v1/memberships/'.$membership->public_id.'/freeMonthGrants';
    }

    /**
     * The path of one grant.
     *
     * @param  string  $grantId  Its public id.
     */
    private function grantPath(string $grantId): string
    {
        return '/api/v1/freeMonthGrants/'.$grantId;
    }

    /**
     * A term line of a membership that a free month's price change took some of, raised to its payer.
     *
     * @param  Membership  $membership  The membership.
     * @param  int  $off  How much the change took off the price of 2500.
     * @return array{0: Invoice, 1: InvoiceLine}
     */
    private function usedLine(Membership $membership, int $off): array
    {
        $payer = $this->stored(Person::class)->whereKey($membership->payer_person_id)->sole();
        $invoice = $this->ledger()->raise(new NewInvoice($payer, LedgerInvoiceType::Renewal, [
            new PricedLine(
                new DueItem(InvoiceLineType::MembershipTerm, $membership->public_id, 'A term', $this->ledgerRows->money(2500), new LineTerm($this->fixture->day(21), $this->fixture->day(50))),
                [new PriceAdjustment($this->ledgerRows->money(-$off), 'Free month: '.self::REASON, FreeMonthService::RULE)],
            ),
        ], $this->fixture->day(0)));
        $this->assertInstanceOf(Invoice::class, $invoice);

        return [$invoice, $this->stored(InvoiceLine::class)->where('invoice_id', $invoice->id)->sole()];
    }

    /**
     * The holder of a membership.
     *
     * @param  Membership  $membership  The membership.
     */
    private function holderOf(Membership $membership): Person
    {
        return $this->stored(Person::class)->whereKey($membership->person_id)->sole();
    }

    /**
     * How many rows each table of money holds.
     *
     * @return array<string, int>
     */
    private function moneyRows(): array
    {
        $rows = [];
        foreach (self::MONEY_TABLES as $table) {
            $rows[$table] = DB::table($table)->count();
        }

        return $rows;
    }

    /**
     * The grants of some memberships whose notice is on the job queue, by their public ids, in the order pushed.
     *
     * @param  Membership  ...$memberships  The memberships.
     * @return list<string>
     */
    private function freeMonthNoticesQueued(Membership ...$memberships): array
    {
        $mine = $this->grantIdsOf(array_values($memberships));
        $queued = [];
        foreach ($this->jobsOfNotices() as $job) {
            if (in_array($job->grantId, $mine, true)) {
                $queued[] = $job->grantId;
            }
        }

        return $queued;
    }

    /**
     * Work the notices of the grants of a membership on the job queue, as the worker would, outside any
     * transaction.
     *
     * @param  Membership  $membership  The membership.
     */
    private function sendNotices(Membership $membership): void
    {
        $mine = $this->grantIdsOf([$membership]);
        foreach ($this->jobsOfNotices() as $job) {
            if (in_array($job->grantId, $mine, true)) {
                $job->handle($this->app->make(FreeMonthNotices::class));
            }
        }
    }

    /**
     * The public ids of the grants of some memberships.
     *
     * @param  list<Membership>  $memberships  The memberships.
     * @return list<string>
     */
    private function grantIdsOf(array $memberships): array
    {
        /** @var list<string> */
        return array_values($this->stored(FreeMonthGrant::class)->whereIn('membership_id', array_map(static fn (Membership $membership): int => $membership->id, $memberships))->pluck('public_id')->all());
    }

    /**
     * The jobs of the notices of free months on the queue, in the order pushed.
     *
     * @return list<SendFreeMonthsNotice>
     */
    private function jobsOfNotices(): array
    {
        $jobs = [];
        foreach (DB::table('jobs')->orderBy('id')->get() as $job) {
            $command = json_decode((string) $job->payload, true, 512, JSON_THROW_ON_ERROR)['data']['command'] ?? '';
            $sent = is_string($command) ? unserialize($command, ['allowed_classes' => [SendFreeMonthsNotice::class]]) : null;
            if ($sent instanceof SendFreeMonthsNotice) {
                $jobs[] = $sent;
            }
        }

        return $jobs;
    }

    /**
     * How many statements a call runs.
     *
     * @param  \Closure(): mixed  $call  The call.
     */
    private function statementsOf(\Closure $call): int
    {
        $count = 0;
        DB::listen(static function () use (&$count): void {
            $count++;
        });
        $call();

        return $count;
    }

    /**
     * That the newest audit entry of a record names the key as its actor, and no person.
     *
     * @param  string  $recordId  The record's public id.
     * @param  MadeKey  $made  The key.
     */
    private function assertActorIsTheKey(string $recordId, MadeKey $made): void
    {
        $entry = DB::table('audit_entries')->where('record_public_id', $recordId)->orderByDesc('sequence')->first();
        $this->assertNotNull($entry, $recordId);
        $this->assertSame(['integrationKey', $made->key->public_id, null], [$entry->actor_type, $entry->actor_integration_key_id, $entry->actor_person_id], $recordId);
    }
}
