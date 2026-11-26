<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Closures;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\Closures\ClosurePermission;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/closures`: the closures, newest first, a page at a time (listClosures, docs/design.md
 * EVT-27), as a table of From, Until, Reason and Status, each row a link to its closure. Declare a
 * closure is drawn disabled where the person may not declare one ({@see ClosurePermission}).
 */
final readonly class ListClosures
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $answers  The page when the API refuses.
     * @param  ClosurePermission  $permission  Whether the person may declare one.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $answers,
        private ClosurePermission $permission,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the cursor in its query.
     */
    public function __invoke(Request $request): Response
    {
        $closures = $this->api->listClosures(cursor: FormInput::query($request, 'cursor'), returnTotalSize: true);
        if ($closures instanceof Refusal) {
            return $this->answers->refusedPage($closures, 'listClosures', 'Closures');
        }

        return new Response($this->views->make('admin.closures.index', [
            'closures' => $closures,
            'declareRefused' => $this->permission->refused('declareClosure'),
        ])->render());
    }
}
