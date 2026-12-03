<?php

declare(strict_types=1);

namespace App\Http\Requests\Imports;

use App\Enums\Imports\ImportRunType;
use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\InputDefault;
use Illuminate\Validation\Rule;

/**
 * The input of starting an import run (docs/design.md MIG-3, MIG-6): the import source, whether the run
 * is a dry run, which it is unless the caller says otherwise, and its type, a full run unless the caller
 * says otherwise. Whether the source is one in use is the
 * operation's to answer, with `unknownReference`; the input is well formed either way.
 */
#[Describes('The import source to read.', field: 'pluginId')]
#[Describes('A dry run writes nothing. It is the default (MIG-3).', field: 'dryRun')]
#[Describes('A full run reads the whole source and compares; an incremental run brings what changed since the newest finished run (MIG-6). Full unless given.', field: 'type')]
#[InputDefault('dryRun', true)]
final class StartImportRunRequest extends ApiRequest
{
    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'pluginId' => ['required', 'string', ListImportRunsRequest::ID_PATTERN],
            'dryRun' => ['sometimes', 'boolean:strict'],
            'type' => ['sometimes', Rule::enum(ImportRunType::class)],
        ];
    }

    /**
     * The import source's public id.
     */
    public function pluginId(): string
    {
        return (string) $this->validated('pluginId');
    }

    /**
     * Whether the run writes nothing: yes unless the caller says no (MIG-3).
     */
    public function dryRun(): bool
    {
        return $this->validated('dryRun', InputDefault::of(self::class, 'dryRun')) !== false;
    }

    /**
     * The run's type: full unless the caller says otherwise (MIG-6).
     */
    public function type(): ImportRunType
    {
        $type = $this->validated('type');

        // An enum field's schema is the enum's own, which carries no default, so the default is said in its description.
        return is_string($type) ? ImportRunType::from($type) : ImportRunType::Full;
    }
}
