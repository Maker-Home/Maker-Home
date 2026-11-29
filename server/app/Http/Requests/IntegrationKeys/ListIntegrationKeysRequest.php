<?php

declare(strict_types=1);

namespace App\Http\Requests\IntegrationKeys;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;

/**
 * The input of listing the integration keys (docs/design.md INT-14, PRM-8): the list's filters, each optional,
 * as {@see IntegrationKeyListFields} reads them for the list and for a key's place in it, and the page.
 */
#[Describes('Only keys that have, or have not, gone quiet.', field: 'quiet')]
#[Describes('Only keys that are, or are not, revoked.', field: 'revoked')]
#[Describes('Only keys that do, or do not, read personal data.', field: 'readsPersonalData')]
#[Describes('Only keys that have, or have not, outlived their maker. A key that is revoked or past its end has outlived nobody.', field: 'outlivesMaker')]
#[Filter('quiet')]
#[Filter('revoked', reads: 'revokedAt')]
#[Filter('readsPersonalData')]
#[Filter('outlivesMaker')]
final class ListIntegrationKeysRequest extends ApiRequest
{
    use IntegrationKeyListFields;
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
            ...$this->listRules(),
            ...$this->pageRules(),
        ];
    }
}
