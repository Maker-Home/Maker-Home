<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Home;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Services\Api\RefusalsForPeople;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/**
 * `GET /admin`: the home of the person's roles (docs/design.md QUE-1): the queues given to a role they
 * hold, each with how many items are in it now (listQueues), paged by the API's cursor. The queues are
 * always asked for: whether a person works a queue is a relationship the API answers from the queue's
 * roles (D155), not a permission a role lists, so the home cannot know beforehand. A person the API
 * answers with no queue, or refuses as holding no permission for it, is told that no queue is given to
 * a role they hold; any other refusal is shown in the API's words.
 */
final readonly class ShowHome
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  RefusalsForPeople  $refusals  Makes a refusal fit to show.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private RefusalsForPeople $refusals,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the list's cursor in its query.
     */
    public function __invoke(Request $request): View
    {
        $cursor = $request->query('cursor');
        $cursor = is_string($cursor) && $cursor !== '' ? $cursor : null;
        $queues = $this->api->listQueues($cursor);
        if ($queues instanceof Refusal && $queues->error->code === RefusalCode::PermissionMissing->value) {
            $this->refusals->forPerson($queues, 'listQueues');

            return $this->views->make('admin.home.index', ['queues' => null, 'refusal' => null, 'cursor' => $cursor]);
        }
        if ($queues instanceof Refusal) {
            return $this->views->make('admin.home.index', ['queues' => null, 'refusal' => $this->refusals->forPerson($queues, 'listQueues'), 'cursor' => $cursor]);
        }

        return $this->views->make('admin.home.index', ['queues' => $queues, 'refusal' => null, 'cursor' => $cursor]);
    }
}
