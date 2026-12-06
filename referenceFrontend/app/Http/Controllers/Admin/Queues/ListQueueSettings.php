<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Queues;

use App\ApiClient\ApiPool;
use App\ApiClient\PendingCall;
use App\ApiClient\Queue;
use App\ApiClient\QueueKey;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/queues`: every queue there is, each with how many roles it is given to and where it posts
 * (docs/design.md QUE-3, QUE-4, readQueue), leading to its settings. The queues are the catalogue's queue
 * keys, so a holder of the manage permission who works no queue still reaches every queue's settings.
 * A key the server answers as not found, or refuses at the records, is a queue no part of it declares yet
 * or one the person does not reach, and is not listed; a queue the API refuses otherwise shows its refusal in its place. Where the
 * person reaches no queue and the API refused at least one for a missing permission, the page is the one refused page,
 * which says what the page is and the permission missing, as every refused list does. A queue's settings open in a modal
 * over the list, and their save redraws the list in place ({@see LIST}).
 */
final readonly class ListQueueSettings
{
    /** The part that holds the list of queues, which a save of a queue's settings redraws. */
    public const string LIST = 'queuesList';

    /** The page's title. */
    public const string TITLE = 'Needs Attention';

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  RefusalsForPeople  $refusals  Makes a queue's refusal fit to show.
     * @param  AdminAnswers  $answers  The refused page.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private RefusalsForPeople $refusals,
        private AdminAnswers $answers,
        private Factory $views,
    ) {}

    /**
     * The page.
     */
    public function __invoke(): Response
    {
        $this->access->token();
        // Every queue is read in one round, with the organization.
        $asked = array_map(fn (QueueKey $key): PendingCall => $this->pool->readQueue($key), QueueKey::cases());
        $this->pool->send();
        $queues = [];
        $missing = null;
        foreach (QueueKey::cases() as $index => $key) {
            $queue = $asked[$index]->answer();
            if ($queue instanceof Refusal && $queue->error->code === RefusalCode::PermissionMissing->value) {
                $missing ??= $queue;

                continue;
            }
            if ($queue instanceof Refusal && $queue->error->code === RefusalCode::NotFound->value) {
                continue;
            }
            $queues[$key->value] = $queue instanceof Queue ? $queue : $this->refusals->forPerson($queue, 'readQueue');
        }
        if ($queues === [] && $missing !== null) {
            return $this->answers->refusedPage($missing, 'readQueue', self::TITLE);
        }

        return new Response($this->views->make('admin.queues.index', ['queues' => $queues])->render());
    }
}
