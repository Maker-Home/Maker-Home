<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Limits;

use App\Services\Admin\AdminFeedback;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/limits/blocked/new`: the form that blocks an address or a range, as a page of its own, which
 * the blocked addresses' page opens in a modal over itself (SEC-7, SEC-29).
 *
 * With script off it is this page. After a refusal it is drawn again with the API's words and what was
 * typed. It reads nothing from the API: the API decides when the form is sent. The form carries an
 * idempotency key, the one it last sent where that sending's outcome is not known, so a second press blocks
 * once (API-4).
 */
final readonly class ShowBlockAddress
{
    /**
     * @param  AdminFeedback  $feedback  The refusal of the form's last sending.
     * @param  OrganizationTime  $moments  The organization's time zone, which the form names.
     * @param  IdempotencyKeys  $keys  The form's idempotency key.
     */
    public function __construct(
        private Factory $views,
        private AdminFeedback $feedback,
        private OrganizationTime $moments,
        private IdempotencyKeys $keys,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the form's last sending left.
     */
    public function __invoke(Request $request): Response
    {
        return new Response($this->views->make('admin.limits.block', [
            'refusal' => $this->feedback->refusal(),
            'zone' => $this->moments->zone()->getName(),
            'idempotencyKey' => $this->keys->forForm($request, null),
        ])->render());
    }
}
