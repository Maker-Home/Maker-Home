<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Closures;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/closures`: the closures, newest first, a page at a time (listClosures, docs/design.md
 * EVT-27), as a table of From, Until, Reason and Status, each row a link to its closure. Declare a
 * closure is offered where the API says the person may declare one.
 */
final readonly class ListClosures
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $answers  The page when the API refuses.
     * @param  CurrentPerson  $person  What the person may do.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $answers,
        private CurrentPerson $person,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the cursor in its query.
     */
    public function __invoke(Request $request): Response
    {
        $closures = $this->api->listClosures(cursor: FormInput::query($request, 'cursor'));
        if ($closures instanceof Refusal) {
            return $this->answers->refusedPage($closures, 'listClosures', 'Closures');
        }

        return new Response($this->views->make('admin.closures.index', [
            'closures' => $closures,
            'mayDeclare' => $this->person->holds(PermissionKey::EventsClosureDeclare),
        ])->render());
    }
}
