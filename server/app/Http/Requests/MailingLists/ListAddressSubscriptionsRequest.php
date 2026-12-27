<?php

declare(strict_types=1);

namespace App\Http\Requests\MailingLists;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use App\Support\Contract\QueryBoolean;

/**
 * The input of listing the mailing lists that concern an address (MSG-5, SEC-32): only those it is sent, or
 * only those it is not, and the page.
 */
#[Describes('`true` for only the lists the address is sent now, `false` for only those it is not. Left out for both.', field: 'subscribed')]
#[Filter('subscribed')]
final class ListAddressSubscriptionsRequest extends ApiRequest
{
    use PagedRequest;

    /**
     * The filter, then the page.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return ['subscribed' => ['sometimes', new QueryBoolean], ...$this->pageRules()];
    }

    /**
     * Only the lists the address is sent, or only those it is not; null for both.
     */
    public function subscribed(): ?bool
    {
        $value = $this->validated('subscribed');

        return match (true) {
            $value === true || $value === 'true' => true,
            $value === false || $value === 'false' => false,
            default => null,
        };
    }
}
