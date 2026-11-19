<?php

declare(strict_types=1);

namespace App\Http\Requests\People;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;

/**
 * The input of setting a person's legal name (docs/design.md MEM-1, MEM-13): the name as one line of text.
 */
#[Describes('The name as the person\'s government ID shows it, used on agreements, invoices and receipts. The display name changes with it while the two are the same.', field: 'legalName')]
final class SetPersonLegalNameRequest extends ApiRequest
{
    use PersonFields;

    /**
     * The legal name.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return ['legalName' => $this->nameRules('required')];
    }

    /**
     * The legal name.
     */
    public function legalName(): string
    {
        return (string) $this->validated('legalName');
    }
}
