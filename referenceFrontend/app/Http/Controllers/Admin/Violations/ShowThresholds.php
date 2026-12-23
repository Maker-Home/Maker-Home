<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Violations;

use App\ApiClient\Setting;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/violation-types/thresholds`: the form of the two thresholds of points, which the Violation
 * types page opens in a modal and which is a page of its own with script off (VIO-1, OPS-9).
 *
 * Each field is filled in from its setting with its version tag. A refused read of either is drawn in the
 * form's place, which then has no field.
 */
final readonly class ShowThresholds
{
    /** The form's title. */
    public const string TITLE = 'Thresholds';

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ViolationThresholds  $thresholds  The two settings.
     * @param  OrganizationTime  $time  The organization, read with them for the page's frame.
     */
    public function __construct(
        private CurrentPerson $access,
        private ViolationThresholds $thresholds,
        private OrganizationTime $time,
        private Factory $views,
    ) {}

    /**
     * The page.
     */
    public function __invoke(): Response
    {
        $this->access->token();
        $this->thresholds->ask();
        $this->time->ask();
        $suspend = $this->thresholds->suspend();
        $end = $this->thresholds->end();
        $refused = match (true) {
            $suspend instanceof ShownRefusal => $suspend,
            $end instanceof ShownRefusal => $end,
            default => null,
        };

        return new Response($this->views->make('admin.violations.thresholds', [
            'suspend' => $suspend instanceof Setting ? $suspend : null,
            'end' => $end instanceof Setting ? $end : null,
            'readRefused' => $refused,
        ])->render());
    }
}
