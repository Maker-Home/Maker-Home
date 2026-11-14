<?php

declare(strict_types=1);

namespace App\Services\SignInPages;

use App\Contracts\Notifications\DoNotSend;
use App\Enums\SignInPages\LinkKind;
use App\Jobs\SignInPages\SendSignInLink;
use App\Support\SignInPages\SignInPagesQueue;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Http\Request;

/**
 * A sign-in link or a reset link asked for an address typed on the sign-in pages (docs/design.md SEC-16,
 * SEC-20, MSG-6, R79): the page asks here and answers at once, the same for every address, and whether a
 * link goes is decided in the worker ({@see SendSignInLink}).
 *
 * The job carries whether the asking browser has signed in with the address before. An address on the
 * do-not-send list is still sent a link its owner asks for (R79), and the worker cannot tell the owner
 * from a stranger but by that: a listed address is sent at most one link a day asked from anywhere but
 * a browser it signed in from before, so a stranger cannot bring a complaint or a bounce back to it day
 * after day. The page answers the same either way.
 */
final readonly class LinkAsks
{
    /** A day, in seconds. */
    private const int DAY = 86_400;

    /**
     * @param  Dispatcher  $jobs  Pushes the job that sends the link.
     * @param  SignInPagesQueue  $queue  The queue it goes on.
     * @param  KnownBrowsers  $known  Whether the asking browser has signed in with the address.
     * @param  DoNotSend  $doNotSend  Whether the address is on the do-not-send list.
     * @param  RateLimiter  $limiter  Counts a listed address's links from strangers.
     * @param  AddressFingerprints  $fingerprints  The one form an address is counted by.
     */
    public function __construct(
        private Dispatcher $jobs,
        private SignInPagesQueue $queue,
        private KnownBrowsers $known,
        private DoNotSend $doNotSend,
        private RateLimiter $limiter,
        private AddressFingerprints $fingerprints,
    ) {}

    /**
     * Ask for a link, pushing the job that decides whether to send it.
     *
     * @param  Request  $request  The page's request, with the browser's session.
     * @param  string  $address  The address typed.
     * @param  LinkKind  $kind  {@see LinkKind::SignIn} or {@see LinkKind::Reset}.
     * @param  ?string  $landsAt  Where the link lands, for one asked through a first-party frontend; null
     *                            for the server's pages.
     */
    public function ask(Request $request, string $address, LinkKind $kind, ?string $landsAt = null): void
    {
        $this->jobs->dispatch((new SendSignInLink($address, $kind, $this->known->hasSignedInAs($request, $address), $landsAt))->onQueue($this->queue->name));
    }

    /**
     * Whether a link asked for an address may go to it, as the worker decides: always from a browser that
     * signed in with it before, or to an address not on the do-not-send list; otherwise once a day, and
     * this call takes that day's one. Run outside any transaction, as the worker runs it.
     *
     * @param  string  $address  The address the link would go to.
     * @param  bool  $fromKnownBrowser  Whether the asking browser had signed in with it before.
     */
    public function mayGoTo(string $address, bool $fromKnownBrowser): bool
    {
        if ($fromKnownBrowser || $this->doNotSend->reasonFor($address) === null) {
            return true;
        }

        return $this->limiter->hit('signInPages:listedAddressLinks:'.$this->fingerprints->of($address), self::DAY) === 1;
    }
}
