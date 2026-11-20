<?php

declare(strict_types=1);

namespace App\Http\Requests\SignIn;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;

/**
 * The input of listing every personal token (docs/design.md API-18): only one person's, if wanted, and
 * the page.
 */
#[Describes('Only the personal tokens of this person. It is never refused: the tokens of a person whose sign-in the caller is not shown are left out before the list is paged, so such a person answers an empty page, as an id that names nobody does, whether or not the caller may see people.', field: 'personId')]
#[Filter('personId', reads: 'person')]
final class ListAllPersonalTokensRequest extends ApiRequest
{
    use PagedRequest;

    /** How an id is written. */
    private const string ID_PATTERN = 'regex:/^[A-Za-z0-9]{22,64}$/';

    /**
     * The filter, then the page.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'personId' => ['sometimes', 'string', self::ID_PATTERN],
            ...$this->pageRules(),
        ];
    }

    /**
     * The person asked for, by public id; null for everyone.
     */
    public function personId(): ?string
    {
        $id = $this->validated('personId');

        return is_string($id) ? $id : null;
    }
}
