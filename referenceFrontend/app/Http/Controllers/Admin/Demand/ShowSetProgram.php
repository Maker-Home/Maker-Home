<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Demand;

use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\Sessions\SessionChoices;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /admin/demand/suggestions/{sessionRequestId}/program`: Set program, the form that puts an open
 * suggestion under a program, so that it counts as an ask for that program (docs/design.md EVT-17,
 * changeSessionRequest): the suggestion's name, Program with the programs to choose from, Area with No area and
 * the areas that are not retired (`listSessionAreas`), the suggestion's own chosen, and Set program. It is a
 * form's own page, which the Suggestions tab opens in a modal; it opens only for a person whose role
 * manages the requests.
 */
final readonly class ShowSetProgram
{
    /** The page's title. */
    public const string TITLE = 'Set program';

    /**
     * @param  OpenRecords  $records  Finds the suggestion.
     * @param  SessionChoices  $choices  The programs to choose from.
     * @param  AdminResponses  $pages  The page for a refusal.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private OpenRecords $records,
        private SessionChoices $choices,
        private AdminResponses $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  string  $sessionRequestId  The suggestion, from the path.
     *
     * @throws NotFoundHttpException Where no open suggestion has that id.
     */
    public function __invoke(string $sessionRequestId): Response
    {
        $unopened = $this->pages->unlessRoleGrants('changeSessionRequest', self::TITLE);
        if ($unopened !== null) {
            return $unopened;
        }
        $suggestion = $this->records->suggestion($sessionRequestId);
        if ($suggestion instanceof Refusal) {
            return $this->pages->refusedPage($suggestion, 'listSessionRequests', self::TITLE);
        }
        if ($suggestion === null) {
            throw new NotFoundHttpException;
        }

        return new Response($this->views->make('admin.demand.setProgram', [
            'suggestion' => $suggestion,
            'programs' => $this->choices->programs(),
            'areas' => $this->choices->areas(),
        ])->render());
    }
}
