<?php

declare(strict_types=1);

namespace App\Http\Requests\ImportLinks;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Imports\ListImportRunsRequest;
use App\Support\Contract\Describes;

/**
 * The input of linking a source's record to a person by hand (docs/design.md MIG-3): the import source
 * and the source's own id for the record. Whether the source is one in use, and the record one its latest
 * run could not place, is the operation's to answer, with `unknownReference`.
 */
#[Describes('The import source.', field: 'pluginId')]
#[Describes('The source\'s own id for the record, as the run listed it.', field: 'sourceReference')]
final class LinkImportedRecordRequest extends ApiRequest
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
            'pluginId' => ['required', 'string', ListImportRunsRequest::ID_PATTERN],
            'sourceReference' => ['required', 'string', 'min:1', 'max:200'],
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
     * The source's own id for the record.
     */
    public function sourceReference(): string
    {
        return (string) $this->validated('sourceReference');
    }
}
