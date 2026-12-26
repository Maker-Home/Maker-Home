<?php

declare(strict_types=1);

namespace App\Http\Requests\AccountingPostings;

use App\Contracts\Capabilities\SettingChoice;
use App\Enums\Accounting\AccountingPayeeType;
use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\NotARecord;
use Illuminate\Validation\Rule;

/**
 * The input of naming a person's customer or vendor in the books (QBO-4, W-150): the one the
 * treasurer picked from the accounting plugin's list, by the books' id and name.
 */
#[Example(['type' => 'customer', 'reference' => 'C-1042', 'name' => 'Sample Q. Member'])]
#[Describes('Customer or vendor.', field: 'type')]
#[Describes('The books\' own id for the customer or vendor, as the plugin\'s list of vendors or customers gives it.', field: 'reference')]
#[Describes('Its name, as the books show it.', field: 'name')]
#[NotARecord('reference', 'The id is the books\' own, and names no record here.')]
final class CreateAccountingPayeeRequest extends ApiRequest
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
            'type' => ['required', Rule::enum(AccountingPayeeType::class)],
            'reference' => ['required', 'string', 'min:1', 'max:'.SettingChoice::MAX_LENGTH],
            'name' => ['required', 'string', 'min:1', 'max:'.SettingChoice::MAX_LENGTH],
        ];
    }

    /** Customer or vendor. */
    public function payeeType(): AccountingPayeeType
    {
        return AccountingPayeeType::from((string) $this->validated('type'));
    }

    /** The books' id. */
    public function reference(): string
    {
        return (string) $this->validated('reference');
    }

    /** Its name. */
    public function payeeName(): string
    {
        return (string) $this->validated('name');
    }
}
