<?php

declare(strict_types=1);

namespace Tests\Feature\BillingSwitch;

use App\Enums\Catalogue\Permission;
use App\Enums\Memberships\MembershipBiller;
use Database\Fixtures\ShadowBillingFixture;
use Tests\Feature\Billing\MembershipTermDays;

/**
 * The list of the move off the import source, with the clock stopped (MIG-16, MIG-17, SEC-10).
 *
 * Each test looks only at its own rows, since the run's tables keep what every earlier test made.
 */
final class BillerSwitchListTest extends BillingSwitchTestCase
{
    public function test_the_list_gives_each_row_kept_to_each_filter_and_sorted(): void
    {
        $today = $this->billingToday();
        $readyPayer = $this->payer();
        $ready = $this->fromSource($readyPayer, MembershipTermDays::monthBefore($today), MembershipTermDays::after($today, 2));
        $renewing = $this->fromSource($this->payer(null), MembershipTermDays::monthBefore($today), MembershipTermDays::after($today, 1), true);
        $switched = $this->fromSource($this->payer(), MembershipTermDays::monthBefore($today), MembershipTermDays::after($today, 3));
        $this->switchAsAdmin($switched, MembershipBiller::Here)->assertStatus(200);
        $ours = [$ready->public_id, $renewing->public_id, $switched->public_id];

        $rows = $this->listed('');
        $this->assertSame([true, false, false], array_map(static fn (string $id): bool => $rows[$id]['ready'], $ours));
        $this->assertSame(['importSource', 'importSource', 'here'], array_map(static fn (string $id): string => $rows[$id]['billedBy'], $ours));
        $this->assertSame(['byHand', 'automatic', 'byHand'], array_map(static fn (string $id): string => $rows[$id]['sourceRenewal'], $ours));
        $this->assertSame([true, false, true], array_map(static fn (string $id): bool => $rows[$id]['savedMethod'], $ours));
        $this->assertSame([null, null, $today], array_map(static fn (string $id): ?string => $rows[$id]['switchedOn'], $ours));
        $this->assertSame([MembershipTermDays::after($today, 2), $readyPayer->display_name, $readyPayer->public_id], [$rows[$ready->public_id]['paidThrough'], $rows[$ready->public_id]['membership']['person']['name'], $rows[$ready->public_id]['payer']['id']]);
        $this->assertSame(['sourceStillRenews', 'noSavedMethod'], array_column($rows[$renewing->public_id]['notReadyReasons'], 'code'));
        $this->assertSame([], $rows[$switched->public_id]['notReadyReasons'], 'A membership billed here has no reasons.');

        $this->assertSame([$ready->public_id], $this->ours('?ready=true', $ours));
        $this->assertSame([$renewing->public_id, $switched->public_id], $this->ours('?ready=false', $ours, sorted: true));
        $this->assertSame([$switched->public_id], $this->ours('?billedBy=here', $ours));
        $this->assertSame([$renewing->public_id], $this->ours('?sourceRenewal=automatic', $ours));
        $this->assertSame([], $this->ours('?sourceRenewal=unknown', $ours));
        $this->assertSame([$renewing->public_id, $ready->public_id, $switched->public_id], $this->ours('?sort=paidThrough', $ours), 'By the last day paid for.');
        $names = array_map(fn (string $id): string => mb_strtolower($this->listed('')[$id]['membership']['person']['name']), $this->ours('', $ours));
        $sortedNames = $names;
        sort($sortedNames);
        $this->assertSame($sortedNames, $names, 'By the member\'s name.');
    }

    public function test_ready_and_its_reasons_agree_with_the_switch(): void
    {
        $today = $this->billingToday();
        $payer = $this->payer(null);
        $membership = $this->fromSource($payer, MembershipTermDays::monthBefore($today), MembershipTermDays::after($today, 1), null);
        $reasons = $this->listed('')[$membership->public_id]['notReadyReasons'];
        $this->assertSame(['sourceStillRenews', 'noSavedMethod'], array_column($reasons, 'code'));

        $this->switchAsAdmin($membership, MembershipBiller::Here)->assertStatus(422)->assertJsonPath('error.code', $reasons[0]['code'])->assertJsonPath('error.message', $reasons[0]['message']);
        $this->sourceNowSays($membership, MembershipTermDays::after($today, 1), false);
        $this->refresh($payer);
        $reasons = $this->listed('')[$membership->public_id]['notReadyReasons'];
        $this->switchAsAdmin($membership, MembershipBiller::Here)->assertStatus(422)->assertJsonPath('error.code', $reasons[0]['code'])->assertJsonPath('error.message', $reasons[0]['message']);
        $this->assertFalse($this->listed('')[$membership->public_id]['ready']);

        $this->switchAsAdmin($membership, MembershipBiller::Here, 'Pays by cash at the front desk.')->assertStatus(200);
    }

