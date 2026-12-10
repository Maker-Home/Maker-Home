<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Plugins;

use App\Services\Admin\AdminFeedback;
use App\Services\Admin\FormOutcome;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;

/**
 * `GET /admin/plugins/{pluginId}/connect`: the step between Connect and the company (docs/design.md INT-17,
 * W-148): the link to the address where the admin grants access, which Connect kept for this page alone
 * ({@see ConnectPlugin}). A page's policy lets a form lead only to this frontend, and a link may lead
 * anywhere, so the admin follows it. Opened again, or without Connect, it leads back to the plugin's page.
 * It calls nothing.
 */
final readonly class ShowPluginConnecting
{
    /**
     * @param  AdminFeedback  $feedback  The address Connect kept.
     * @param  FormOutcome  $outcome  Back to the plugin's page where none was kept.
     * @param  Factory  $views  Blade.
     * @param  UrlGenerator  $urls  The pages' addresses.
     */
    public function __construct(
        private AdminFeedback $feedback,
        private FormOutcome $outcome,
        private Factory $views,
        private UrlGenerator $urls,
    ) {}

    /**
     * The page.
     *
     * @param  string  $pluginId  The installed plugin's id.
     */
    public function __invoke(string $pluginId): Response|RedirectResponse
    {
        $kept = $this->feedback->kept(ConnectPlugin::KEPT);
        $address = $kept['address'] ?? null;
        if ($address === null || ($kept['pluginId'] ?? null) !== $pluginId || ! str_starts_with($address, 'https://')) {
            return $this->outcome->to($this->urls->route('admin.plugins.show', ['pluginId' => $pluginId]));
        }

        return new Response($this->views->make('admin.plugins.connecting', [
            'address' => $address,
            'back' => $this->urls->route('admin.plugins.show', ['pluginId' => $pluginId]),
        ])->render());
    }
}
