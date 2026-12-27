<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Lists;

use App\ApiClient\Refusal;
use App\ApiClient\SinglePurposeLinkType;
use App\Services\Api\RefusalsForPeople;
use App\Services\Links\LinkApi;
use App\Services\Links\LinkTokens;
use App\Support\Admin\FormFaults;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;
use Psr\Clock\ClockInterface;

/**
 * `GET /lists/addresses/{addressId}`: the page the link in a mailing list's email opens to choose what an address
 * is sent, for a person who need not be signed in (MSG-5, SEC-32).
 *
 * It reads, with the link's token and never a signed-in person's, the address, whether it left every list, and each
 * list that concerns it with whether it is sent it (`listAddressSubscriptions`), one call, a page that holds every list. It shows the address and
 * nothing of any person: a box for each list, ticked for the ones it gets, saved by one button, and Leave every
 * list, one press. Where this browser holds no token for the address, or the API does not take it, it says to open
 * the link from the email again.
 */
final readonly class ShowAddressSubscriptions
{
    /** The most lists one page holds: as many as there can be, so the page draws them all. */
    public const int MOST_LISTS = 200;

    /** The page's title. */
    public const string TITLE = 'Your mailing lists';

    /** The name of the page's forms, for a refusal shown above them, inside the card. */
    public const string FORM = 'addressSubscriptions';

    /**
     * The card "What this address gets", a part of the page (public/assets/parts.js) that Save my choices
     * and Leave every list redraw in place.
     */
    public const string PART = 'addressListsCard';

    /**
     * @param  LinkApi  $links  The API with the link's token.
     * @param  LinkTokens  $tokens  The link's token.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  ClockInterface  $clock  Now.
     * @param  Session  $session  What the last press left.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private LinkApi $links,
        private LinkTokens $tokens,
        private RefusalsForPeople $refusals,
        private ClockInterface $clock,
        private Session $session,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  string  $addressId  The address the link is for.
     */
    public function __invoke(string $addressId): Response
    {
        $token = $this->tokens->tokenFor($addressId, SinglePurposeLinkType::ManageSubscriptions->value, $this->clock->now()->getTimestamp());
        if ($token === null) {
            return $this->page(['addressId' => $addressId, 'subscriptions' => null, 'readRefusal' => null]);
        }
        $subscriptions = $this->links->client($token)->listAddressSubscriptions(limit: self::MOST_LISTS);
        if ($subscriptions instanceof Refusal) {
            return $this->page(['addressId' => $addressId, 'subscriptions' => null, 'readRefusal' => $this->refusals->forPerson($subscriptions, 'listAddressSubscriptions')]);
        }

        return $this->page(['addressId' => $addressId, 'subscriptions' => $subscriptions, 'readRefusal' => null]);
    }

    /**
     * The page, which keeps nothing and sends no referrer.
     *
     * @param  array<string, mixed>  $values  What the view draws.
     */
    private function page(array $values): Response
    {
        return new Response($this->views->make('public.lists.manage', [
            'faults' => FormFaults::fromSession($this->session),
            ...$values,
        ])->render(), 200, ['Cache-Control' => 'no-store, private']);
    }
}
