<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hooks;

use App\Services\Admin\AdminFeedback;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;

/**
 * The form for a new outgoing webhook subscription (docs/design.md INT-8): its address, the hooks of
 * the catalogue it is sent, and whether it carries personal data. Sending it asks for a reauthentication, and
 * the API refuses it to a person who may not manage subscriptions, in its own words.
 */
final readonly class ShowNewWebhookSubscription
{
    /**
     * @param  Factory  $views  Blade.
     * @param  AdminFeedback  $feedback  What the last try said.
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
        return $this->views->make('admin.hooks.new', ['refusal' => $this->feedback->refusal()]);
    }
}
