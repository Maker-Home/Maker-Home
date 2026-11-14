<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Queues;

use App\ApiClient\QueueKey;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * What the forms on one queue item share: the queue the path names, the name each form has on the
 * page, and the queue's page to go back to, with the taken filter and the page of the list it was shown
 * with. An item a form answered for may have left that page meanwhile (taken by another, or its fact
 * changed): the page then shows the answer above the list ({@see itemOf()}).
 */
final readonly class QueueItemForm
{
    /**
     * @param  UrlGenerator  $urls  The queue's page.
     */
    public function __construct(private UrlGenerator $urls) {}

    /**
     * The queue a path's key names.
     *
     * @param  string  $queueKey  The key, from the path.
     *
     * @throws NotFoundHttpException For a key that is no queue's.
     */
    public function queue(string $queueKey): QueueKey
    {
        return QueueKey::tryFrom($queueKey) ?? throw new NotFoundHttpException;
    }

    /**
     * The name on the page of one item's form.
     *
     * @param  string  $action  `take`, `release` or `note`.
     * @param  string  $queueItemId  The item's id.
     */
    public static function name(string $action, string $queueItemId): string
    {
        return $action.'-'.$queueItemId;
    }

    /**
     * The item a form's name on the page is about.
     *
     * @param  ?string  $form  The form's name, as a refusal flashed it.
     * @return ?string Null where it is no item form's name.
     */
    public static function itemOf(?string $form): ?string
    {
        return $form !== null && preg_match('/^(?:take|release|note)-(.+)$/', $form, $parts) === 1 ? $parts[1] : null;
    }

    /**
     * The queue's page, with the taken filter and the list's cursor the form was sent from.
     *
     * @param  Request  $request  The form's request.
     * @param  QueueKey  $queue  The queue.
     */
    public function backTo(Request $request, QueueKey $queue): string
    {
        $taken = $request->input('taken');
        $cursor = $request->input('cursor');
        $query = is_string($taken) && array_key_exists($taken, ShowQueue::TAKEN) ? ['taken' => $taken] : [];
        if (is_string($cursor) && $cursor !== '') {
            $query['cursor'] = $cursor;
        }

        return $this->urls->route('admin.queues.show', ['queueKey' => $queue->value, ...$query]);
    }
}
