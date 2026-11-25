<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Queues;

use App\ApiClient\ApiClient;
use App\ApiClient\Queue;
use App\ApiClient\QueueKey;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Services\Api\RefusalsForPeople;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/queues`: every queue there is, each with how many roles it is given to and where it posts
 * (docs/design.md QUE-3, QUE-4, readQueue), leading to its settings. The queues are the catalogue's queue
 * keys, so a holder of the manage permission who works no queue still reaches every queue's settings.
 * A key the server answers as not found, or refuses at the records, is a queue no part of it declares yet
 * or one the person does not reach, and is not listed; a queue the API refuses otherwise shows its refusal in its place. A queue's settings open in a modal
 * over the list, and their save redraws the list in place ({@see LIST}).
 */
final readonly class ListQueueSettings
{
    /** The part that holds the list of queues, which a save of a queue's settings redraws. */
    public const string LIST = 'queuesList';

    /**
     * @param  ApiClient  $api  The API.
     * @param  RefusalsForPeople  $refusals  Makes a queue's refusal fit to show.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private RefusalsForPeople $refusals,
        private Factory $views,
    ) {}

    /**
     * The page.
     */
    public function __invoke(): Response
    {
        $queues = [];
        foreach (QueueKey::cases() as $key) {
            $queue = $this->api->readQueue($key);
            if ($queue instanceof Refusal && in_array($queue->error->code, [RefusalCode::NotFound->value, RefusalCode::PermissionMissing->value], true)) {
                continue;
            }
            $queues[$key->value] = $queue instanceof Queue ? $queue : $this->refusals->forPerson($queue, 'readQueue');
        }

        return new Response($this->views->make('admin.queues.index', ['queues' => $queues])->render());
    }
}
