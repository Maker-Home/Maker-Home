<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Limits;

use App\Services\Admin\AdminFeedback;
use App\Services\Admin\OrganizationTime;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/limits/blocked/new`: the form that blocks an address or a range ({@see BlockAddress}), as a
 * page of its own, which the blocked addresses' page opens in a modal over itself. With script off it is
 * this page. After a refusal it is drawn again with the API's words and what was typed. It reads nothing
 * from the API: the API decides when the form is sent.
 */
final readonly class ShowBlockAddress
{
    /**
     * @param  Factory  $views  Blade.
     * @param  AdminFeedback  $feedback  The refusal of the form's last sending.
     * @param  OrganizationTime  $moments  The organization's time zone, which the form names.
     */
    public function __construct(
        private Factory $views,
        private AdminFeedback $feedback,
        private OrganizationTime $moments,
    ) {}

    /**
     * The page.
     */
    public function __invoke(): Response
    {
        return new Response($this->views->make('admin.limits.block', [
            'refusal' => $this->feedback->refusal(),
            'zone' => $this->moments->zone()->getName(),
        ])->render());
    }
}
