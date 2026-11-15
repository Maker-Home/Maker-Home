<?php

declare(strict_types=1);

namespace App\Http\Requests\PaymentReports;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Ledger\LedgerFields;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of noting a dispute (docs/design.md PAY-11): what the admin writes.
 */
#[Describes('The note: what was sent to the payment company, or what the payer said.', field: 'words')]
#[Example(['words' => 'Sent the class sign-in sheet to the payment company.'])]
final class AddDisputeNoteRequest extends ApiRequest
{
    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'words' => ['required', 'string', 'min:1', 'max:'.LedgerFields::MOST_WORDS],
        ];
    }

    /**
     * The note.
     */
    public function words(): string
    {
        return (string) $this->validated('words');
    }
}
