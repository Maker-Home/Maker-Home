<?php

declare(strict_types=1);

namespace App\Http\Requests\BillingSwitch;

use App\Enums\BillingSwitch\BillerSwitchSort;
use App\Enums\BillingSwitch\SourceRenewal;
use App\Enums\Memberships\MembershipBiller;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\BillingSwitch\BillerSwitchFilter;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use App\Support\Contract\QueryBoolean;
use Illuminate\Validation\Rule;

/**
 * The input of listing the move off the import source (docs/design.md MIG-16): who bills each membership,
 * whether it is ready to switch, how the source says it renews, each if wanted, the order and the page.
 */
#[Describes('Only the memberships this system bills (`here`), or those the import source bills (`importSource`).', field: 'billedBy')]
#[Describes('Only the memberships that can be switched to this system now (`true`), or only those that cannot (`false`). A membership billed here is never ready.', field: 'ready')]
#[Describes('Only the memberships the source says renew this way.', field: 'sourceRenewal')]
#[Describes('The order: by the last day paid for (`paidThrough`), one with none last. Left out, by the member\'s name.', field: 'sort')]
#[Filter('billedBy')]
#[Filter('ready')]
#[Filter('sourceRenewal')]
final class ListBillerSwitchesRequest extends ApiRequest
{
    use PagedRequest;

    /**
     * The filters, the order, then the page.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'billedBy' => ['sometimes', Rule::enum(MembershipBiller::class)],
            'ready' => ['sometimes', new QueryBoolean],
            'sourceRenewal' => ['sometimes', Rule::enum(SourceRenewal::class)],
            'sort' => ['sometimes', Rule::enum(BillerSwitchSort::class)],
            ...$this->pageRules(),
        ];
    }

    /**
     * What the list is kept to, and its order.
     */
    public function filter(): BillerSwitchFilter
    {
        $billedBy = $this->validated('billedBy');
        $sourceRenewal = $this->validated('sourceRenewal');
        $sort = $this->validated('sort');

        return new BillerSwitchFilter(
            is_string($billedBy) ? MembershipBiller::from($billedBy) : null,
            $this->has('ready') ? $this->boolean('ready') : null,
            is_string($sourceRenewal) ? SourceRenewal::from($sourceRenewal) : null,
            is_string($sort) ? BillerSwitchSort::from($sort) : null,
        );
    }
}
