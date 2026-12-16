<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Picks;

use App\Enums\PageReason;
use App\Services\Admin\Sessions\EditableFieldChoices;
use App\Support\Admin\RespondsWith;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET|POST /admin/picks/program-fields`: the fields a program can let its instructors edit whose name holds the
 * words searched for, for the line of pills that adds one (a program's Fields instructors can edit,
 * docs/design.md EVT-1, MEM-13): the built-in fields and the organization's own in use, by the names
 * {@see EditableFieldChoices} gives them, only those the signed-in person may add, since one they could not
 * set for everyone is not theirs to add (PRM-7). Where the organization's fields cannot be listed, the
 * built-in ones are offered alone, and the program's form says why.
 */
#[RespondsWith(PageReason::ScriptCall)]
final readonly class SearchProgramFields
{
    /**
     * @param  EditableFieldChoices  $choices  The fields, with whether the person may add each.
     * @param  PickSearch  $search  The page.
     */
    public function __construct(
        private EditableFieldChoices $choices,
        private PickSearch $search,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the words in its query.
     */
    public function __invoke(Request $request): Response
    {
        return $this->search->page($request, 'Add a field', [], function (string $words): array {
            $offered = $this->choices->offered();
            $fields = [];
            foreach ($offered['choices'] as $token => $name) {
                if ($offered['allowed'][$token] ?? false) {
                    $fields[] = ['id' => (string) $token, 'name' => $name, 'type' => null];
                }
            }

            return PickSearch::matching($fields, $words);
        }, 'listProfileFields');
    }
}
