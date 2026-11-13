<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Queues;

use App\ApiClient\ApiClient;
use App\ApiClient\QueueKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminPages;
use App\Services\Admin\CurrentPerson;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /admin/queues/{queueKey}`: a queue's items (docs/design.md QUE-2, listQueueItems), each with the
 * record it is about, since when, who took it and its notes, with taking, letting go and adding a note.
 * The list pages by the API's cursor and can be narrowed to items taken or not. An item leaves when its
 * fact changes, so there is nothing here to tick off.
 */
final readonly class ShowQueue
{
    /** The query's values for the taken filter, and what each asks the API. */
    public const array TAKEN = ['yes' => true, 'no' => false];

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  Who the person is, to offer letting go of what they took.
     * @param  AdminPages  $pages  The page for a refusal.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private AdminPages $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the filter and the cursor in its query.
     * @param  string  $queueKey  The queue's key, from the path.
     *
     * @throws NotFoundHttpException For a key that is no queue's.
     */
    public function __invoke(Request $request, string $queueKey): Response
    {
        $queue = QueueKey::tryFrom($queueKey) ?? throw new NotFoundHttpException;
        $takenFilter = $request->query('taken');
        $takenFilter = is_string($takenFilter) && array_key_exists($takenFilter, self::TAKEN) ? $takenFilter : null;
        $cursor = $request->query('cursor');
        $cursor = is_string($cursor) && $cursor !== '' ? $cursor : null;
        $items = $this->api->listQueueItems($queue, $takenFilter === null ? null : self::TAKEN[$takenFilter], $cursor);
        if ($items instanceof Refusal) {
            return $this->pages->refused($items, 'listQueueItems', 'Queue');
        }

        return new Response($this->views->make('admin.queues.show', [
            'queue' => $queue,
            'items' => $items,
            'takenFilter' => $takenFilter,
            'cursor' => $cursor,
            'personId' => $this->access->id(),
        ])->render());
    }
}
