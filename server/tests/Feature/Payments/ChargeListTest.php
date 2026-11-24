<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Enums\Catalogue\Permission;
use App\Enums\Payments\PaymentsChargeState;
use App\Http\Requests\Payments\ListChargesRequest;
use App\Models\Payments\Charge;
use App\Support\Payments\PaymentsSettings;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;

/**
 * listCharges through the whole API layer (docs/design.md PAY-16, SEC-10, R129, R637): an admin lists the
 * charges the newest first, each as its read gives it, kept to some states and to those stuck or not; a
 * charge is stuck only once it is sent or pending past the setting's age since it was first sent, and not
 * at that age to the second; the list is refused to a member and to a caller who may not see every payer's
 * name, and an undeclared field or a state that is none is refused; and no answer may be stored.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class ChargeListTest extends PaymentsTestCase
{
    #[Group('slow')]
    public function test_an_admin_lists_charges_newest_first_by_state_and_a_charge_is_stuck_only_past_the_age(): void
    {
        $plugin = $this->fakePlugin();
        $taken = $this->people->person();
        $this->savedFake($taken, $plugin);
        $succeeded = $this->payments->charge($this->ledgerRows->invoice($taken, [1800]));
        $waiting = $this->people->person();
        $this->savedFake($waiting, $plugin, 'pending');
        $pending = $this->payments->charge($this->ledgerRows->invoice($waiting, [2400]));
        $this->work();
        $first = $this->stored(Charge::class)->whereKey($pending->id)->sole()->first_sent_at;
        $this->assertNotNull($first);
        [, $as] = $this->signedIn([Permission::MoneyChargeView, Permission::MoneyPaymentView, Permission::MoneyRefundOrderView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);

        $all = $this->ours($this->list('', $as)->assertHeader('Cache-Control', 'no-store'), [$succeeded, $pending]);
        $this->assertSame([$pending->public_id, $succeeded->public_id], array_column($all, 'id'), 'The newest first.');
        $this->assertSame(['pending', 'succeeded'], array_column($all, 'state'));
        $this->assertSame([false, false], array_column($all, 'stuck'));
        $this->assertSame(['amount' => 2400, 'currency' => self::CURRENCY], ApiTestCase::withoutTags($all[0]['amount']));
        $this->assertSame($waiting->public_id, $all[0]['payer']['id']);
        $this->assertSame([$succeeded->public_id], array_column($this->ours($this->list('?state=succeeded', $as), [$succeeded, $pending]), 'id'));
        $this->assertSame([$pending->public_id, $succeeded->public_id], array_column($this->ours($this->list('?state=sending,pending,succeeded', $as), [$succeeded, $pending]), 'id'));

        $this->travelTo($first->addSeconds(PaymentsSettings::DEFAULT_STUCK_AFTER_SECONDS));
        [, $as] = $this->signedIn([Permission::MoneyChargeView, Permission::MoneyPaymentView, Permission::MoneyRefundOrderView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $this->assertSame([], $this->ours($this->list('?stuck=true', $as), [$succeeded, $pending]), 'Not stuck at the age, to the second.');
        $this->assertSame([false], array_column($this->ours($this->list('?state=pending', $as), [$pending]), 'stuck'));

        $this->travelTo($first->addSeconds(PaymentsSettings::DEFAULT_STUCK_AFTER_SECONDS + 1));
        [, $as] = $this->signedIn([Permission::MoneyChargeView, Permission::MoneyPaymentView, Permission::MoneyRefundOrderView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $stuck = $this->ours($this->list('?stuck=true', $as), [$succeeded, $pending]);
        $this->assertSame([$pending->public_id], array_column($stuck, 'id'));
        $this->assertTrue($stuck[0]['stuck']);
        $this->assertSame([$succeeded->public_id], array_column($this->ours($this->list('?stuck=false', $as), [$succeeded, $pending]), 'id'));
        $this->assertSame([], $this->ours($this->list('?stuck=true&state=succeeded', $as), [$succeeded, $pending]));
        $this->callOperation('GET', '/api/v1/charges/'.$pending->public_id, headers: $as)->assertStatus(200)->assertJsonPath('stuck', true);
        $this->assertSame(PaymentsChargeState::Pending, $this->stored(Charge::class)->whereKey($pending->id)->sole()->state, 'A list moves nothing.');
    }

    public function test_a_member_a_caller_who_may_not_see_every_payer_and_input_the_list_does_not_take_are_refused(): void
    {
        [, $member] = $this->signedIn();
        [, $noNames] = $this->signedIn([Permission::MoneyChargeView, Permission::MoneyPaymentView, Permission::MoneyRefundOrderView]);
        [, $as] = $this->signedIn([Permission::MoneyChargeView, Permission::MoneyPaymentView, Permission::MoneyRefundOrderView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);

        $this->list('', $member)->assertStatus(403)->assertJsonPath('error.permission', 'money.payment.list');
        $this->list('', $noNames)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->list('?undeclared=1', $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->list('?state=pending,taken', $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->list('?stuck=1', $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
    }

    /**
     * One page of the charges, as large as a page may be.
     *
     * @param  string  $query  The filters, from `?`; empty for none.
     * @param  array<string, string>  $headers  Who calls.
     * @return TestResponse<Response>
     */
    private function list(string $query, array $headers): TestResponse
    {
        $response = $this->callOperation('GET', '/api/v1/charges'.($query === '' ? '?' : $query.'&').'limit=200', headers: $headers);
        $this->app->forgetInstance(ListChargesRequest::class);

        return $response;
    }

    /**
     * The items of a list that are among some charges, in the list's order.
     *
     * @param  TestResponse<Response>  $response  The list's answer.
     * @param  list<Charge>  $charges  The charges this test made.
     * @return list<array<string, mixed>>
     */
    private function ours(TestResponse $response, array $charges): array
    {
        $ids = array_map(static fn (Charge $charge): string => $charge->public_id, $charges);
        $items = (array) $response->assertStatus(200)->json('items');

        return array_values(array_filter($items, static fn (mixed $item): bool => is_array($item) && in_array($item['id'] ?? null, $ids, true)));
    }
}
