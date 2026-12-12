<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Support\Integrations\KeptCallCardCheck;

/**
 * A receiver that keeps a form whole and names the fields of it that hold its payment company's own ids
 * for a finished payment (docs/design.md PAY-1, R317, INT-9). Such an id is the company's own and may be
 * all digits, so the card check sets those fields apart, as it sets apart every id a company gave a
 * finished charge, refund, dispute or payout, and holds every other value of the form to the check, each
 * alone ({@see KeptCallCardCheck}). A receiver names a field here only once a webhook is shown to need it.
 */
interface ProviderIdFields
{
    /**
     * The names of the fields of a form kept whole that hold the payment company's own ids for a
     * finished payment, exactly as the form names them.
     *
     * @return list<string>
     */
    public function providerIdFields(): array;
}
