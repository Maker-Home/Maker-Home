<?php

declare(strict_types=1);

namespace Tests\Feature\Ledger;

use App\Enums\Catalogue\Permission;
use App\Services\Lists\DayRanges;
use Carbon\CarbonImmutable;
use Tests\Support\Lists\OrganizationDays;

/**
 * listInvoices and readInvoiceNeighbors take a preset of days in place of the two moments of when an
 * invoice was raised (docs/design.md ADM-1, API-5): it lists what its two moments list, resolved where
 * the organization is when the list is read, and it is refused beside a moment and where it is no preset.
 */
final class InvoiceDatePresetTest extends LedgerTestCase
{
    /** What the list's callers hold. */
    private const array LISTS = [Permission::MoneyInvoiceView, Permission::MoneyAccountView, Permission::MembersPersonView];

    public function test_a_preset_lists_what_its_two_moments_list_and_steps_through_the_same_invoices(): void
    {
        $now = CarbonImmutable::now();
        $payer = $this->people->person();
        $this->travelTo($now->subDays(3));
        $this->ledgerRows->invoice($payer, [500]);
        $this->travelTo($now);
        $first = $this->ledgerRows->invoice($payer, [700]);
        $this->ledgerRows->invoice($payer, [900]);
        [, $as] = $this->signedIn(self::LISTS);
        $days = $this->app->make(OrganizationDays::class);
        $query = 'personId='.$payer->public_id;
        $ids = fn (string $filter): array => array_column((array) $this->callOperation('GET', "/api/v1/invoices?{$query}&{$filter}", headers: $as)->assertStatus(200)->json('items'), 'id');

        $today = $ids('raisedPreset=today');
        $this->assertCount(2, $today);
        $this->assertSame($ids($days->moments('raisedFrom', 'raisedBefore', 0, 0)), $today);
        $this->assertCount(3, $ids('raisedPreset=last7Days'));
        $this->assertSame($ids($days->moments('raisedFrom', 'raisedBefore', -6, 0)), $ids('raisedPreset=last7Days'));
        $placed = $this->callOperation('GET', "/api/v1/invoices/{$first->public_id}/neighbors?{$query}&raisedPreset=today", headers: $as)->assertStatus(200);
        $bounded = $this->callOperation('GET', "/api/v1/invoices/{$first->public_id}/neighbors?{$query}&".$days->moments('raisedFrom', 'raisedBefore', 0, 0), headers: $as)->assertStatus(200);
        $this->assertSame($bounded->json(), $placed->json());
        $this->assertSame(2, $placed->json('totalSize'));
    }

    public function test_a_counted_preset_of_weeks_lists_the_invoices_raised_in_its_days(): void
    {
        $now = CarbonImmutable::now();
        $payer = $this->people->person();
        $this->travelTo($now->subDays(14));
        $this->ledgerRows->invoice($payer, [500]);
        $this->travelTo($now->subDays(13));
        $inside = $this->ledgerRows->invoice($payer, [700]);
        $this->travelTo($now);
        [, $as] = $this->signedIn(self::LISTS);
        $days = $this->app->make(OrganizationDays::class);
        $ids = fn (string $filter): array => array_column((array) $this->callOperation('GET', "/api/v1/invoices?personId={$payer->public_id}&{$filter}", headers: $as)->assertStatus(200)->json('items'), 'id');

        $this->assertSame([$inside->public_id], $ids('raisedPreset=last2Weeks'));
        $this->assertSame($ids($days->moments('raisedFrom', 'raisedBefore', -13, 0)), $ids('raisedPreset=last2Weeks'));
    }

    public function test_a_preset_beside_a_moment_and_one_that_is_no_preset_are_refused_on_the_preset(): void
    {
        [, $as] = $this->signedIn(self::LISTS);
        $from = urlencode($this->app->make(OrganizationDays::class)->startOf());

        $this->callOperation('GET', '/api/v1/invoices?raisedPreset=thisMonth&raisedFrom='.$from, headers: $as)
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonPath('error.fields.raisedPreset', DayRanges::BOTH);
        $this->callOperation('GET', '/api/v1/invoices?raisedPreset=thisDay', headers: $as)
            ->assertStatus(400)->assertJsonPath('error.fields.raisedPreset', DayRanges::UNKNOWN);
    }
}
