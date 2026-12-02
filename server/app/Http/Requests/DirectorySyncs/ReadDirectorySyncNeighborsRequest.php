<?php

declare(strict_types=1);

namespace App\Http\Requests\DirectorySyncs;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;

/**
 * The input of a directory sync's place in the list of directory syncs (docs/design.md ADM-1, SLK-4): the
 * list's own filters, optional, as {@see DirectorySyncListFields} reads them for the list, and no page.
 */
#[Describes('Only the channels that follow this set of people.', field: 'set')]
#[Describes('Only the channels whose set names this record, by its id.', field: 'recordId')]
#[Filter('set', reads: 'peopleSet')]
#[Filter('recordId', reads: 'peopleSet')]
final class ReadDirectorySyncNeighborsRequest extends ApiRequest
{
    use DirectorySyncListFields;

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
