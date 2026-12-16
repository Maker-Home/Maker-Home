<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Picks;

use App\ApiClient\Refusal;
use App\Enums\PageReason;
use App\Services\Admin\GlobalAdminHolders;
use App\Support\Admin\RespondsWith;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET|POST /admin/picks/global-admins`: the system admins whose name holds the words searched for, for the line
 * of pills of who has command-line access to the server (docs/design.md PRM-8): every holder of the global
 * admin permission, read as the card reads them ({@see GlobalAdminHolders}), searched by name here, since the
 * list takes no words ({@see PickSearch}). Nobody else is offered.
 */
#[RespondsWith(PageReason::ScriptCall)]
final readonly class SearchGlobalAdmins
{
    /**
     * @param  GlobalAdminHolders  $holders  Who holds the global admin permission.
     * @param  PickSearch  $search  The page.
     */
    public function __construct(
        private GlobalAdminHolders $holders,
        private PickSearch $search,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the words in its query.
     */
    public function __invoke(Request $request): Response
    {
        return $this->search->page($request, 'Add a system admin', ['listPermissionHolders'], function (string $words): array|Refusal {
            $holders = $this->holders->every();
            if ($holders instanceof Refusal) {
                return $holders;
            }
            $things = [];
            foreach ($holders as $holder) {
                $things[$holder->person->id] = ['id' => $holder->person->id, 'name' => $holder->person->name, 'type' => null];
            }

            return PickSearch::matching(array_values($things), $words);
        }, 'listPermissionHolders');
    }
}
