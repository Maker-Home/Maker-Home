<?php

declare(strict_types=1);

namespace App\Http\Requests\People;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\OneLine;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of setting a person's legal name (MEM-1, MEM-13): the name as one line of
 * text, and why it changes, one line too, which is required once an ID check has accepted the name.
 */
#[Example(['legalName' => 'Samantha Q. Member', 'reason' => 'Name changed; ID checked at the front desk.'])]
#[Describes('The name as the person\'s government ID shows it, used on agreements, invoices and receipts. The display name changes with it while the two are the same.', field: 'legalName')]
#[Describes('Why the legal name changes, kept with the change in the person\'s history and given by no answer. Optional until an ID check has accepted the legal name (legalNameLocked on the person); then required to change it.', field: 'reason')]
final class SetPersonLegalNameRequest extends ApiRequest
{
    use PersonFields;

    /** The longest reason. */
    public const int REASON_MAX = 500;

    /**
     * The legal name, and the reason.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'legalName' => $this->nameRules('required'),
            'reason' => ['sometimes', 'nullable', 'string', 'min:1', 'max:'.self::REASON_MAX, OneLine::PATTERN],
        ];
    }

    /**
     * The legal name.
     */
    public function legalName(): string
    {
        return (string) $this->validated('legalName');
    }

    /**
     * Why it changes, its spaces at the ends removed; null where none was sent.
     */
    public function reason(): ?string
    {
        $reason = $this->validated('reason');

        return is_string($reason) ? trim($reason) : null;
    }
}
