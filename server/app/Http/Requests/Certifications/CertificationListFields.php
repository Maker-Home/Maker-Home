<?php

declare(strict_types=1);

namespace App\Http\Requests\Certifications;

use App\Http\Requests\RetiredFilter;
use App\Services\Certifications\CertificationListFilters;
use App\Support\Contract\QueryBoolean;

/**
 * The fields that say which certifications the list of them keeps (CERT-1, MEM-22, ADM-1): words to
 * search for in the name, only those that are, or are not, required to enter, only those that carry any
 * permission, or none, and only those that carry a document, each optional.
 */
trait CertificationListFields
{
    /**
     * The rules of the search and the filters.
     *
     * @return array<string, list<mixed>>
     */
    protected function listRules(): array
    {
        return [
            'search' => ['sometimes', 'string', 'min:2', 'max:100'],
            'requiredToEnter' => ['sometimes', new QueryBoolean],
            'carriesPermissions' => ['sometimes', new QueryBoolean],
            'documentId' => ['sometimes', 'string', CertificationFields::ID_PATTERN],
            ...RetiredFilter::rules(),
        ];
    }

    /**
     * The search and the filters sent.
     */
    public function listFilters(): CertificationListFilters
    {
        $search = $this->validated('search');
        $words = is_string($search) ? preg_split('/\s+/u', trim($search), -1, PREG_SPLIT_NO_EMPTY) : [];

        return new CertificationListFilters(
            $words === false ? [] : $words,
            $this->has('requiredToEnter') ? $this->boolean('requiredToEnter') : null,
            $this->has('carriesPermissions') ? $this->boolean('carriesPermissions') : null,
            RetiredFilter::of($this),
            is_string($this->validated('documentId')) ? (string) $this->validated('documentId') : null,
        );
    }
}
