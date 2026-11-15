<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Courses;

use App\Services\Admin\OrganizationTime;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/**
 * `GET /admin/courses/new`: the form for a new course (docs/design.md EVT-1, EVT-5), its own page, which
 * the list opens in a modal. Its prices are typed in the organization's currency, as readOrganization
 * answers it. Whether the person may make one is the API's answer when the form is sent. The form carries
 * an idempotency key ({@see IdempotencyKeys}), the one it last sent where that sending's outcome is not
 * known, so a second press makes no second course (API-4).
 */
final readonly class ShowCreateCourse
{
    /**
     * @param  Factory  $views  Blade.
     * @param  IdempotencyKeys  $keys  The form's idempotency key.
     * @param  OrganizationTime  $organization  The organization's currency.
     */
    public function __construct(
        private Factory $views,
        private IdempotencyKeys $keys,
        private OrganizationTime $organization,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the form's last sending left.
     */
    public function __invoke(Request $request): View
    {
        return $this->views->make('admin.courses.create', [
            'idempotencyKey' => $this->keys->forForm($request, CreateCourse::FORM),
            'currency' => $this->organization->organization()->currency ?? '',
        ]);
    }
}
