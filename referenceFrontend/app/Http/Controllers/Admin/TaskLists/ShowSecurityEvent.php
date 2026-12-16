<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\TaskLists;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\Lists\OpenedFrom;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/task-lists/security-events/events/{securityEventId}`: one task of the security events task list as
 * a person reads it to act (docs/design.md SEC-28, QUE-2, W-62 step 2, readSecurityEvent): what was
 * refused, the limit's class and what it counts, the subject, how many times and from when to when. It
 * is where a security events task leads, since the rate limits list only who is over a limit now. A
 * holder of the blocked addresses is led to them, where an address is blocked. The subject is shown as the
 * API gives it, which for a count kept for a sign-in address is a keyed fingerprint and never the address.
 */
final readonly class ShowSecurityEvent
{
    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  AdminResponses  $pages  The page for a refusal.
     * @param  Factory  $views  Blade.
     * @param  UrlGenerator  $urls  The task list's page, for Back alone.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private AdminResponses $pages,
        private Factory $views,
        private UrlGenerator $urls,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the address it was opened from in `from`.
     * @param  string  $securityEventId  The task's id, from the path.
     */
    public function __invoke(Request $request, string $securityEventId): Response|RedirectResponse
    {
        $opened = OpenedFrom::redirect($request);
        if ($opened !== null) {
            return $opened;
        }
        $this->access->token();
        $event = $this->pool->readSecurityEvent($securityEventId)->answer();
        if ($event instanceof Refusal) {
            return $this->pages->refusedPage($event, 'readSecurityEvent', 'Security event');
        }

        return new Response($this->views->make('admin.taskLists.securityEvent', [
            'event' => $event,
            'steps' => OpenedFrom::backAlone($request, $this->urls->route('admin.taskLists.show', ['taskListKey' => 'securityEvents']), 'Security events'),
        ])->render());
    }
}
