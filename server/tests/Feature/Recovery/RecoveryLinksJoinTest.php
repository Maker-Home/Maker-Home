<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Contracts\SignIn\SinglePurposeLinkRepository;
use App\Enums\SignIn\SinglePurposeLinkType;
use App\Models\Recovery\RecoveryCase;
use App\Services\Contract\ContractFiles;
use App\Support\Refusal;

/**
 * Where recovery meets single-purpose links (docs/design.md PAY-24, SEC-32, R338): a case's pay link and
 * its token stop the moment the case no longer stands; and what the pay link's scope says it reads is
 * what the operations that take the scope read: its case and that case's invoices, and no charge.
 */
final class RecoveryLinksJoinTest extends RecoveryTestCase
{
    public function test_a_pay_link_s_token_is_refused_once_its_case_no_longer_stands(): void
    {
        $payer = $this->people->person();
        ['invoice' => $invoice, 'charge' => $charge] = $this->chargedInvoice($payer, 'neverWorks');
        $case = $this->openCase($invoice, $charge);
        $secret = $this->linkSecret($case);
        $token = $this->exchanged($secret);
        $this->callOperation('GET', '/api/v1/recoveryCases/'.$case->public_id, headers: $token)->assertStatus(200);

        $this->ledgerRows->pay($invoice);

        $this->callOperation('GET', '/api/v1/recoveryCases/'.$case->public_id, headers: $token)->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
        $this->callOperation('GET', '/api/v1/invoices/'.$invoice->public_id, headers: $token)->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
        $this->callOperation('POST', '/api/v1/linkSessions', ['secret' => $secret])->assertStatus(401)->assertJsonPath('error.code', 'linkRefused');
    }

    public function test_the_pay_link_s_words_say_what_the_operations_that_take_it_read(): void
    {
        $contract = ContractFiles::read(dirname(__DIR__, 4).'/api/openapi.json');
        $words = (string) ($contract['x-catalogues']['scopes']['payLink']['meaning'] ?? '');
        $taking = [];
        foreach ($contract['paths'] as $operations) {
            foreach ((array) $operations as $operation) {
                if (is_array($operation) && in_array('payLink', (array) ($operation['x-scopes'] ?? []), true)) {
                    $taking[] = (string) ($operation['operationId'] ?? '');
                }
            }
        }
        sort($taking);

        $this->assertSame(['endLinkSession', 'readInvoice', 'readRecoveryCase', 'startCheckout'], $taking, 'Beside ending its own session, the link reads its case and an invoice, and pays.');
        $this->assertStringContainsString('pays what is overdue on one case', $words);
        $this->assertStringContainsString('reads that case and its invoices', $words, 'Reading an invoice of its case, and the case itself.');
        $this->assertStringContainsString('no other invoice of its payer', $words);
        $this->assertStringNotContainsString('charge', $words, 'It reads no charge.');
    }

    /**
     * A case's pay link, issued as its messages issue it.
     *
     * @param  RecoveryCase  $case  The case.
     */
    private function linkSecret(RecoveryCase $case): string
    {
        $secret = $this->app->make(SinglePurposeLinkRepository::class)->issue(SinglePurposeLinkType::PayOverdue, $case->public_id);
        if ($secret instanceof Refusal) {
            $this->fail('The link was refused: '.$secret->devMessage);
        }

        return $secret;
    }

    /**
     * The headers of the token a link's secret is exchanged for, through the operation.
     *
     * @param  string  $secret  The secret.
     * @return array<string, string>
     */
    private function exchanged(string $secret): array
    {
        $response = $this->callOperation('POST', '/api/v1/linkSessions', ['secret' => $secret])->assertStatus(201);

        return ['Authorization' => 'Bearer '.$response->json('token')];
    }
}
