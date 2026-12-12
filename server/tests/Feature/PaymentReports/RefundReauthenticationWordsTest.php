<?php

declare(strict_types=1);

namespace Tests\Feature\PaymentReports;

use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\Catalogue\Permission;
use App\Enums\SignIn\SignInFactor;
use App\Models\PaymentReports\RefundOrder;
use App\Models\People\Person;
use App\Models\SignIn\Client;
use App\Models\SignIn\Reauthentication;
use App\Models\SignIn\SignInSession;
use App\Services\SignInPages\ReauthenticationWords;

/**
 * The words the reauthentication's page gives an order to give money back (docs/design.md SEC-59, SEC-10,
 * R129): the amount and the person, read from the order as stored, for an admin who may refund it and see
 * the payer's name and money, and the order's id alone for anyone else, as for an id that names nothing.
 */
final class RefundReauthenticationWordsTest extends PaymentReportsTestCase
{
    public function test_an_admin_who_may_refund_and_see_the_payer_is_shown_the_amount_and_the_person(): void
    {
        $made = $this->callers->signedIn();
        $this->app->make(SignInSessionRepository::class)->verifyFactor($made['session'], SignInFactor::AuthenticatorCode);
        $this->grantPermissionsTo($made['person'], [Permission::MoneyRefundOrderCreate, Permission::MoneyPaymentEdit, Permission::MoneyRefundCreate, Permission::MoneyRefundOrderConfirm, Permission::MoneyRefundOrderSettle, Permission::MoneyAccountView, Permission::MembersPersonView, Permission::MembersPersonPhotoView]);
        $order = $this->order();

        $this->assertSame(['A refund of $7.50 to Refund Payer'], $this->app->make(ReauthenticationWords::class)->records($this->reauthenticationFor($made, $order->public_id)));
    }

    public function test_one_who_may_not_refund_is_shown_the_order_by_its_id_as_for_a_made_up_one(): void
    {
        $order = $this->order();
        $madeUp = $this->unknownId()->value;
        foreach ([[Permission::MoneyAccountView, Permission::MembersPersonView, Permission::MembersPersonPhotoView], []] as $held) {
            $made = $this->callers->signedIn();
            if ($held !== []) {
                $this->app->make(SignInSessionRepository::class)->verifyFactor($made['session'], SignInFactor::AuthenticatorCode);
                $this->grantPermissionsTo($made['person'], $held);
            }
            $words = $this->app->make(ReauthenticationWords::class);

            $this->assertSame([$order->public_id], $words->records($this->reauthenticationFor($made, $order->public_id)));
            $this->assertSame([$madeUp], $words->records($this->reauthenticationFor($made, $madeUp)));
        }
    }

    public function test_one_who_may_refund_and_see_every_payers_money_and_no_person_is_shown_the_order_described(): void
    {
        $order = $this->order();
        $made = $this->callers->signedIn();
        $this->app->make(SignInSessionRepository::class)->verifyFactor($made['session'], SignInFactor::AuthenticatorCode);
        $this->grantPermissionsTo($made['person'], [Permission::MoneyRefundOrderCreate, Permission::MoneyPaymentEdit, Permission::MoneyRefundCreate, Permission::MoneyRefundOrderConfirm, Permission::MoneyRefundOrderSettle, Permission::MoneyAccountView]);

        $this->assertSame(['A refund of $7.50 to Refund Payer'], $this->app->make(ReauthenticationWords::class)->records($this->reauthenticationFor($made, $order->public_id)), 'The payer is named, as every answer of the order names them.');
    }

    /**
     * An order to give 7.50 back of a payment.
     */
    private function order(): RefundOrder
    {
        return $this->ordered($this->paid([1800])['payment'], 750);
    }

    /**
     * The reauthentication a signed-in person asks for, to confirm one refund order.
     *
     * @param  array{person: Person, session: SignInSession, client: Client, secret: string, token: string, refreshToken: string, headers: array<string, string>}  $made  The person signed in.
     * @param  string  $orderId  The order's id, or one that names no order.
     */
    private function reauthenticationFor(array $made, string $orderId): Reauthentication
    {
        $asked = $this->callOperationFromRead('POST', '/api/v1/tokens/current/requestReauthentication', [
            'operationId' => 'confirmRefundOrder',
            'pathParameters' => ['refundOrderId' => $orderId],
            'returnAddress' => $made['client']->redirect_uris[0],
            'state' => 'state-of-the-sample-client',
        ], $made['headers'])->assertStatus(201);

        return $this->stored(Reauthentication::class)->where('public_id', $asked->json('id'))->sole();
    }
}
