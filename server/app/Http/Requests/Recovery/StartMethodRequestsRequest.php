<?php

declare(strict_types=1);

namespace App\Http\Requests\Recovery;

use App\Enums\Recovery\RecoveryMethodRequestReason;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\Ledger\LedgerFields;
use App\Services\Recovery\MethodRequests;
use App\Support\Contract\Describes;
use Illuminate\Validation\Rule;

/**
 * The input of asking people to save a payment method with nothing owed (docs/design.md PAY-49, MIG-5,
 * PAY-59): why, and who, each named once. Whether each person is on file, and may be given to the caller,
 * is the operation's to answer, with `unknownReference`; the input is well formed either way.
 */
#[Describes('Why they are asked, which their messages say.', field: 'reason')]
#[Describes('The people asked, each once.', field: 'personIds')]
final class StartMethodRequestsRequest extends ApiRequest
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
            'reason' => ['required', Rule::enum(RecoveryMethodRequestReason::class)],
            'personIds' => ['required', 'list', 'min:1', 'max:'.MethodRequests::MOST_AT_ONCE],
            'personIds.*' => ['string', 'distinct', LedgerFields::ID_PATTERN],
        ];
    }

    /**
     * Why.
     */
    public function reason(): RecoveryMethodRequestReason
    {
        return RecoveryMethodRequestReason::from((string) $this->validated('reason'));
    }

    /**
     * The public ids of the people asked, in their order.
     *
     * @return list<string>
     */
    public function personIds(): array
    {
        return array_values(array_map(static fn (mixed $id): string => is_string($id) ? $id : '', (array) $this->validated('personIds')));
    }
}
