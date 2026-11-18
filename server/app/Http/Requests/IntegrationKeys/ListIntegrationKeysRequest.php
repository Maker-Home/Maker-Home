<?php

declare(strict_types=1);

namespace App\Http\Requests\IntegrationKeys;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use App\Support\Contract\QueryBoolean;

/**
 * The input of listing the integration keys (docs/design.md INT-14, PRM-8): only keys that have, or have
 * not, gone quiet, only keys that are, or are not, revoked, only keys that do, or do not, read personal
 * data, only keys that have, or have not, outlived their maker, each if wanted, and the page.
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
            'quiet' => ['sometimes', new QueryBoolean],
            'revoked' => ['sometimes', new QueryBoolean],
            'readsPersonalData' => ['sometimes', new QueryBoolean],
            'outlivesMaker' => ['sometimes', new QueryBoolean],
            ...$this->pageRules(),
        ];
    }

    /**
     * Only keys that have, or have not, gone quiet; null for both.
     */
    public function quiet(): ?bool
    {
        return $this->yesOrNo('quiet');
    }

    /**
     * Only keys that are, or are not, revoked; null for both.
     */
    public function revoked(): ?bool
    {
        return $this->yesOrNo('revoked');
    }

    /**
     * Only keys one of whose permissions does, or none of whose does, read personal data; null for both.
     */
    public function readsPersonalData(): ?bool
    {
        return $this->yesOrNo('readsPersonalData');
    }

    /**
     * Only keys that have, or have not, outlived their maker; null for both.
     */
    public function outlivesMaker(): ?bool
    {
        return $this->yesOrNo('outlivesMaker');
    }

    /**
     * A query's yes or no, as {@see QueryBoolean} passed it: the text or a boolean; null when not sent.
     *
     * @param  string  $field  The query field.
     */
    private function yesOrNo(string $field): ?bool
    {
        $value = $this->validated($field);

        return match (true) {
            $value === true || $value === 'true' => true,
            $value === false || $value === 'false' => false,
            default => null,
        };
    }
}
