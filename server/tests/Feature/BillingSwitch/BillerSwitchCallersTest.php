<?php

declare(strict_types=1);

namespace Tests\Feature\BillingSwitch;

use App\Enums\Catalogue\Permission;
use App\Enums\Memberships\MembershipBiller;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Billing\MembershipTermDays;
use Tests\Support\IntegrationKeys\KeyActorChecks;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * Who may switch a membership's biller (docs/design.md MIG-14, API-22, AUD-1, SEC-59), with the clock
 * stopped: an integration key given the permission switches as an admin does and the trail names the key;
 * a key without it, and a person without it, are refused and nothing changes; a personal token switches as
 * its person, and the trail names the person; a switch asks a recent reauthentication.
 */
final class BillerSwitchCallersTest extends BillingSwitchTestCase
{
    public function test_a_key_given_the_permission_switches_and_the_trail_names_the_key(): void
    {
        $today = $this->billingToday();
        $membership = $this->fromSource($this->payer(), MembershipTermDays::monthBefore($today), MembershipTermDays::after($today, -1));
        $made = KeysAlone::make($this->app, $this->people, self::SWITCHES);

        $this->switchTo($membership, MembershipBiller::Here, KeysAlone::headers($made))->assertStatus(200)->assertJsonPath('billedBy', 'here');

        $this->assertSame(MembershipBiller::Here, $this->reread($membership)->billed_by);
        KeyActorChecks::assertActorIsTheKey($this, $membership->public_id, $made);
        $this->callOperation('GET', '/api/v1/billerSwitches?limit=1', headers: KeysAlone::headers($made))->assertStatus(200);
    }

    public function test_a_key_or_a_person_without_the_permission_is_refused_and_nothing_changes(): void
    {
        $today = $this->billingToday();
        $membership = $this->fromSource($this->payer(), MembershipTermDays::monthBefore($today), MembershipTermDays::after($today, -1));
        $unable = KeysAlone::make($this->app, $this->people, [Permission::MoneyBillerSwitchView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MoneyAccountView]);
        [, $as] = $this->signedIn([Permission::MoneyBillerSwitchView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MoneyAccountView]);

        $this->switchTo($membership, MembershipBiller::Here, KeysAlone::headers($unable))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->switchTo($membership, MembershipBiller::Here, $as)->assertStatus(403)->assertJsonPath('error.permission', 'money.billerSwitch.switchBiller');

        $this->assertSame(MembershipBiller::ImportSource, $this->reread($membership)->billed_by);
    }

    public function test_a_personal_token_switches_as_its_person(): void
    {
        $today = $this->billingToday();
        $membership = $this->fromSource($this->payer(), MembershipTermDays::monthBefore($today), MembershipTermDays::after($today, -1));
        [$owner, $token] = $this->signedInWithPersonalToken(self::SWITCHES, KeyActorChecks::withFactor($this->app, $this->people));

        $this->switchTo($membership, MembershipBiller::Here, $token)->assertStatus(200);

        $entry = DB::table('audit_entries')->where('record_public_id', $membership->public_id)->orderByDesc('sequence')->first();
        $this->assertNotNull($entry);
        $this->assertSame([$owner->public_id, null], [$entry->actor_person_id, $entry->actor_integration_key_id]);
    }

    public function test_a_switch_asks_a_recent_reauthentication(): void
    {
        $today = $this->billingToday();
        $membership = $this->fromSource($this->payer(), MembershipTermDays::monthBefore($today), MembershipTermDays::after($today, -1));
        [, $as] = $this->signedIn(self::SWITCHES);
        $this->reauthentications->given = false;

        $this->switchTo($membership, MembershipBiller::Here, $as)->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');

        $this->assertSame(MembershipBiller::ImportSource, $this->reread($membership)->billed_by);
    }
}
