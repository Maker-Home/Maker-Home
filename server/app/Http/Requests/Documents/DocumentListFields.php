<?php

declare(strict_types=1);

namespace App\Http\Requests\Documents;

use App\Http\Requests\RetiredFilter;
use App\Support\Api\InputIdNames;
use App\Support\Contract\QueryBoolean;

/**
 * The fields that say which documents a list of them keeps (docs/design.md CNT-1, CNT-2, CNT-7, ADM-1): only
 * those listed in the menu, or only those not; only those that must be signed, or only those that need not; only
 * those a program or a certification carries, in its order; each optional, as a list of documents and a
 * document's place in it both read them.
 */
trait DocumentListFields
{
    /** What a public id is. */
    private const string ID_PATTERN = 'regex:'.InputIdNames::ID_PATTERN;

    /**
     * The rules of the filters.
     *
     * @return array<string, list<mixed>>
     */
    protected function listRules(): array
    {
        return [
            'inMenu' => ['sometimes', new QueryBoolean],
            'signing' => ['sometimes', new QueryBoolean],
            'programId' => ['sometimes', 'string', self::ID_PATTERN],
            'certificationId' => ['sometimes', 'string', self::ID_PATTERN],
            ...RetiredFilter::rules(),
        ];
    }

    /**
     * Only the documents listed in the menu, or only those not; null for both.
     */
    public function inMenu(): ?bool
    {
        return $this->yesOrNo('inMenu');
    }

    /**
     * Only the documents that must be signed, or only those that need not; null for both.
     */
    public function signing(): ?bool
    {
        return $this->yesOrNo('signing');
    }

    /**
     * Only the documents a program carries, by the program's id; null for any.
     */
    public function programId(): ?string
    {
        $id = $this->validated('programId');

        return is_string($id) ? $id : null;
    }

    /**
     * Only the documents a certification carries, by the certification's id; null for any.
     */
    public function certificationId(): ?string
    {
        $id = $this->validated('certificationId');

        return is_string($id) ? $id : null;
    }

    /**
     * Whether the retired documents alone are asked for; false for those not retired.
     */
    public function retired(): bool
    {
        return RetiredFilter::of($this);
    }

    /**
     * A filter that keeps the records that say yes, or those that say no, as validated; null where it was not sent.
     *
     * @param  'inMenu'|'signing'  $field  The filter.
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
