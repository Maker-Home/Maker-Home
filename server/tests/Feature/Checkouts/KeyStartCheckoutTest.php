<?php

declare(strict_types=1);

namespace Tests\Feature\Checkouts;

use App\Console\Commands\Test\FrontendCredentials;
use App\Enums\Catalogue\Permission;
use App\Models\Payments\Charge;
use App\Services\Audit\MigrationWindow;
use App\Services\IntegrationKeys\KeyColumns;
use App\Support\IntegrationKeys\MadeKey;
use Database\Fixtures\FrontendFixture;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use Tests\Support\IntegrationKeys\KeyColumnChecks;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * An integration key starts a checkout of an invoice (docs/design.md PAY-2, PAY-24, API-22, AUD-1): a key
 * given the permission starts a checkout of any invoice as an admin does, and the checkout names the key and
 * no person as who started it, with the key as its audit entry's actor; once the payer's entry completes it,
 * the charge it orders names the key too. A repeat under the same key begins one checkout. A key without the
 * permission is refused. A person's checkout is unchanged and names the person, and so does one by a personal
 * token and one by the frontend's key beside a person's token. Until the migration that keeps the key has
 * run, a key is refused and a person's checkout is begun. Money moves, so each protection has its test.
 */
final class KeyStartCheckoutTest extends CheckoutsTestCase
{
    /** What a key holds to pay any invoice for its payer. */
    private const array PAYS = [Permission::MoneyInvoicePay, Permission::MoneyCheckoutCreate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView];

    public function test_a_key_starts_a_checkout_once_and_the_checkout_and_its_charge_name_the_key(): void
    {
        $this->freezeTime();
        $plugin = $this->fakePlugin();
        $payer = $this->people->person();
        $invoice = $this->ledgerRows->invoice($payer, [800]);
        $made = KeysAlone::make($this->app, $this->people, self::PAYS);
        $headers = KeysAlone::headers($made);

        $first = $this->start($invoice, $plugin, $headers)->assertStatus(201)->assertHeader('Cache-Control', 'no-store')->assertJsonPath('checkout.state', 'open');
        $second = $this->start($invoice, $plugin, $headers)->assertStatus(201);

        $id = (string) $first->json('checkout.id');
        $this->assertSame($id, $second->json('checkout.id'), 'The repeat answers the first.');
        $checkout = $this->checkoutOf($id);
        $this->assertSame([null, $made->key->id], [$checkout->started_by_person_id, $checkout->started_by_integration_key_id]);
        $this->assertActorIsTheKey($id, $made);
        KeyColumnChecks::assertHeld($this, $this->app, 'checkouts', $checkout->id, 'started', $payer->id);

        $this->complete($id, (string) $first->json('secret'))->assertStatus(202);

        $charge = $this->stored(Charge::class)->where('person_id', $payer->id)->sole();
        $this->assertSame($checkout->charge_reference, $charge->public_id);
        $this->assertSame([null, $made->key->id], [$charge->ordered_by_person_id, $charge->ordered_by_integration_key_id], 'The charge names the key that started its checkout.');
        KeyColumnChecks::assertHeld($this, $this->app, 'charges', $charge->id, 'ordered', $payer->id);
    }

    public function test_a_key_without_the_permission_is_refused_and_a_persons_checkout_names_the_person(): void
    {
        $this->freezeTime();
        $plugin = $this->fakePlugin();
        $payer = $this->people->person();
        $invoice = $this->ledgerRows->invoice($payer, [800]);
        $unable = KeysAlone::make($this->app, $this->people, [Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        [$admin, $as] = $this->signedIn(self::PAYS);

        $this->start($invoice, $plugin, KeysAlone::headers($unable))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertSame(0, DB::table('checkouts')->where('person_id', $payer->id)->count(), 'Nothing is begun.');
        $id = (string) $this->start($invoice, $plugin, $as)->assertStatus(201)->json('checkout.id');

        $checkout = $this->checkoutOf($id);
        $this->assertSame([$admin->id, null], [$checkout->started_by_person_id, $checkout->started_by_integration_key_id]);
    }

    public function test_a_personal_token_and_the_frontends_key_beside_a_persons_token_each_record_the_person(): void
    {
        $this->freezeTime();
        $plugin = $this->fakePlugin();
        [$payer] = $this->signedIn();
        $token = $this->callers->withPersonalToken($payer)['headers'];
        $own = $this->ledgerRows->invoice($payer, [800]);
        $other = $this->ledgerRows->invoice($this->people->person(), [900]);
        $given = FrontendCredentials::fresh();
        $this->app->make(FrontendFixture::class)->registered($given->clientId, $given->clientSecret, $given->frontendKey, 'https://frontend-'.bin2hex(random_bytes(4)).'.example.org/signIn/return');
        [$admin, $as] = $this->signedIn(self::PAYS);

        $byToken = (string) $this->start($own, $plugin, $token)->assertStatus(201)->json('checkout.id');
        $byBeside = (string) $this->start($other, $plugin, [...$as, 'MH-Integration-Key' => $given->frontendKey])->assertStatus(201)->json('checkout.id');

        $this->assertSame([$payer->id, null], $this->starters($byToken), 'A personal token pays its person\'s own as that person.');
        $this->assertSame([$admin->id, null], $this->starters($byBeside));
    }

    public function test_while_the_column_is_pending_a_key_is_refused_and_a_persons_checkout_is_begun(): void
    {
        $this->freezeTime();
        $plugin = $this->fakePlugin();
        $invoice = $this->ledgerRows->invoice($this->people->person(), [800]);
        $made = KeysAlone::make($this->app, $this->people, self::PAYS);
        [$admin, $as] = $this->signedIn(self::PAYS);
        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('ALTER TABLE checkouts DROP COLUMN started_by_integration_key_id');
            });
            $this->app->instance(KeyColumns::class, new KeyColumns($this->app->make(ConnectionResolverInterface::class)));

            $this->start($invoice, $plugin, KeysAlone::headers($made))->assertStatus(503)->assertJsonPath('error.code', 'unavailable')
                ->assertJsonPath('error.message', "You can't start checkouts with an integration key until the update finishes.");
            $id = (string) $this->start($invoice, $plugin, $as)->assertStatus(201)->json('checkout.id');

            $this->assertSame(1, DB::table('checkouts')->where('person_id', $invoice->presentPayerKey())->count(), 'Only the person\'s checkout is begun.');
            $this->assertSame($admin->id, $this->checkoutOf($id)->started_by_person_id);
        } finally {
            DB::rollBack();
            $this->app->forgetInstance(KeyColumns::class);
        }
    }

    /**
     * Who a checkout records as having started it: the person and the key.
     *
     * @param  string  $id  The checkout's id.
     * @return array{0: ?int, 1: ?int}
     */
    private function starters(string $id): array
    {
        $checkout = $this->checkoutOf($id);

        return [$checkout->started_by_person_id, $checkout->started_by_integration_key_id];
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
