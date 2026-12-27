<?php

declare(strict_types=1);

namespace App\Http\Requests\Programs;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\RetiredFilter;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use App\Support\Contract\InputDefault;
use App\Support\Contract\ShownWith;

/**
 * The input of a program's place in the list of programs (ADM-1): the list's own search,
 * filters and order, each optional, as {@see ProgramListFields} reads them for the list, and no page. The
 * three filters on demand are taken only from a caller who reads the demand for every program, and a person
 * other than the caller's own only from one who sees the instructors of every program, as the list takes them.
 */
#[Describes('Words to find in the name, case ignored. A program is listed where every word is found.', field: 'search')]
#[Describes('`true` for only the programs with a session coming, `false` for only those with none. Left out for both.', field: 'scheduled')]
#[Describes('`true` for only the programs that need a teacher, `false` for only those that do not. Left out for both. Taken only from a caller who reads the demand for every program.', field: 'needsTeacher')]
#[Describes('`true` for only the programs with unmet demand, `false` for only those without. Left out for both. Taken only from a caller who reads the demand for every program.', field: 'unmetDemand')]
#[Describes('`true` for only the programs with any demand: an open request, a place on a waiting list or an open offer to teach, or a need of a teacher or unmet demand. `false` for only those with none. Left out for both. Taken only from a caller who reads the demand for every program.', field: 'hasDemand')]
#[Describes('`true` for only the programs that need more instructors, `false` for only those that do not. Left out for both.', field: 'needsMoreInstructors')]
#[Describes('Only the programs this person is on the list of instructors of. The caller\'s own person is taken from anyone; another person only from a caller who sees the instructors of every program.', field: 'instructorId')]
#[Describes('Only the programs that name this category. A category that names nothing lists nothing.', field: 'categoryId')]
#[Describes('Only the programs of this type: `class` or `event`. Left out for both.', field: 'type')]
#[Describes('Only the programs whose instructors hold this certification, by its id. Taken only from a caller who reads or manages every program. An id that names no certification lists nothing.', field: 'instructorCertificationId')]
#[Describes('Only the programs that carry this document, by its id. An id that names no document, or one the caller may not read, lists nothing.', field: 'documentId')]
#[Describes('The field to sort on: `name`, or `lastSession`, when its last session started. A leading minus sorts from last to first. A program never offered stands as the oldest. By name where left out.', field: 'sort')]
#[Filter('search', reads: 'name')]
#[Filter('scheduled', reads: 'nextSession')]
#[Filter('needsTeacher', reads: 'demand')]
#[Filter('unmetDemand', reads: 'demand')]
#[Filter('hasDemand', reads: 'demand')]
#[Filter('needsMoreInstructors')]
#[Filter('instructorId', shownWith: new ShownWith(Permission::EventsProgramInstructorView))]
#[Filter('categoryId', reads: 'categories')]
#[Filter('type', reads: 'type')]
#[Filter('instructorCertificationId', reads: 'instructorCertification')]
#[Filter('documentId', reads: 'documents')]
#[Describes(RetiredFilter::WORDS, field: RetiredFilter::FIELD)]
#[InputDefault(RetiredFilter::FIELD, false)]
#[Filter(RetiredFilter::FIELD, reads: 'retiredAt')]
final class ReadProgramNeighborsRequest extends ApiRequest
{
    use ProgramListFields;

    /**
     * The list's search, filters and order.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return $this->listRules();
    }
}