    public function test_the_first_charge_and_a_payment_the_source_took_after_the_switch_are_on_the_row(): void
    {
        $today = $this->billingToday();
        $payer = $this->payer();
        $membership = $this->fromSource($payer, MembershipTermDays::monthBefore($today), MembershipTermDays::after($today, -1));
        $this->switchAsAdmin($membership, MembershipBiller::Here)->assertStatus(200)->assertJsonPath('firstCharge', null)->assertJsonPath('sourcePaymentsSinceSwitch', []);

        $this->runSchedule();
        $this->app->make(ShadowBillingFixture::class)->sourceRenewal($payer, $today, 2500, paid: true);

        $row = $this->listed('')[$membership->public_id];
        $invoice = $this->renewals($payer)[0];
        $this->assertSame([$invoice->public_id, $invoice->due_on, 'paid'], [$row['firstCharge']['invoiceId'], $row['firstCharge']['dueOn'], $row['firstCharge']['state']]);
        $this->assertCount(1, $row['sourcePaymentsSinceSwitch']);
        $this->assertSame([$today, 2500], [$row['sourcePaymentsSinceSwitch'][0]['receivedOn'], $row['sourcePaymentsSinceSwitch'][0]['amount']['amount']]);
    }

    public function test_a_payment_the_source_took_is_not_set_on_a_switched_row_while_the_payer_has_a_membership_the_source_still_bills(): void
    {
        $today = $this->billingToday();
        $payer = $this->payer();
        $switched = $this->fromSource($payer, MembershipTermDays::monthBefore($today), MembershipTermDays::after($today, 3));
        $this->fromSource($payer, MembershipTermDays::monthBefore($today), MembershipTermDays::after($today, 3), true);
        $this->switchAsAdmin($switched, MembershipBiller::Here)->assertStatus(200);

        $this->app->make(ShadowBillingFixture::class)->sourceRenewal($payer, $today, 2500, paid: true);

        $this->assertSame([], $this->listed('')[$switched->public_id]['sourcePaymentsSinceSwitch'], 'The source\'s record names the payer alone, and the payment may be for the membership it still bills.');
    }

    public function test_a_row_is_given_only_to_a_caller_who_may_see_its_payer_and_the_switch_refuses_it(): void
    {
        $today = $this->billingToday();
        $membership = $this->fromSource($this->payer(), MembershipTermDays::monthBefore($today), MembershipTermDays::after($today, -1));
        [, $unnamed] = $this->signedIn([Permission::MoneyBillerSwitchView, Permission::MoneyBillerSwitchRecordHandedOverMethods, Permission::MoneyBillerSwitchSwitchBiller]);
        [, $none] = $this->signedIn([Permission::MembersPersonView, Permission::MembersPersonPhotoView]);

        $this->assertNotContains($membership->public_id, array_keys($this->listed('', $unnamed)));
        $this->switchTo($membership, MembershipBiller::Here, $unnamed)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/billerSwitches', headers: $none)->assertStatus(403)->assertJsonPath('error.permission', 'money.billerSwitch.view');
        $this->switchTo($membership, MembershipBiller::Here, $none)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertSame(MembershipBiller::ImportSource, $this->reread($membership)->billed_by);
        [, $as] = $this->signedIn(self::SWITCHES);
        $this->callOperation('GET', '/api/v1/billerSwitches?ready=maybe', headers: $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->callOperation('GET', '/api/v1/billerSwitches?cursor=notOurs', headers: $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->callOperation('GET', '/api/v1/billerSwitches?limit=1', headers: $as)->assertStatus(200)->assertHeader('Cache-Control', 'no-store');
    }

    /**
     * Every row of the list a caller is given, by the membership's id, read page after page.
     *
     * @param  string  $query  The query, with its `?`, or empty.
     * @param  ?array<string, string>  $headers  The caller; an admin who may switch when null.
     * @return array<string, array<string, mixed>>
     */
    private function listed(string $query, ?array $headers = null): array
    {
        if ($headers === null) {
            [, $headers] = $this->signedIn(self::SWITCHES);
        }
        $rows = [];
        $cursor = null;
        do {
            $glue = $query === '' ? '?' : '&';
            $page = $this->callOperation('GET', '/api/v1/billerSwitches'.$query.$glue.'limit=200'.($cursor === null ? '' : '&cursor='.urlencode($cursor)), headers: $headers)->assertStatus(200);
            foreach ((array) $page->json('items') as $item) {
                $this->assertIsArray($item);
                $rows[(string) $item['membership']['id']] = $item;
            }
            $cursor = $page->json('nextCursor');
        } while (is_string($cursor));

        return $rows;
    }

    /**
     * Of some memberships, those the list gives under a query, in its order.
     *
     * @param  string  $query  The query, with its `?`, or empty.
     * @param  list<string>  $ours  The memberships' ids.
     * @param  bool  $sorted  Whether to answer them sorted by id instead.
     * @return list<string>
     */
    private function ours(string $query, array $ours, bool $sorted = false): array
    {
        $found = array_values(array_filter(array_keys($this->listed($query)), static fn (string $id): bool => in_array($id, $ours, true)));
        if ($sorted) {
            $order = array_flip($ours);
            usort($found, static fn (string $one, string $other): int => $order[$one] <=> $order[$other]);
        }

        return $found;
    }
}
