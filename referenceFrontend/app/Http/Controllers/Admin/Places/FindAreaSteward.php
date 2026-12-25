<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Places;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Enums\PageReason;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\AreaStewardRoles;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\RespondsWith;
use App\Support\Kit\Combobox;
use App\Support\Search\TypedWords;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/areas/{placeId}/stewards/new`, and the same by POST: the form Add steward, from the Stewards
 * card of an area's page, which the card opens in a modal: the Role to give and the Person (ACC-29, PRM-5).
 *
 * The roles offered are those that hold a permission a holding limited to an area can carry, each with
 * what it lets a steward do there in the Roles page's words. The Person is the kit's combobox as a value of
 * the form, whose source is this page: a search of the roll by the words of a name or an email address, ten
 * at a time by its own cursor, only once enough is typed. With script the combobox asks it by POST and
 * picks a row into the form; with script off Search opens it by GET with the whole form, and it draws the
 * form again with the people found under the box, each with Add. The area is read with the search, for its
 * name. The form carries an idempotency key, the one it last sent where that sending's outcome is not
 * known, so a second press of Add gives the role once (API-4).
 */
#[RespondsWith(PageReason::ScriptCall)]
final readonly class FindAreaSteward
{
    /** The page's title. */
    public const string TITLE = 'Add steward';

    /** The query's name of the search's cursor. */
    public const string CURSOR = 'cursor';

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  AreaStewardRoles  $roles  The roles a steward can be given.
     * @param  RefusalsForPeople  $refusals  A refused search as the page shows it.
     * @param  AdminResponses  $pages  The page when the API refuses the area or the roles.
     * @param  IdempotencyKeys  $keys  The form's idempotency key.
     */
    public function __construct(
        private ApiPool $pool,
        private CurrentPerson $access,
        private AreaStewardRoles $roles,
        private RefusalsForPeople $refusals,
        private AdminResponses $pages,
        private Factory $views,
        private IdempotencyKeys $keys,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the words and the cursor in its query, or the words in its body for a POST.
     */
    public function __invoke(Request $request): Response
    {
        $this->access->token();
        $placeId = PlaceType::requiredId($request);
        $words = TypedWords::sent($request);
        $read = $this->pool->readArea($placeId);
        $this->roles->askRoles();
        $asked = $words->askable() ? $this->pool->listPeople($words->text, cursor: FormInput::query($request, self::CURSOR), limit: Combobox::ROWS, returnTotalSize: true) : null;
        $area = $read->answer();
        if ($area instanceof Refusal) {
            return $this->pages->refusedPage($area, 'readArea', self::TITLE);
        }
        $roles = $this->roles->roles();
        if ($roles instanceof Refusal) {
            return $this->pages->refusedPage($roles, 'listRoles', self::TITLE);
        }
        $found = $asked?->answer();
        $refusal = $found instanceof Refusal ? $this->refusals->forPerson($found, 'listPeople') : null;

        return new Response($this->views->make('admin.places.findSteward', [
            'areaName' => $area->name,
            'placeId' => $placeId,
            'roles' => $roles['roles'] ?? [],
            'powers' => $roles['powers'] ?? [],
            'words' => $words->text,
            'found' => $found instanceof Refusal ? null : $found,
            'refusal' => $refusal,
            'idempotencyKey' => $this->keys->forForm($request, AddAreaSteward::FORM),
        ])->render(), $refusal === null ? 200 : AdminResponses::statusOf($refusal));
    }
}
