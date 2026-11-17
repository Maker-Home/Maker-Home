<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\MethodRequests;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\Standing;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/methodRequests/new`: ask people to save a payment method (docs/design.md PAY-49, MIG-5,
 * PAY-59, startMethodRequests). The admin finds people by name or email and by the standing of their
 * membership, as the list of people finds them (listPeople), a page at a time, ticks those to ask and
 * chooses why; the form sends the people ticked on the page. It says that each is sent the same widening
 * messages a failed payment has, and that a person already asked for the same reason is not asked again.
 * A refusal of the search is drawn in place of the people. It makes one call.
 */
final readonly class ShowStartMethodRequests
{
    /** The form's name on its page. */
    public const string FORM = 'startMethodRequests';

    /** How many people a page of the search shows. */
    public const int PAGE = 50;

    /**
     * @param  ApiClient  $api  The API.
     * @param  IdempotencyKeys  $keys  The key the form carries.
     * @param  RefusalsForPeople  $refusals  A refused search, as the page shows it.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private IdempotencyKeys $keys,
        private RefusalsForPeople $refusals,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with `search`, `standing` and the page's cursor.
     */
    public function __invoke(Request $request): Response
    {
        $search = FormInput::query($request, 'search');
        $standing = Standing::tryFrom((string) FormInput::query($request, 'standing'));
        $cursor = FormInput::query($request, 'cursor');
        $people = $this->api->listPeople(search: $search, standing: $standing, cursor: $cursor, limit: self::PAGE);

        return new Response($this->views->make('admin.money.recovery.startMethodRequests', [
            'people' => $people instanceof Refusal ? $this->refusals->forPerson($people, 'listPeople') : $people,
            'search' => $search,
            'standing' => $standing,
            'cursor' => $cursor,
            'idempotencyKey' => $this->keys->forForm($request, self::FORM),
        ])->render());
    }
}
