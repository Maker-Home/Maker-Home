<?php

declare(strict_types=1);

namespace App\Http\Controllers\Kit;

use App\Services\Admin\AdminFeedback;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;

/**
 * `GET /components/modal`: a sample form's own page (<x-modal-page>), which the component page opens in
 * the modal (public/assets/modal.js), so the modal can be seen in each of its states, opened, refused and
 * saved, without a sign-in and without the API. It is served where the component page is, and nowhere
 * else (routes/web/kit.php). A refusal its sending kept is drawn in it, with what was typed put back.
 */
final readonly class ShowSampleForm
{
    /**
     * @param  Factory  $views  Blade.
     * @param  AdminFeedback  $feedback  The refusal its last sending kept.
     */
    public function __construct(
        private Factory $views,
        private AdminFeedback $feedback,
    ) {}

    /**
     * The page.
     */
    public function __invoke(): View
    {
        return $this->views->make('kit.sampleForm', ['refusal' => $this->feedback->refusal()]);
    }
}
