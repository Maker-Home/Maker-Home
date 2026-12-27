<?php

declare(strict_types=1);

namespace App\Http\Requests\MailingLists;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use App\Support\Contract\QueryBoolean;

/**
 * The input of listing the mailing lists that concern a person (MSG-5, POR-9): only those they are sent, or
 * only those they are not, and the page.
 */
#[Describes('`true` for only the lists the person is sent now, `false` for only those they are not. Left out for both.', field: 'subscribed')]
#[Filter('subscribed')]
final class ListPersonMailingListSubscriptionsRequest extends ApiRequest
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
     * Only the lists the person is sent, or only those they are not; null for both.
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
