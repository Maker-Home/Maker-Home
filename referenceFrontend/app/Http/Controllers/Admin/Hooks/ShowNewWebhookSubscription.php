<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hooks;

use App\Services\Admin\AdminFeedback;
use App\Services\Admin\CurrentPerson;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;

/**
 * `GET /admin/webhooks/new`: the form for a new outgoing webhook subscription (docs/design.md INT-8): its
 * address and the hooks of the catalogue it is sent. It is a form's own page, which Add a webhook on the
 * list opens in a modal ({@see AddWebhookSubscription} sends it). Sending it asks for a reauthentication. Its
 * fields and its button are drawn disabled with the kit's words for a person who may not add a subscription;
 * the API still decides.
 */
final readonly class ShowNewWebhookSubscription
{
    /**
     * @param  Factory  $views  Blade.
     * @param  AdminFeedback  $feedback  What the last try said.
     * @param  CurrentPerson  $person  Whether the person may add a subscription.
     */
    public function __construct(
        private Factory $views,
        private AdminFeedback $feedback,
        private CurrentPerson $person,
    ) {}

    /**
     * The page.
     */
    public function __invoke(): View
    {
        return $this->views->make('admin.hooks.new', [
            'refusal' => $this->feedback->refusal(),
            'fieldsOpen' => $this->person->mayCall('addWebhookSubscription'),
        ]);
    }
}
