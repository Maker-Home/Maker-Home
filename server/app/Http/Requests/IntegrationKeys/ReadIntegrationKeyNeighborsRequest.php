<?php

declare(strict_types=1);

namespace App\Http\Requests\IntegrationKeys;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;

/**
 * The input of an integration key's place in the list of keys (docs/design.md ADM-1, INT-14): the list's own
 * filters, each optional, as {@see IntegrationKeyListFields} reads them for the list, and no page.
 */
#[Describes('Only keys that have, or have not, gone quiet.', field: 'quiet')]
#[Describes('Only keys that are, or are not, revoked.', field: 'revoked')]
#[Describes('Only keys that do, or do not, read personal data.', field: 'readsPersonalData')]
#[Describes('Only keys that have, or have not, outlived their maker. A key that is revoked or past its end has outlived nobody.', field: 'outlivesMaker')]
#[Filter('quiet')]
#[Filter('revoked', reads: 'revokedAt')]
#[Filter('readsPersonalData')]
#[Filter('outlivesMaker')]
final class ReadIntegrationKeyNeighborsRequest extends ApiRequest
{
    use IntegrationKeyListFields;

    /**
     * The list's filters.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return $this->listRules();
    }
}
