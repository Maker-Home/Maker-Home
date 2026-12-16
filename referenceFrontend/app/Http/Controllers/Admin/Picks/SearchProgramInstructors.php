<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Picks;

use App\ApiClient\ApiPool;
use App\ApiClient\ProgramInstructor;
use App\ApiClient\Refusal;
use App\Enums\PageReason;
use App\Support\Admin\FormInput;
use App\Support\Admin\RespondsWith;
use App\Support\Kit\Pills;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET|POST /admin/picks/program-instructors?within=<programId>`: the instructors of one program whose name holds
 * the words searched for, for the line of pills that names who teaches a new class of it (docs/design.md
 * EVT-11: a class's instructors are among its program's), each by name, as listProgramInstructors answers
 * them. A program with none says so where nothing was typed.
 */
#[RespondsWith(PageReason::ScriptCall)]
final readonly class SearchProgramInstructors
{
    /** What the page says where the program has no instructor and nothing was typed. */
    public const string NONE = 'This program has no instructors yet.';

    /** The most of a program's instructors read to search among. */
    private const int PAGE = 200;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  PickSearch  $search  The page.
     */
    public function __construct(
        private ApiPool $pool,
        private PickSearch $search,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the words and the program's id ({@see Pills::WITHIN}) in its query.
     */
    public function __invoke(Request $request): Response
    {
        $programId = FormInput::query($request, Pills::WITHIN) ?? '';

        return $this->search->page($request, 'Add an instructor', ['listProgramInstructors'], function (string $words) use ($programId): array|Refusal {
            if ($programId === '') {
                return [];
            }
            $listed = $this->pool->listProgramInstructors($programId, limit: self::PAGE)->answer();
            if ($listed instanceof Refusal) {
                return $listed;
            }

            return PickSearch::matching(array_map(static fn (ProgramInstructor $row): array => ['id' => $row->person->id, 'name' => $row->person->name, 'type' => null], $listed->items), $words);
        }, 'listProgramInstructors', $programId === '' ? null : $programId, self::NONE);
    }
}
