<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Links;

use App\ApiClient\RecurringItemState;
use App\ApiClient\Refusal;
use App\ApiClient\SinglePurposeLinkType;
use App\Services\Admin\AdminFeedback;
use App\Services\Api\RefusalsForPeople;
use App\Services\Links\LinkApi;
use App\Services\Links\LinkTokens;
use App\Support\Admin\FormFaults;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Psr\Clock\ClockInterface;

/**
 * `GET /donate/stop/{recurringItemId}`: the page a donation's stop link opens (docs/design.md PAY-18,
 * SEC-32), as a pay link's is ({@see ShowPayLink}). It shows only what the server answers to the link's
 * token (`readRecurringItem`), never with the token of whoever is signed in through this browser: the
 * donation's item, its amount and its next charge day, and one button, Stop donation, behind the kit's
 * confirm ({@see StopDonationByLink}). Once stopped it says so, without calling again. Where this
 * browser holds no token for it, the page says to open the link from the receipt again. A read the API
 * refuses, or a donation ended already, leads to the page that says the link no longer works.
 */
final readonly class ShowStopDonationLink
{
    /** The page's title. */
    public const string TITLE = 'Your monthly donation';

    /** The name of the page's form, for a refusal shown above it. */
    public const string FORM = 'stopDonation';

    /** What the page says once the donation is stopped. */
    public const string STOPPED = 'Your monthly donation is stopped.';

    /**
     * @param  LinkApi  $links  The API with the link's token.
     * @param  LinkTokens  $tokens  The link's token.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  AdminFeedback  $feedback  The refusal for the page that says the link does not work.
     * @param  ClockInterface  $clock  Now.
     * @param  Session  $session  What the last press left.
     * @param  UrlGenerator  $urls  The pages.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private LinkApi $links,
        private LinkTokens $tokens,
        private RefusalsForPeople $refusals,
        private AdminFeedback $feedback,
        private ClockInterface $clock,
        private Session $session,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  string  $recurringItemId  The recurring item the link is for.
     */
    public function __invoke(string $recurringItemId): Response|RedirectResponse
    {
        $faults = FormFaults::fromSession($this->session);
        if ($faults->done === self::STOPPED) {
            return $this->page(['stopped' => true]);
        }
        $token = $this->tokens->tokenFor($recurringItemId, SinglePurposeLinkType::StopDonation->value, $this->clock->now()->getTimestamp());
        if ($token === null) {
            return $this->page([]);
        }
        $donation = $this->links->client($token)->readRecurringItem($recurringItemId);
        if ($donation instanceof Refusal || $donation->state === RecurringItemState::Ended) {
            if ($donation instanceof Refusal) {
                $this->feedback->refused($this->refusals->forPerson($donation, 'readRecurringItem'));
            }
            $this->tokens->forget($recurringItemId, SinglePurposeLinkType::StopDonation->value);

            return new RedirectResponse($this->urls->route('donate.stop.notWorking', [], false), 303);
        }

        return $this->page(['donation' => $donation, 'faults' => $faults]);
    }

    /**
     * The page, which keeps nothing and sends no referrer.
     *
     * @param  array<string, mixed>  $values  What the view draws.
     */
    private function page(array $values): Response
    {
        return new Response($this->views->make('public.donate.stop', [
            'donation' => null,
            'stopped' => false,
            'faults' => new FormFaults,
            ...$values,
        ])->render(), 200, ['Cache-Control' => 'no-store, private']);
    }
}
