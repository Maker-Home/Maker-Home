<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Limits;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/limits/blocked`: the addresses and ranges every request from which is refused
 * (docs/design.md SEC-7, SEC-29), a page at a time, with the way to lift each and, for a person the API
 * says may block one, the link that opens the form that does ({@see ShowBlockAddress}) in a modal.
 */
final readonly class ListBlockedAddresses
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $answers  The page when the API refuses.
     * @param  Factory  $views  Blade.
     * @param  CurrentPerson  $permissions  Whether to offer blocking one.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $answers,
        private Factory $views,
        private CurrentPerson $permissions,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the list's cursor in its query.
     */
    public function __invoke(Request $request): Response
    {
        $blocked = $this->api->listBlockedAddresses(FormInput::query($request, 'cursor'));
        if ($blocked instanceof Refusal) {
            return $this->answers->refusedPage($blocked, 'listBlockedAddresses', 'Blocked IP addresses');
        }

        return new Response($this->views->make('admin.limits.blocked', ['blocked' => $blocked, 'mayBlock' => $this->permissions->holds(PermissionKey::SystemAddressBlock)])->render());
    }
}
