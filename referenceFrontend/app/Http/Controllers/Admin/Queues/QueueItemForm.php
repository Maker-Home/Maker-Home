<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Queues;

use App\ApiClient\QueueKey;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * What the forms on one queue item share: the queue the path names, the name each form has on the
 * page, and the queue's page to go back to, with the assignee, the order and the page of the list it was
 * shown with. An item a form answered for may have left that page meanwhile (resolved by another, or its
 * fact changed): the page then shows the answer above the list ({@see itemOf()}).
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
     * @param  string  $action  `row`, the form of the row's acts, which assigns, unassigns and resolves, or `note`.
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
        return $form !== null && preg_match('/^(?:row|note)-(.+)$/', $form, $parts) === 1 ? $parts[1] : null;
    }

    /**
     * The queue's page, with the assignee, the order and the list's cursor the form was sent from, as the
     * page's own reader takes them, which drops a value the list does not allow.
     *
     * @param  Request  $request  The form's request.
     * @param  QueueKey  $queue  The queue.
     */
    public function backTo(Request $request, QueueKey $queue): string
    {
        return $this->urls->route('admin.queues.show', ['queueKey' => $queue->value, ...self::kept($request->all())]);
    }

    /**
     * Of some fields, those of the list's address an item's form carries back, each a text that is not empty.
     *
     * @param  array<array-key, mixed>  $fields  The fields, as a request or a query holds them.
     * @return array<string, string>
     */
    public static function kept(array $fields): array
    {
        $kept = [];
        foreach (QueueItemsList::KEPT as $field) {
            $value = $fields[$field] ?? null;
            if (is_string($value) && $value !== '' && mb_strlen($value) <= 1000) {
                $kept[$field] = $value;
            }
        }

        return $kept;
    }
}
