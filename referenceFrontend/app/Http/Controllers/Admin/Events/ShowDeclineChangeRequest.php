<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Events\ChangeRequestReader;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /admin/events/{eventId}/changeRequests/{eventChangeRequestId}/decline`: the form that declines an
 * instructor's request to move or cancel a class (docs/design.md EVT-11), a page of its own that opens in
 * the modal over the request's page: Reason, which the instructor is told, and Decline
 * ({@see DeclineChangeRequest}).
 */
final readonly class ShowDeclineChangeRequest
{
    /** The page's title. */
    public const string TITLE = 'Decline the request';

    /**
     * @param  ChangeRequestReader  $requests  The request.
     * @param  AdminAnswers  $answers  The page when the API refuses.
     * @param  IdempotencyKeys  $keys  The key the form carries.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ChangeRequestReader $requests,
        private AdminAnswers $answers,
        private IdempotencyKeys $keys,
        private Factory $views,
    ) {}

    /**
     * The form.
     *
     * @param  Request  $request  The request.
     * @param  string  $eventId  The class, from the path.
     * @param  string  $eventChangeRequestId  The request, from the path.
     *
     * @throws NotFoundHttpException For a request the class does not have.
     */
    public function __invoke(Request $request, string $eventId, string $eventChangeRequestId): Response
    {
        $asked = $this->requests->find($eventId, $eventChangeRequestId);
        if ($asked instanceof Refusal) {
            return $this->answers->refusedPage($asked, 'listEventChangeRequests', self::TITLE);
        }
        if ($asked === null) {
            throw new NotFoundHttpException('The class has no such request.');
        }

        return new Response($this->views->make('admin.events.changeRequestDecline', [
            'asked' => $asked,
            'idempotencyKey' => $this->keys->forForm($request, DeclineChangeRequest::FORM),
        ])->render());
    }
}
