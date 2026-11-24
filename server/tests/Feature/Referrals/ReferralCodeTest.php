<?php

declare(strict_types=1);

namespace Tests\Feature\Referrals;

use App\Enums\Catalogue\Permission;
use App\Models\People\Person;
use App\Models\Referrals\ReferralCode;
use App\Support\Referrals\ReferralSettings;
use App\Support\System\SystemSettings;
use Illuminate\Testing\TestResponse;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Memberships\MembershipsTestCase;
use Tests\Support\IntegrationKeys\KeysAlone;
use Tests\Support\MemoryLogger;
use Tests\Support\TableText;

/**
 * setReferralCode (docs/design.md REF-1, SEC-10, PRM-15): a member in good standing or grace gets their own
 * code, made at the first ask and the same at every ask after, with the link that carries it; a person who
 * is not a member, or whose membership lapsed, does not hold the permission; good standing reaches the
 * person's own record alone, so another member, a household's adult among them, is answered as an id that
 * names nobody, while a role or a key that carries the permission reaches anyone. Nothing is given while
 * referrals are off. A permission, so each protection has its test.
 */
final class ReferralCodeTest extends MembershipsTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->settings->set(ReferralSettings::ON, true);
    }

    public function test_a_member_in_good_standing_gets_a_code_and_its_link_and_a_second_ask_answers_the_same_code(): void
    {
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);
        $this->settings->set(SystemSettings::FRONTEND_ADDRESS, 'https://frontend.example.org/');
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);

        $first = $this->setCode($member, $as)->assertStatus(200)->assertHeader('Cache-Control', 'no-store');
        $code = (string) $first->json('code');

        $this->assertMatchesRegularExpression('/^[0-9ABCDEFGHJKMNPQRSTVWXYZ]{8}$/', $code, 'Eight characters of Crockford\'s base32.');
        $first->assertJsonPath('link', 'https://frontend.example.org/join?referral='.$code);
        $this->setCode($member, $as)->assertStatus(200)->assertJsonPath('code', $code);
        $this->assertSame(1, $this->stored(ReferralCode::class)->where('person_id', $member->id)->count(), 'A second ask makes nothing.');
        $this->assertStringNotContainsString($code, json_encode($log->entries(), JSON_THROW_ON_ERROR), 'The code is never logged.');
        $this->assertFalse(TableText::anyHolds(['audit_entries', 'jobs', 'hook_outbox'], $code), 'The trail says the code was made and never holds it.');
    }

    public function test_the_link_is_null_while_the_frontends_address_is_not_set(): void
    {
        $this->settings->set(SystemSettings::FRONTEND_ADDRESS, '');
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);

        $this->setCode($member, $as)->assertStatus(200)->assertJsonPath('link', null);
    }

    public function test_a_member_in_grace_gets_one_and_a_person_who_is_not_a_member_or_whose_membership_lapsed_does_not_hold_the_permission(): void
    {
        $grace = $this->stored(Person::class)->whereKey($this->fixture->inGrace()->person_id)->sole();
        [, $asGrace] = $this->signedIn(person: $grace);
        $this->setCode($grace, $asGrace)->assertStatus(200);

        $lapsed = $this->stored(Person::class)->whereKey($this->fixture->lapsed()->person_id)->sole();
        [, $asLapsed] = $this->signedIn(person: $lapsed);
        $this->setCode($lapsed, $asLapsed)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'members.referralCode.edit');
        [$nobody, $asNobody] = $this->signedIn();
        $this->setCode($nobody, $asNobody)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertSame(0, $this->stored(ReferralCode::class)->whereIn('person_id', [$lapsed->id, $nobody->id])->count());
    }

    public function test_good_standing_reaches_the_members_own_record_alone_and_another_member_is_not_found(): void
    {
        $member = $this->member();
        $other = $this->member();
        [, $as] = $this->signedIn(person: $member);
        ['payer' => $payer, 'adult' => $adult] = $this->fixture->family();
        [, $asAdult] = $this->signedIn(person: $adult);
        $missing = $this->callOperation('PUT', '/api/v1/people/'.$this->unknownId()->value.'/referralCode', null, $as)->assertStatus(404);

        $this->setCode($other, $as)->assertStatus(404)->assertJsonPath('error.message', $missing->json('error.message'));
        $this->callOperation('GET', '/api/v1/people/'.$other->public_id.'/referrals', null, $as)->assertStatus(404);
        $this->setCode($payer, $asAdult)->assertStatus(404);
        $this->assertSame(0, $this->stored(ReferralCode::class)->whereIn('person_id', [$other->id, $payer->id])->count());
    }

    public function test_a_role_or_a_key_that_carries_the_permission_gets_anyones_code(): void
    {
        $member = $this->member();
        $stranger = $this->people->person();
        [, $asRole] = $this->signedIn([Permission::MembersPersonReferralView, Permission::MembersReferralCodeEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $made = KeysAlone::make($this->app, $this->people, [Permission::MembersPersonReferralView, Permission::MembersReferralCodeEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);

        $this->setCode($member, $asRole)->assertStatus(200);
        $this->setCode($stranger, KeysAlone::headers($made))->assertStatus(200);
        $this->callOperation('GET', '/api/v1/people/'.$member->public_id.'/referrals', null, KeysAlone::headers($made))->assertStatus(200);

        $this->assertSame(2, $this->stored(ReferralCode::class)->whereIn('person_id', [$member->id, $stranger->id])->count());
    }

    public function test_nothing_is_given_while_referrals_are_off(): void
    {
        $this->settings->set(ReferralSettings::ON, false);
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);

        $this->setCode($member, $as)->assertStatus(422)->assertJsonPath('error.code', 'referralsOff')->assertJsonPath('error.message', 'Referrals are not offered right now.');
        $this->assertSame(0, $this->stored(ReferralCode::class)->where('person_id', $member->id)->count());
    }

    /**
     * A new person in good standing.
     */
    private function member(): Person
    {
        return $this->stored(Person::class)->whereKey($this->fixture->inGoodStanding()->person_id)->sole();
    }

    /**
     * Ask for a person's code through the API.
     *
     * @param  Person  $person  Whose code.
     * @param  array<string, string>  $headers  The caller.
     * @return TestResponse<Response>
     */
    private function setCode(Person $person, array $headers): TestResponse
    {
        return $this->callOperation('PUT', '/api/v1/people/'.$person->public_id.'/referralCode', null, $headers);
    }
}
