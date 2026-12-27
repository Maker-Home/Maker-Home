<?php

declare(strict_types=1);

namespace App\Http\Requests\Programs;

use App\Enums\Programs\ProgramSort;
use App\Enums\Sessions\ProgramType;
use App\Http\Requests\RetiredFilter;
use App\Http\Requests\Sessions\SessionFields;
use App\Support\Contract\QueryBoolean;
use Illuminate\Validation\Rule;

/**
 * The fields that say which programs a list of them keeps and in what order (ADM-1, API-5,
 * EVT-17, EVT-18, REP-10, EVT-41, CERT-11, EVT-29): words to search for in the name, whether a session is coming,
 * whether it needs a teacher, whether it has unmet demand, whether it has any demand, whether it needs more instructors, a person on
 * its list of instructors, a category it names, the certification its instructors hold, a document it carries, its type and the order, each optional, as a list of programs and a program's place in it
 * both read them.
 */
trait ProgramListFields
{
    /**
     * The rules of the search, the filters and the order.
     *
     * @return array<string, list<mixed>>
     */
    protected function listRules(): array
    {
        return [
            'search' => ['sometimes', 'string', 'min:2', 'max:100'],
            'scheduled' => ['sometimes', new QueryBoolean],
            'needsTeacher' => ['sometimes', new QueryBoolean],
            'unmetDemand' => ['sometimes', new QueryBoolean],
            'hasDemand' => ['sometimes', new QueryBoolean],
            'needsMoreInstructors' => ['sometimes', new QueryBoolean],
            'instructorId' => ['sometimes', 'string', SessionFields::ID_PATTERN],
            'categoryId' => ['sometimes', 'string', SessionFields::ID_PATTERN],
            'type' => ['sometimes', Rule::enum(ProgramType::class)],
            'instructorCertificationId' => ['sometimes', 'string', SessionFields::ID_PATTERN],
            'documentId' => ['sometimes', 'string', SessionFields::ID_PATTERN],
            'sort' => ['sometimes', Rule::enum(ProgramSort::class)],
            ...RetiredFilter::rules(),
        ];
    }

    /**
     * The words searched for, each to be found in the name; none for any name.
     *
     * @return list<string>
     */
    public function words(): array
    {
        $search = $this->validated('search');
        $words = is_string($search) ? preg_split('/\s+/u', trim($search), -1, PREG_SPLIT_NO_EMPTY) : [];

        return $words === false ? [] : $words;
    }

    /**
     * Only the programs with a session coming, or only those with none; null for both.
     */
    public function scheduled(): ?bool
    {
        return $this->flag('scheduled');
    }

    /**
     * Only the programs that need a teacher, or only those that do not; null for both.
     */
    public function needsTeacher(): ?bool
    {
        return $this->flag('needsTeacher');
    }

    /**
     * Only the programs with unmet demand, or only those without; null for both.
     */
    public function unmetDemand(): ?bool
    {
        return $this->flag('unmetDemand');
    }

    /**
     * Only the programs with any demand, or only those with none; null for both.
     */
    public function hasDemand(): ?bool
    {
        return $this->flag('hasDemand');
    }

    /**
     * Only the programs that need more instructors, or only those that do not; null for both.
     */
    public function needsMoreInstructors(): ?bool
    {
        return $this->flag('needsMoreInstructors');
    }

    /**
     * Only the programs the person of this public id is on the list of instructors of; null for any.
     */
    public function instructorId(): ?string
    {
        $id = $this->validated('instructorId');

        return is_string($id) ? $id : null;
    }

    /**
     * Only the programs that name the category of this public id; null for any.
     */
    public function categoryId(): ?string
    {
        $id = $this->validated('categoryId');

        return is_string($id) ? $id : null;
    }

    /**
     * Only the programs whose instructors hold the certification of this public id; null for any (CERT-11).
     */
    public function instructorCertificationId(): ?string
    {
        $id = $this->validated('instructorCertificationId');

        return is_string($id) ? $id : null;
    }

    /**
     * Only the programs that carry the document of this public id; null for any (CNT-7).
     */
    public function documentId(): ?string
    {
        $id = $this->validated('documentId');

        return is_string($id) ? $id : null;
    }

    /**
     * Only the programs of this type; null for both (EVT-1).
     */
    public function type(): ?ProgramType
    {
        $type = $this->validated('type');

        return is_string($type) ? ProgramType::from($type) : null;
    }

    /**
     * The order asked for; by name where none is sent.
     */
    public function sort(): ProgramSort
    {
        $sort = $this->validated('sort');

        return is_string($sort) ? ProgramSort::from($sort) : ProgramSort::Name;
    }

    /**
     * Whether the retired programs alone are asked for; false for those not retired.
     */
    public function retired(): bool
    {
        return RetiredFilter::of($this);
    }

    /**
     * Whether a filter of the query asks for only true, only false, or was left out.
     *
     * @param  'scheduled'|'needsTeacher'|'unmetDemand'|'hasDemand'|'needsMoreInstructors'  $field  The filter.
     */
    private function flag(string $field): ?bool
    {
        $value = $this->validated($field);

        return match (true) {
            $value === true || $value === 'true' => true,
            $value === false || $value === 'false' => false,
            default => null,
        };
    }
}
