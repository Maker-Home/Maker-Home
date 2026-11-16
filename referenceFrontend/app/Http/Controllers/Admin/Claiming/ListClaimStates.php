<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Claiming;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/claiming`: the Claiming page (docs/design.md MIG-4, W-72): a page of the API's list of the
 * people the move brought, oldest record first, each with where they stand in claiming their record.
 * Start a run, and a row's button that sends one person the link, are drawn where the person may send
 * invitations; each row's form carries an idempotency key of its own.
 */
final readonly class ListClaimStates
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  IdempotencyKeys  $keys  Each row's idempotency key.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private AdminAnswers $pages,
        private IdempotencyKeys $keys,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the page's cursor.
     */
    public function __invoke(Request $request): Response
    {
        $cursor = FormInput::query($request, 'cursor');
        $states = $this->api->listClaimStates($cursor);
        if ($states instanceof Refusal) {
            return $this->pages->refusedPage($states, 'listClaimStates', 'Claiming');
        }
        $mayInvite = $this->access->holds(PermissionKey::MembersClaimInvite);
        $keys = [];
        if ($mayInvite) {
            foreach ($states->items as $entry) {
                $keys[$entry->person->id] = $this->keys->forForm($request, SendClaimInvitation::FORM);
            }
        }

        return new Response($this->views->make('admin.claiming.index', [
            'states' => $states,
            'cursor' => $cursor,
            'mayInvite' => $mayInvite,
            'keys' => $keys,
        ])->render());
    }
}
