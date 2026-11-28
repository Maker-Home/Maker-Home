<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\Services\Admin\CurrentPerson;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\Steps;
use App\Support\Kit\NoPermission;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/**
 * `GET /admin/people/new`: a new person's page, with no sign-in (docs/design.md MEM-1, MEM-20, D317): the
 * person's page empty (admin/people/create.blade.php, whose one section is the person's Details section with
 * no person), which the list's New person leads to, with Back alone to the list, Create where Save stands,
 * and no More and no Discard. Its form is sent as a page, and Create leads to the new person's page. Without
 * the permission to make a person its fields and Create are drawn disabled with the kit's sentence
 * ({@see NoPermission}); the API still decides when the form is sent. The form carries an idempotency key
 * ({@see IdempotencyKeys}), the one it last sent where that sending's outcome is not known, so a second
 * press makes no second person (API-4).
 */
final readonly class ShowCreatePerson
{
    /**
     * @param  Factory  $views  Blade.
     * @param  IdempotencyKeys  $keys  The form's idempotency key.
     * @param  CurrentPerson  $access  Whether the person may call `createPerson`.
     * @param  UrlGenerator  $urls  The list, which Back leads to.
     */
    public function __construct(private Factory $views, private IdempotencyKeys $keys, private CurrentPerson $access, private UrlGenerator $urls) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the form's last sending left.
     */
    public function __invoke(Request $request): View
    {
        return $this->views->make('admin.people.create', [
            'steps' => Steps::backAlone($this->urls->route(PeopleList::ROUTE), 'People'),
            'saveWhyOff' => $this->access->mayCall('createPerson') ? null : NoPermission::WORDS,
            'idempotencyKey' => $this->keys->forForm($request, CreatePerson::FORM),
        ]);
    }
}
