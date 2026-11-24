<?php

declare(strict_types=1);

namespace Tests\Feature\Ledger;

use App\Enums\Ledger\LedgerOutsideMethod;
use App\Models\Ledger\CreditPayoutOrder;
use App\Models\People\Person;
use App\Models\SignIn\Client;
use App\Models\SignIn\SignInSession;
use App\Services\Ledger\Ledger;
use App\Support\ActedBy;
use App\Support\System\SystemSettings;
use Database\Fixtures\LedgerFixture;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\SignInPages\SignInPagesTestCase;

/**
 * The server's reauthentication page for confirming another person's payout of credit (docs/design.md SEC-59,
 * SEC-10, R129, PRM-11): a signed-in member who holds no money permission asks for a reauthentication naming the
 * order, and the page names it by its id alone, with nothing of its payer, its amount or its method, as
 * it names an id that names no order.
 */
final class PayoutReauthenticationPageTest extends SignInPagesTestCase
{
    public function test_a_member_with_no_money_permission_reads_another_persons_payout_on_the_page_by_its_id_alone(): void
    {
        $this->settings->set(SystemSettings::ORGANIZATION_CURRENCY, 'USD');
        $signedIn = $this->browserSignedIn();
        $order = $this->orderFor($this->people->person(name: 'Sample Payer'), $this->people->person());
        $madeUp = 'Nev3rAsked00000000000a';

        $this->pageFor($signedIn, $order->public_id)->assertStatus(200)->assertSee($order->public_id)
            ->assertDontSee('Sample Payer')->assertDontSee('2.00')->assertDontSee('check');
        $this->pageFor($signedIn, $madeUp)->assertStatus(200)->assertSee($madeUp);
    }

    /**
     * An order to pay 2.00 of a payer's credit out by check.
     *
     * @param  Person  $payer  Whose credit.
     * @param  Person  $by  The admin who orders it.
     */
    private function orderFor(Person $payer, Person $by): CreditPayoutOrder
    {
        $rows = $this->app->make(LedgerFixture::class);
        $rows->pay($rows->invoice($payer, [1000]), 1500);
        $order = $this->app->make(Ledger::class)->orderPayout($payer, $rows->money(200), LedgerOutsideMethod::Check, null, ActedBy::person($by));
        $this->assertInstanceOf(CreditPayoutOrder::class, $order);

        return $order;
    }

    /**
     * The reauthentication page the browser is sent to for a reauthentication that confirms one payout order.
     *
     * @param  array{person: Person, session: SignInSession, client: Client, headers: array<string, string>}  $signedIn  The browser's person, with a client's token for its session.
     * @param  string  $orderId  The order's id, or one that names no order.
     * @return TestResponse<Response>
     */
    private function pageFor(array $signedIn, string $orderId): TestResponse
    {
        $asked = $this->callOperationFromRead('POST', '/api/v1/tokens/current/requestReauthentication', [
            'operationId' => 'confirmCreditPayout',
            'pathParameters' => ['creditPayoutOrderId' => $orderId],
            'returnAddress' => $signedIn['client']->redirect_uris[0],
            'state' => 'state-of-the-sample-client',
        ], $signedIn['headers'])->assertStatus(201);

        return $this->browse('GET', (string) parse_url((string) $asked->json('reauthenticationAddress'), PHP_URL_PATH));
    }
}
