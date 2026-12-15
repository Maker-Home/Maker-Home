<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Picks;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Enums\PageReason;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\Programs\ProgramPickWords;
use App\Support\Admin\RespondsWith;
use App\Support\Kit\NoPermission;
use App\Support\Search\TypedWords;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET|POST /admin/picks/programs`: the rows of the field Program of the New session page (docs/design.md
 * EVT-1, W-39 step 1; section 3.5 of the shape): the programs not retired whose name holds the words typed,
 * by name (listPrograms), each with its type and its next session, and New program… always the last row,
 * which unfolds the fields of a new program of type Event on the same page. It is the source of the kit's
 * combobox (<x-combobox>, `value`), which moves the rows into its list as a person types. With script off it
 * is a page of its own, opened by Search with the words: each row is a link back to New session for that
 * program, New program… to New session with it chosen. A person who may not list the programs is drawn the
 * box disabled with the kit's sentence, and no rows.
 */
#[RespondsWith(PageReason::ScriptCall)]
final readonly class SearchPrograms
{
    /** The most programs a page of rows offers. */
    public const int MOST = 20;

    /**
     * @param  ApiPool  $pool  The request's reads sent together, with the organization the shell draws.
     * @param  CurrentPerson  $access  Whether the person may list the programs.
     * @param  RefusalsForPeople  $refusals  A refusal of the list as a person reads it.
     * @param  Factory  $views  Blade.
     * @param  OrganizationTime  $organization  The zone a next session's day falls in.
     */
    public function __construct(
        private ApiPool $pool,
        private CurrentPerson $access,
        private RefusalsForPeople $refusals,
        private Factory $views,
        private OrganizationTime $organization,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the words typed.
     */
    public function __invoke(Request $request): Response
    {
        $this->access->token();
        $words = TypedWords::sent($request)->text;
        $allowed = $this->access->mayCall('listPrograms');
        $listed = $allowed ? $this->pool->listPrograms(search: mb_strlen($words) >= 2 ? $words : null, limit: self::MOST)->answer() : null;
        $refusal = $listed instanceof Refusal ? $this->refusals->forPerson($listed, 'listPrograms') : null;
        $found = [];
        foreach ($listed instanceof Refusal || $listed === null ? [] : $listed->items as $program) {
            $found[] = ['id' => $program->id, 'name' => $program->name, 'type' => ProgramPickWords::type($program), 'detail' => ProgramPickWords::detail($program, $this->organization->zone())];
        }

        return new Response($this->views->make('admin.picks.programs', [
            'words' => $words,
            'found' => $found,
            'more' => $listed instanceof Refusal || $listed === null ? false : $listed->nextCursor !== null,
            'refusal' => $refusal,
            'whyOff' => $allowed ? null : NoPermission::WORDS,
        ])->render(), $refusal === null ? 200 : AdminResponses::statusOf($refusal));
    }
}
