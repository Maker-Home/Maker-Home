<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\SaveLink;

use App\ApiClient\CheckoutGuardState;
use App\ApiClient\CheckoutsPlugin;
use App\ApiClient\CheckoutState;
use App\ApiClient\SinglePurposeLinkType;
use App\Services\Admin\OrganizationTime;
use App\Services\Checkout\CheckoutStarts;
use App\Services\Links\LinkApi;
use App\Services\Links\LinkTokens;
use App\Support\Admin\FormFaults;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Psr\Clock\ClockInterface;

/**
 * `GET /saveCard/{methodRequestId}`: the page a link that saves a card opens (docs/design.md PAY-49,
 * SEC-32, D130, D227). It names nobody and shows nothing of the account: no name, no address, no plan, no
 * amount, no day, and not whether a card is on file, since a forwarded link may be opened by anyone. It
 * says what saving a card agrees to, and draws one button. Before that it asks, with the link's token,
 * how public checkout stands (`readCheckoutState`) and which plugins save a card (`listPaymentPlugins`):
 * while checkout is paused, or asks a check this site cannot show, it says cards cannot be saved just now;
 * where no plugin saves a card, it says to ask an admin; and neither draws a button. Where this browser
 * holds no token for the request, it says to open the link from the message again.
 */
final readonly class ShowSaveLink
{
    /** The page's title. */
    public const string TITLE = 'Save a card';

    /** The name of the page's form, for a refusal shown above it. */
    public const string FORM = 'saveLink';

    /** What the page says while cards cannot be saved. */
    public const string PAUSED = 'Cards cannot be saved here just now. Please try again later.';

    /** What the page says where no plugin saves a card. */
    public const string NO_WAY = 'No way to save a card is set up here yet. Please ask an admin.';

    /**
     * @param  LinkApi  $links  The API with the link's token.
     * @param  LinkTokens  $tokens  The link's token.
     * @param  CheckoutStarts  $starts  The plugin that saves a card.
     * @param  IdempotencyKeys  $keys  The key the form sends once.
     * @param  OrganizationTime  $organization  The organization's name.
     * @param  ClockInterface  $clock  Now.
     * @param  Session  $session  What the last form left.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private LinkApi $links,
        private LinkTokens $tokens,
        private CheckoutStarts $starts,
        private IdempotencyKeys $keys,
        private OrganizationTime $organization,
        private ClockInterface $clock,
        private Session $session,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, for the key of a form refused.
     * @param  string  $methodRequestId  The request the link is for.
     */
    public function __invoke(Request $request, string $methodRequestId): Response
    {
        $token = $this->tokens->tokenFor($methodRequestId, SinglePurposeLinkType::SaveMethod->value, $this->clock->now()->getTimestamp());
        if ($token === null) {
            return $this->page(['hasToken' => false]);
        }
        $api = $this->links->client($token);
        $guard = $api->readCheckoutState();
        $stopped = ! $guard instanceof CheckoutState || $guard->state === CheckoutGuardState::Paused || $guard->state === CheckoutGuardState::Challenged;
        $plugin = $stopped ? null : $this->starts->plugin($api, null, true);

        return $this->page([
            'methodRequestId' => $methodRequestId,
            'stopWords' => match (true) {
                $stopped => self::PAUSED,
                ! $plugin instanceof CheckoutsPlugin => self::NO_WAY,
                default => null,
            },
            'faults' => FormFaults::fromSession($this->session),
            'idempotencyKey' => $this->keys->forForm($request, self::FORM),
        ]);
    }

    /**
     * The page, which keeps nothing and sends no referrer.
     *
     * @param  array<string, mixed>  $values  What the view draws.
     */
    private function page(array $values): Response
    {
        return new Response($this->views->make('public.saveLink.show', [
            'hasToken' => true,
            'methodRequestId' => '',
            'stopWords' => null,
            'faults' => new FormFaults,
            'idempotencyKey' => '',
            'organizationName' => $this->organization->name(),
            ...$values,
        ])->render(), 200, ['Cache-Control' => 'no-store, private']);
    }
}
