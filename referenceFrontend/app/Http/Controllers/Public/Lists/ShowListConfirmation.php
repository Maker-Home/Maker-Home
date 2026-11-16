<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Lists;

use App\ApiClient\SinglePurposeLinkType;
use App\Services\Links\LinkTokens;
use App\Support\Admin\FormFaults;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;
use Psr\Clock\ClockInterface;

/**
 * `GET /lists/confirmations/{requestId}`: the page the link in a sign-up's email opens (docs/design.md
 * MSG-5, SEC-32, SEC-14), for a person who need not be signed in. Opening it changed nothing: one button
 * confirms the sign-up the email was sent for. It asks the API nothing until then, since the API reads no
 * sign-up before it is confirmed. Once confirmed it says which list the address is on. Where this browser
 * holds no token for the sign-up, or it ran out, the page says to open the link from the email again.
 */
final readonly class ShowListConfirmation
{
    /** The page's title. */
    public const string TITLE = 'Confirm your sign-up';

    /** The name of the page's form, for a refusal shown above it. */
    public const string FORM = 'listConfirmation';

    /**
     * @param  LinkTokens  $tokens  The link's token.
     * @param  ClockInterface  $clock  Now.
     * @param  Session  $session  What the last press left.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private LinkTokens $tokens,
        private ClockInterface $clock,
        private Session $session,
        private Factory $views,
    ) {}

    /**
     * The page, which keeps nothing and sends no referrer.
     *
     * @param  string  $requestId  The sign-up the link is for.
     */
    public function __invoke(string $requestId): Response
    {
        $faults = FormFaults::fromSession($this->session);

        return new Response($this->views->make('public.lists.confirm', [
            'requestId' => $requestId,
            'held' => $this->tokens->tokenFor($requestId, SinglePurposeLinkType::ConfirmSubscription->value, $this->clock->now()->getTimestamp()) !== null,
            'faults' => $faults,
        ])->render(), 200, ['Cache-Control' => 'no-store, private']);
    }
}
