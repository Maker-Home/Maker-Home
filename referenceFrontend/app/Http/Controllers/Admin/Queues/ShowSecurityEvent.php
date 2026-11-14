<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Queues;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/queues/securityEvents/events/{securityEventId}`: one item of the security events queue as
 * a person reads it to act (docs/design.md SEC-28, QUE-2, W-62 step 2, readSecurityEvent): what was
 * refused, the limit's class and what it counts, the subject, how many times and from when to when. It
 * is where a security events item leads, since the rate limits list only who is over a limit now. A
 * holder of the blocked addresses is led to them, where an address is blocked. The subject is shown as the
 * API gives it, which for a count kept for a sign-in address is a keyed fingerprint and never the address.
 */
final readonly class ShowSecurityEvent
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  AdminAnswers  $pages  The page for a refusal.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private AdminAnswers $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  string  $securityEventId  The item's id, from the path.
     */
    public function __invoke(string $securityEventId): Response
    {
        $event = $this->api->readSecurityEvent($securityEventId);
        if ($event instanceof Refusal) {
            return $this->pages->refusedPage($event, 'readSecurityEvent', 'Security event');
        }

        return new Response($this->views->make('admin.queues.securityEvent', [
            'event' => $event,
            'mayBlock' => $this->access->holds(PermissionKey::SystemAddressBlock),
        ])->render());
    }
}
