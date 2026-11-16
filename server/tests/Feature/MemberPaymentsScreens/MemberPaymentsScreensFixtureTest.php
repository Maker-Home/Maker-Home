<?php

declare(strict_types=1);

namespace Tests\Feature\MemberPaymentsScreens;

use Database\Fixtures\MemberPaymentsScreensFixture;
use Tests\Feature\Recovery\RecoveryTestCase;

/**
 * What the browser specs of the Payments page, the checkout and the pay link stand on: a member who owes
 * one overdue invoice, and a pay link whose secret, exchanged through the API, reads the case of that
 * invoice and nothing else.
 */
final class MemberPaymentsScreensFixtureTest extends RecoveryTestCase
{
    /** A password long enough for any account. */
    private const string PASSWORD = 'aMemberPaymentsScreensPassword';

    public function test_its_member_owes_one_overdue_invoice_they_read_themselves(): void
    {
        $made = $this->app->make(MemberPaymentsScreensFixture::class)->member(self::PASSWORD);
        [, $asMember] = $this->signedIn(person: $made['person']);

        $this->callOperation('GET', '/api/v1/people/'.$made['person']->public_id.'/invoices', headers: $asMember)->assertStatus(200)
            ->assertJsonPath('items.0.id', $made['invoice']->public_id)->assertJsonPath('items.0.owed.amount', 2500)->assertJsonPath('items.0.overdue', true);
    }

    public function test_its_pay_link_exchanges_for_a_token_that_reads_the_case_of_that_invoice(): void
    {
        $made = $this->app->make(MemberPaymentsScreensFixture::class)->payLink(self::PASSWORD);
        $this->assertStringStartsWith('/pay?link=', $made['payLink']);
        $secret = rawurldecode(substr($made['payLink'], strlen('/pay?link=')));

        $exchanged = $this->callOperation('POST', '/api/v1/linkExchanges', ['secret' => $secret])->assertStatus(201)->assertJsonPath('type', 'payOverdue');
        $case = (string) $exchanged->json('recordId');

        $this->callOperation('GET', '/api/v1/recoveryCases/'.$case, headers: ['Authorization' => 'Bearer '.$exchanged->json('token')])->assertStatus(200)
            ->assertJsonPath('owed.amount', 2500)->assertJsonPath('lines.0.invoiceId', $made['invoice']->public_id);

        // The case would go on sending its messages to a later test's job: it is paid, as the link's page pays it, so nothing of it is due and its token stops.
        $this->ledgerRows->pay($made['invoice']);
        $this->callOperation('GET', '/api/v1/recoveryCases/'.$case, headers: ['Authorization' => 'Bearer '.$exchanged->json('token')])->assertStatus(401);
        [, $asMember] = $this->signedIn(person: $made['person']);
        $this->callOperation('GET', '/api/v1/recoveryCases/'.$case, headers: $asMember)->assertStatus(200)->assertJsonPath('owed.amount', 0)->assertJsonPath('standing', 'recovered');
    }
}
