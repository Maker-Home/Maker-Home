<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Limits;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\FormFaults;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/limits/blocked`: the addresses and ranges every request from which is refused
 * (docs/design.md SEC-7, SEC-29), a page at a time, with the way to lift each and, for a person who
 * may block one, the link that opens the form that does ({@see ShowBlockAddress}) in a modal. A refused
 * Unblock is drawn in a line under its row.
 */
final readonly class ListBlockedAddresses
{
    /**
     * The name of the form of a block's Unblock, by the block, whose refusal its row draws.
     *
     * @param  string  $blockedAddressId  The block's id.
     */
    public static function unblockForm(string $blockedAddressId): string
    {
        return 'unblock-'.$blockedAddressId;
    }

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  AdminResponses  $responses  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private AdminResponses $responses,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the list's cursor in its query.
     */
    public function __invoke(Request $request): Response
    {
        $this->access->token();
        $blocked = $this->pool->listBlockedAddresses(FormInput::query($request, 'cursor'), returnTotalSize: true)->answer();
        if ($blocked instanceof Refusal) {
            return $this->responses->refusedPage($blocked, 'listBlockedAddresses', 'Blocked IP addresses');
        }

        return new Response($this->views->make('admin.limits.blocked', ['blocked' => $blocked, 'faults' => FormFaults::fromSession($request->session())])->render());
    }
}
