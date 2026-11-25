<?php

declare(strict_types=1);

namespace Tests\Support\Items;

use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The amount a call that charges sends, `expectedTotal`, as a client gets it: from the read or the preview
 * that gives its caller that amount first.
 */
trait ShownTotals
{
    /**
     * A take's body as a client sends it: the price and any amount chosen, with what is due that the preview of the
     * same take gives the same caller now, its credit taken off,, or an amount of 0 where the preview refuses.
     *
     * @param  string  $personId  The public id of the person who would hold it.
     * @param  array<string, mixed>  $body  The price, and any amount chosen.
     * @param  array<string, string>  $headers  The caller's headers.
     * @return array<string, mixed>
     */
    protected function shownTake(string $personId, array $body, array $headers): array
    {
        unset($headers['Idempotency-Key']);
        $total = $this->callOperation('POST', '/api/v1/people/'.$personId.'/recurringItems/previewTake', $body, $headers)->json('amountDue');

        return [...$body, 'expectedTotal' => is_array($total) ? $total : ['amount' => 0, 'currency' => 'USD']];
    }

    /**
     * An assignment's body as a client sends it: the person, the price, whether it is without charge and any
     * reason, with what is due that the preview of the same assignment gives the same caller now, or an
     * amount of 0 where the preview refuses.
     *
     * @param  array<string, mixed>  $body  The person, the price, and whether it is without charge, with why.
     * @param  array<string, string>  $headers  The caller's headers.
     * @return array<string, mixed>
     */
    protected function shownAssignment(array $body, array $headers): array
    {
        unset($headers['Idempotency-Key']);
        $total = $this->callOperation('POST', '/api/v1/recurringItems/preview', array_diff_key($body, ['reason' => true]), $headers)->json('amountDue');

        return [...$body, 'expectedTotal' => is_array($total) ? $total : ['amount' => 0, 'currency' => 'USD']];
    }

    /**
     * A renewal's body as a client sends it: the total the holding's read gives the same caller now as
     * `yours.renewal`, or an amount of 0 where it gives none.
     *
     * @param  string  $recurringItemId  The holding's public id.
     * @param  array<string, string>  $headers  The caller's headers.
     * @return array{expectedTotal: array<array-key, mixed>}
     */
    protected function shownRenewal(string $recurringItemId, array $headers): array
    {
        unset($headers['Idempotency-Key']);
        $total = $this->callOperation('GET', '/api/v1/recurringItems/'.$recurringItemId, headers: $headers)->json('yours.renewal.amountDue');

        return ['expectedTotal' => is_array($total) ? $total : ['amount' => 0, 'currency' => 'USD']];
    }

    /**
     * Call an operation.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  ?array<string, mixed>  $body  The JSON body; null sends none.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    abstract protected function callOperation(string $method, string $uri, ?array $body = null, array $headers = []): TestResponse;
}
