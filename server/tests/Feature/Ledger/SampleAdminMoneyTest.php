<?php

declare(strict_types=1);

namespace Tests\Feature\Ledger;

use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\SignIn\SignInFactor;
use App\Models\Ledger\Invoice;
use Database\Fixtures\SampleAdminFixture;
use Illuminate\Support\Facades\DB;

/**
 * The sample admin, a system admin, creates and changes a plan and raises an invoice (docs/design.md
 * D295, MEM-3, PAY-16): the operations that need money at manage and the permission to raise an
 * invoice answer them as they answer the treasurer. The sample admin is made as the sample data makes
 * it, with an address of the test's own, so the run's one sample address is left to the tests of it.
 */
final class SampleAdminMoneyTest extends LedgerTestCase
{
    public function test_the_sample_admin_creates_and_changes_a_plan_and_raises_an_invoice(): void
    {
        $admin = $this->app->make(SampleAdminFixture::class)->signingInWith('sample-admin-'.$this->unknownId()->value.'@example.org');
        $made = $this->callers->signedIn($admin);
        $this->app->make(SignInSessionRepository::class)->verifyFactor($made['session'], SignInFactor::AuthenticatorCode);
        $as = $made['headers'];
        $name = 'Plan by the system admin '.$this->unknownId()->value;

        $plan = $this->callOperationFromRead('POST', '/api/v1/plans', [
            'name' => $name, 'price' => ['amount' => 2500, 'currency' => self::CURRENCY], 'term' => 'monthly', 'peopleCovered' => 1,
            'gracePeriodSeconds' => 1209600, 'needsApproval' => false, 'publicCanBuy' => true,
        ], $as)->assertStatus(201);
        $this->callOperationFromRead('PATCH', '/api/v1/plans/'.$plan->json('id'), ['price' => ['amount' => 3000, 'currency' => self::CURRENCY]], $as)
            ->assertStatus(200)->assertJsonPath('price.amount', 3000);
        $this->assertSame(1, DB::table('plans')->where('name', $name)->count());

        $payer = $this->people->person();
        $this->callOperationFromRead('POST', '/api/v1/invoices', ['personId' => $payer->public_id, 'lines' => [['type' => 'fee', 'words' => 'A fee', 'amount' => ['amount' => 900, 'currency' => self::CURRENCY]]], 'reason' => 'A fee.'], $as)
            ->assertStatus(201);
        $this->assertSame(1, $this->stored(Invoice::class)->where('payer_person_id', $payer->id)->count());
    }
}
