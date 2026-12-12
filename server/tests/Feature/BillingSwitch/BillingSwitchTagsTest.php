<?php

declare(strict_types=1);

namespace Tests\Feature\BillingSwitch;

use App\Enums\Catalogue\Permission;
use App\Models\Items\RecurringItem;
use App\Models\Memberships\Membership;
use App\Support\Memberships\MembershipDetails;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Billing\MembershipTermDays;
use Tests\Support\Api\GuardedWrites;

/**
 * The writes of the billing switch take the tag of the record they were drawn from (docs/design.md API-26,
 * MIG-14, MIG-28): switching a membership takes its row's in the list of the move off the import source, as the
 * Billing switch page shows it, and switching storage takes the holding's. Each is refused from a tag a change
 * meanwhile moved past, with nothing written and no audit entry, and taken from the current one, answering its
 * record with the tag a client now finds. Whether a row is ready to switch, why not, and whether its payer has a
 * card saved are worked out at each read from other records, and leave its tag as it is.
 */
final class BillingSwitchTagsTest extends StorageSwitchTestCase
{
    use GuardedWrites;

    public function test_each_write_is_refused_from_a_stale_tag_and_taken_from_the_current_one(): void
    {
        $today = $this->billingToday();
        [, $as] = $this->signedIn([...self::SWITCHES, Permission::MembersRecurringItemView, Permission::MembersMembershipView]);
        $writes = [
            'switchMembershipBiller' => function () use ($today): array {
                $membership = $this->fromSource($this->payer(), MembershipTermDays::after($today, -26), MembershipTermDays::after($today, 4));
                $uri = '/api/v1/memberships/'.$membership->public_id.'/switchBiller';

                return [
                    'method' => 'POST',
                    'uri' => $uri,
                    'body' => ['billedBy' => 'here'],
                    'send' => fn (array $headers): TestResponse => $this->callOperation('POST', $uri, ['billedBy' => 'here'], ['Idempotency-Key' => 'switch-'.$this->ids->next()->value, ...$headers]),
                    'meanwhile' => function () use ($membership): void {
                        $this->asImport(fn (): bool => DB::transaction(function () use ($membership): bool {
                            $stored = $this->reread($membership);
                            $stored->biller_reason = 'Asked at the desk '.bin2hex(random_bytes(3));

                            return $stored->save();
                        }));
                    },
                    'stored' => fn (): array => $this->reread($membership)->getAttributes(),
                ];
            },
            'switchRecurringItemBiller' => function () use ($today): array {
                $tote = $this->broughtTote($this->payer(), MembershipDetails::addDays($today, 4));
                $uri = '/api/v1/recurringItems/'.$tote->public_id.'/switchBiller';
                $body = ['billedBy' => 'here', 'paidThrough' => MembershipDetails::addDays($today, 4)];

                return [
                    'method' => 'POST',
                    'uri' => $uri,
                    'body' => $body,
                    'send' => fn (array $headers): TestResponse => $this->callOperation('POST', $uri, $body, ['Idempotency-Key' => 'storage-'.$this->ids->next()->value, ...$headers]),
                    'meanwhile' => function () use ($tote): void {
                        $this->asImport(fn (): bool => DB::transaction(function () use ($tote): bool {
                            $stored = $this->rereadHolding($tote);
                            $stored->updated_at = CarbonImmutable::parse((string) $stored->updated_at)->addMinute();

                            return $stored->save();
                        }));
                    },
                    'stored' => fn (): array => $this->stored(RecurringItem::class)->whereKey($tote->id)->sole()->getAttributes(),
                ];
            },
        ];

        $this->assertStaleRefusedAndCurrentTakenAsSent($writes, $as);
    }

    public function test_a_card_saved_by_the_payer_makes_the_row_ready_and_leaves_its_tag(): void
    {
        $today = $this->billingToday();
        $payer = $this->payer(null);
        $membership = $this->fromSource($payer, MembershipTermDays::after($today, -26), MembershipTermDays::after($today, 4));
        [, $as] = $this->signedIn(self::SWITCHES);
        $before = $this->rowOf($membership, $as);

        $this->savedFake($payer, $this->plugin, 'succeeded');
        $after = $this->rowOf($membership, $as);

        $this->assertSame([false, false, ['noSavedMethod']], [$before['savedMethod'] ?? null, $before['ready'] ?? null, array_column((array) ($before['notReadyReasons'] ?? []), 'code')]);
        $this->assertSame([true, true, []], [$after['savedMethod'] ?? null, $after['ready'] ?? null, $after['notReadyReasons'] ?? null]);
        $this->assertSame($before['etag'] ?? null, $after['etag'] ?? 'none', 'The row\'s tag holds still.');
    }

    /**
     * A membership's row in the list of the move, as the caller is given it, from whichever page it is on.
     *
     * @param  Membership  $membership  The membership.
     * @param  array<string, string>  $as  Who reads.
     * @return array<string, mixed> The row; empty where the list gives none.
     */
    private function rowOf(Membership $membership, array $as): array
    {
        $cursor = null;
        do {
            $page = $this->callOperation('GET', '/api/v1/billerSwitches?limit=200'.($cursor === null ? '' : '&cursor='.rawurlencode($cursor)), headers: $as)->assertStatus(200);
            foreach ((array) $page->json('items') as $row) {
                if (is_array($row) && ($row['membership']['id'] ?? null) === $membership->public_id) {
                    return $row;
                }
            }
            $cursor = $page->json('nextCursor');
        } while (is_string($cursor));

        return [];
    }
}
