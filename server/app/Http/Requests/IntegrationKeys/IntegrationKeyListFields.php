<?php

declare(strict_types=1);

namespace App\Http\Requests\IntegrationKeys;

use App\Support\Contract\QueryBoolean;

/**
 * The fields that say which integration keys the list keeps (docs/design.md INT-14, PRM-8, ADM-1): only keys
 * that have, or have not, gone quiet, that are, or are not, revoked, that do, or do not, read personal data,
 * and that have, or have not, outlived their maker, each if wanted, as the list and a key's place in it both
 * read them.
 */
trait IntegrationKeyListFields
{
    /**
     * The rules of the filters.
     *
     * @return array<string, list<mixed>>
     */
    protected function listRules(): array
    {
        return [
            'quiet' => ['sometimes', new QueryBoolean],
            'revoked' => ['sometimes', new QueryBoolean],
            'readsPersonalData' => ['sometimes', new QueryBoolean],
            'outlivesMaker' => ['sometimes', new QueryBoolean],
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
