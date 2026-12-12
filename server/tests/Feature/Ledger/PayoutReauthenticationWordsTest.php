<?php

declare(strict_types=1);

namespace Tests\Feature\Ledger;

use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\Catalogue\Permission;
use App\Enums\Ledger\LedgerExternalMethod;
use App\Enums\SignIn\SignInFactor;
use App\Models\Ledger\CreditPayoutOrder;
use App\Models\People\Person;
use App\Models\SignIn\Client;
use App\Models\SignIn\Reauthentication;
use App\Models\SignIn\SignInSession;
use App\Services\SignInPages\ReauthenticationWords;
use App\Support\ActedBy;
use App\Support\Api\Caller;

/**
 * The words the reauthentication's page gives a payout order (docs/design.md SEC-59, SEC-10, R129, PRM-11): a
 * describer is handed the person the reauthentication is for, and the ledger's gives the amount, the payer and the
 * method only to a person who may confirm that order and may see the payer's name and money; to anyone
 * else the order is named by its id, exactly as an id that names no order is.
 */
final class PayoutReauthenticationWordsTest extends LedgerTestCase
{
    public function test_a_describer_is_handed_the_person_the_reauthentication_is_for_on_the_session_that_asked(): void
    {
        $made = $this->callers->signedIn();
        $order = $this->orderFor($this->people->person(), $made['person']);
        $reauthentication = $this->reauthenticationFor($made, $order->public_id);
        $words = $this->app->build(ReauthenticationWords::class);
        $handed = [];
        $words->describe('creditPayoutOrderId', static function (string $id, Caller $caller) use (&$handed): string {
            $handed[] = [$id, $caller->personId?->value, $caller->signInSessionId?->value];

            return 'Described';
        });

        $this->assertSame(['Described'], $words->records($reauthentication));

        $session = $this->stored(SignInSession::class)->whereKey($reauthentication->sign_in_session_id)->sole();
        $this->assertSame([[$order->public_id, $made['person']->public_id, $session->public_id]], $handed);
    }

    public function test_a_member_with_no_money_permission_is_shown_another_persons_payout_by_its_id_as_for_a_made_up_one(): void
    {
        $made = $this->callers->signedIn();
        $order = $this->orderFor($this->people->person(name: 'Sample Payer'), $this->people->person());
        $madeUp = $this->unknownId()->value;
        $words = $this->app->make(ReauthenticationWords::class);

        $this->assertSame([$order->public_id], $words->records($this->reauthenticationFor($made, $order->public_id)));
        $this->assertSame([$madeUp], $words->records($this->reauthenticationFor($made, $madeUp)));
    }

    public function test_an_admin_who_may_pay_out_and_see_every_payers_money_and_no_person_is_shown_the_order_described(): void
    {
        $made = $this->callers->signedIn();
        $this->app->make(SignInSessionRepository::class)->verifyFactor($made['session'], SignInFactor::AuthenticatorCode);
        $this->grantPermissionsTo($made['person'], [Permission::MoneyCreditPayoutOrderCreate, Permission::MoneyCreditPayoutOrderConfirm, Permission::MoneyCreditPayoutOrderView, Permission::MoneyPaymentReleaseCredit, Permission::MoneyAccountView]);
        $order = $this->orderFor($this->people->person(name: 'Sample Payer'), $made['person']);

        $this->assertSame(['A payout of $2.00 to Sample Payer by check'], $this->app->make(ReauthenticationWords::class)->records($this->reauthenticationFor($made, $order->public_id)), 'The payer is named, as every answer of the order names them.');
    }

    public function test_an_admin_who_may_pay_out_and_see_the_payers_name_and_money_is_shown_the_amount_the_payer_and_the_method(): void
    {
        $made = $this->callers->signedIn();
        $this->app->make(SignInSessionRepository::class)->verifyFactor($made['session'], SignInFactor::AuthenticatorCode);
        $this->grantPermissionsTo($made['person'], [Permission::MoneyCreditPayoutOrderCreate, Permission::MoneyCreditPayoutOrderConfirm, Permission::MoneyCreditPayoutOrderView, Permission::MoneyPaymentReleaseCredit, Permission::MoneyAccountView, Permission::MembersPersonView]);
        $order = $this->orderFor($this->people->person(name: 'Sample Payer'), $made['person']);

        $this->assertSame(['A payout of $2.00 to Sample Payer by check'], $this->app->make(ReauthenticationWords::class)->records($this->reauthenticationFor($made, $order->public_id)));
    }

    /**
     * An order to pay 2.00 of a payer's credit out by check.
     *
     * @param  Person  $payer  Whose credit.
     * @param  Person  $by  The admin who orders it.
     */
    private function orderFor(Person $payer, Person $by): CreditPayoutOrder
    {
        $this->ledgerRows->pay($this->ledgerRows->invoice($payer, [1000]), 1500);
        $order = $this->ledger()->orderPayout($payer, $this->ledgerRows->money(200), LedgerExternalMethod::Check, null, ActedBy::person($by));
        $this->assertInstanceOf(CreditPayoutOrder::class, $order);

        return $order;
    }

    /**
     * The reauthentication a signed-in person asks for, to confirm one payout order.
     *
     * @param  array{person: Person, session: SignInSession, client: Client, secret: string, token: string, refreshToken: string, headers: array<string, string>}  $made  The person signed in.
     * @param  string  $orderId  The order's id, or one that names no order.
     */
    private function reauthenticationFor(array $made, string $orderId): Reauthentication
    {
        $asked = $this->callOperationFromRead('POST', '/api/v1/tokens/current/requestReauthentication', [
            'operationId' => 'confirmCreditPayout',
            'pathParameters' => ['creditPayoutOrderId' => $orderId],
            'redirectUri' => $made['client']->redirect_uris[0],
            'state' => 'state-of-the-sample-client',
        ], $made['headers'])->assertStatus(201);

        return $this->stored(Reauthentication::class)->where('public_id', $asked->json('id'))->sole();
    }
}
