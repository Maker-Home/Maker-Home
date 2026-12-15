<?php

declare(strict_types=1);

namespace App\Http\Requests\DirectorySyncs;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;

/**
 * The input of listing the directory syncs (docs/design.md SLK-4): only those that follow one set, or
 * whose set names one plan or role, each if wanted, and the page.
 */
#[Describes('Only the channels that follow this set of people.', field: 'set')]
#[Describes('Only the channels whose set names this record, by its id: a program\'s page lists the channels of its set this way.', field: 'recordId')]
#[Filter('set', reads: 'peopleSet')]
#[Filter('recordId', reads: 'peopleSet')]
final class ListDirectorySyncsRequest extends ApiRequest
{
    use DirectorySyncListFields;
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
