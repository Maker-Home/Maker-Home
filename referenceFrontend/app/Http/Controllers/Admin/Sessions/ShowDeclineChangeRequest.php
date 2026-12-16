<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Sessions;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /admin/sessions/{sessionId}/change-requests/{sessionChangeRequestId}/decline`: the form that declines an
 * instructor's request to move or cancel a class (docs/design.md EVT-11), a page of its own that opens in
 * the modal over the request's page: Reason, which the instructor is told, and Decline
 * ({@see DeclineChangeRequest}). The request is read by itself (`readSessionChangeRequest`).
 */
final readonly class ShowDeclineChangeRequest
{
    /** The page's title. */
    public const string TITLE = 'Decline the request';

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  AdminResponses  $responses  The page when the API refuses.
     * @param  IdempotencyKeys  $keys  The key the form carries.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private AdminResponses $responses,
        private IdempotencyKeys $keys,
        private Factory $views,
    ) {}

    /**
     * The form.
     *
     * @param  Request  $request  The request.
     * @param  string  $sessionId  The class, from the path.
     * @param  string  $sessionChangeRequestId  The request, from the path.
     *
     * @throws NotFoundHttpException For a request of another class.
     */
    public function __invoke(Request $request, string $sessionId, string $sessionChangeRequestId): Response
    {
        $this->access->token();
        $asked = $this->pool->readSessionChangeRequest($sessionChangeRequestId)->answer();
        if ($asked instanceof Refusal) {
            return $this->responses->refusedPage($asked, 'readSessionChangeRequest', self::TITLE);
        }
        if ($asked->session->id !== $sessionId) {
            throw new NotFoundHttpException('The class has no such request.');
        }

        return new Response($this->views->make('admin.sessions.changeRequestDecline', [
            'asked' => $asked,
            'idempotencyKey' => $this->keys->forForm($request, DeclineChangeRequest::FORM),
        ])->render());
    }
}
