<?php

declare(strict_types=1);

namespace App\Http\Requests\Imports;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\InputDefault;

/**
 * The input of starting an import run (docs/design.md MIG-3): the import source, and whether the run is
 * a dry run, which it is unless the caller says otherwise. Whether the source is one in use is the
 * operation's to answer, with `unknownReference`; the input is well formed either way.
 */
#[Describes('The import source to read.', field: 'providerId')]
#[Describes('A dry run writes nothing. It is the default (MIG-3).', field: 'dryRun')]
#[InputDefault('dryRun', true)]
final class StartImportRunRequest extends ApiRequest
{
    /**
     * The fields.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'providerId' => ['required', 'string', ListImportRunsRequest::ID_PATTERN],
            'dryRun' => ['sometimes', 'boolean:strict'],
        ];
    }

    /**
     * The import source's public id.
     */
    public function providerId(): string
    {
        return (string) $this->validated('providerId');
    }

    /**
     * Whether the run writes nothing: yes unless the caller says no (MIG-3).
     */
    public function dryRun(): bool
    {
        return $this->validated('dryRun', InputDefault::of(self::class, 'dryRun')) !== false;
    }
}
