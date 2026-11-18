<?php

declare(strict_types=1);

namespace App\Http\Requests\LegacySubscriptions;

use App\Enums\LegacySubscriptions\LegacySubscriptionLinkedBy;
use App\Enums\LegacySubscriptions\LegacySubscriptionStatus;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\Ledger\LedgerFields;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use App\Support\Contract\QueryBoolean;
use App\Support\LegacySubscriptions\LegacySubscriptionFilter;
use Illuminate\Validation\Rule;

/**
 * The input of listing the legacy subscriptions (docs/design.md PAY-53, PAY-58): what the list is kept to,
 * each if wanted, and the page.
 */
#[Describes('Only the subscriptions that pay for this person.', field: 'personId')]
#[Describes('Only the subscriptions that stand so now. Left out for every one.', field: 'status')]
#[Describes('Only the subscriptions linked to their membership so. Left out for every one.', field: 'linkedBy')]
#[Describes('Only the subscriptions whose payment is late past the setting\'s days with no word from the payment company, or, with false, those whose payment is not.', field: 'paymentLate')]
#[Filter('personId', reads: 'person')]
#[Filter('status')]
#[Filter('linkedBy')]
#[Filter('paymentLate')]
final class ListLegacySubscriptionsRequest extends ApiRequest
{
    use PagedRequest;

    /**
     * The filters, then the page.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'personId' => ['sometimes', 'string', LedgerFields::ID_PATTERN],
            'status' => ['sometimes', Rule::enum(LegacySubscriptionStatus::class)],
            'linkedBy' => ['sometimes', Rule::enum(LegacySubscriptionLinkedBy::class)],
            'paymentLate' => ['sometimes', new QueryBoolean],
            ...$this->pageRules(),
        ];
    }

    /**
     * What the list is kept to.
     */
    public function filter(): LegacySubscriptionFilter
    {
        $personId = $this->validated('personId');
        $status = $this->validated('status');
        $linkedBy = $this->validated('linkedBy');
        $late = $this->validated('paymentLate');

        return new LegacySubscriptionFilter(
            is_string($personId) ? $personId : null,
            is_string($status) ? LegacySubscriptionStatus::from($status) : null,
            is_string($linkedBy) ? LegacySubscriptionLinkedBy::from($linkedBy) : null,
            match (true) {
                $late === true || $late === 'true' => true,
                $late === false || $late === 'false' => false,
                default => null,
            },
        );
    }
}
