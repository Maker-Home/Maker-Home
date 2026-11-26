<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Notifications;

use App\ApiClient\ApiClient;
use App\ApiClient\NotificationList;
use App\Services\Admin\IntegrationScreenAnswers;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The catalogue of notifications (docs/design.md NTF-1, MSG-2), by `listNotifications`, a page at a
 * time: each with the hook that triggers it, who is told, the channels it may use, when it goes and
 * whether the person can turn it off.
 */
final readonly class ShowNotifications
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  Factory  $views  Blade.
     * @param  IntegrationScreenAnswers  $answers  A refused read as a page.
     * @param  UrlGenerator  $urls  The pages' addresses.
     */
    public function __construct(
        private ApiClient $api,
        private Factory $views,
        private IntegrationScreenAnswers $answers,
        private UrlGenerator $urls,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with `cursor` in its query.
     */
    public function __invoke(Request $request): View|Response|RedirectResponse
    {
        $answer = $this->api->listNotifications(FormInput::query($request, 'cursor'), returnTotalSize: true);
        if (! $answer instanceof NotificationList) {
            return $this->answers->unreadable($answer, 'listNotifications', 'Notifications');
        }

        return $this->views->make('admin.notifications.index', [
            'notifications' => $answer->items,
            'listPage' => $answer,
            'firstPage' => $this->urls->route('admin.notifications'),
            'previousPage' => $answer->previousCursor === null ? null : $this->urls->route('admin.notifications', ['cursor' => $answer->previousCursor]),
            'nextPage' => $answer->nextCursor === null ? null : $this->urls->route('admin.notifications', ['cursor' => $answer->nextCursor]),
        ]);
    }
}
