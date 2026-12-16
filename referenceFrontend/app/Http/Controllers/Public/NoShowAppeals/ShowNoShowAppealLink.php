<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\NoShowAppeals;

use App\ApiClient\Refusal;
use App\ApiClient\SinglePurposeLinkType;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Services\Links\LinkApi;
use App\Services\Links\LinkTokens;
use App\Services\Portal\NoShowAppealSubjects;
use App\Support\Admin\FormFaults;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Portal\NoShowAppealWords;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Psr\Clock\ClockInterface;

/**
 * `GET /no-show-appeals/{registrationId}`: the page a no-show's appeal link opens (docs/design.md EVT-22,
 * SEC-32). With the link's token, never a signed-in person's, it reads that one registration
 * (`readRegistration`), and the class as anyone may read it (`readSession`), and shows the class, the day it
 * ended and the last day to appeal, and nothing else of the person or the registration; then the field Reason
 * and Send appeal, with the form's own idempotency key. After Send it says the appeal was sent, from what the
 * press left in this browser's session, since the link then no longer works. Where this browser holds no token
 * for the registration, a refusal of the read ends the link, or the no-show can no longer be appealed, it
 * draws at this address the page that says the link can't be used any more. Any other refusal (a server that
 * is down, too many requests) is drawn on the page in the server's words, and the token is kept, as the page
 * of the link that manages a registration draws it.
 */
final readonly class ShowNoShowAppealLink
{
    /** The page's title. */
    public const string TITLE = 'Appeal';

    /** The name of the page's form, for a refusal shown above it. */
    public const string FORM = 'noShowAppealLink';

    /** Where the press keeps the registration whose appeal it sent, for this page once the link no longer works. */
    public const string SENT = 'noShowAppealLink.sent';

    /** What the page says once the appeal is sent. */
    public const string SENT_WORDS = 'Your appeal was sent. You\'ll be told when it is decided. You can close this page.';

    /**
     * @param  LinkApi  $links  The API with the link's token, and with none for the class.
     * @param  LinkTokens  $tokens  The link's token.
     * @param  NoShowAppealSubjects  $subjects  The registration and its class's day.
     * @param  IdempotencyKeys  $keys  The form's idempotency key.
     * @param  OrganizationTime  $organization  The organization's name and time zone.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  ClockInterface  $clock  Now.
     * @param  Session  $sessionStore  What the last press left.
     * @param  UrlGenerator  $urls  The form's address.
     * @param  ShowNoShowAppealLinkNotWorking  $notWorking  The page that says the link can't be used, drawn at this address.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private LinkApi $links,
        private LinkTokens $tokens,
        private NoShowAppealSubjects $subjects,
        private IdempotencyKeys $keys,
        private OrganizationTime $organization,
        private RefusalsForPeople $refusals,
        private ClockInterface $clock,
        private Session $sessionStore,
        private UrlGenerator $urls,
        private ShowNoShowAppealLinkNotWorking $notWorking,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     * @param  string  $registrationId  The no-show's registration the link is for.
     */
    public function __invoke(Request $request, string $registrationId): Response
    {
        if ($this->sessionStore->get(self::SENT) === $registrationId) {
            return $this->page(['sent' => true]);
        }
        $type = SinglePurposeLinkType::NoShowAppeal->value;
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        $token = $this->tokens->tokenFor($registrationId, $type, $now->getTimestamp());
        $subject = $token === null ? null : $this->subjects->read($this->links->client($token), $this->links->client(null), $registrationId);
        if ($subject instanceof Refusal && ! SendNoShowAppealLink::spent($subject)) {
            return $this->page(['readRefusal' => $this->refusals->forPerson($subject, 'readRegistration')]);
        }
        $noShow = is_array($subject) ? $subject['registration']->noShow : null;
        if (! is_array($subject) || $noShow?->appealUntil === null || ! NoShowAppealWords::offered($noShow, $now)) {
            if (is_array($subject) || ($subject instanceof Refusal && SendNoShowAppealLink::spent($subject))) {
                $this->tokens->forget($registrationId, $type);
            }

            return ($this->notWorking)();
        }

        return $this->page([
            'classTitle' => $subject['registration']->session->name,
            'day' => $subject['day'],
            'lastDay' => NoShowAppealWords::lastDay($noShow->appealUntil, $this->organization->zone()),
            'action' => $this->urls->route('noShowAppealLinks.send', ['registrationId' => $registrationId], false),
            'idempotencyKey' => $this->keys->forForm($request, self::FORM),
            'faults' => FormFaults::fromSession($this->sessionStore),
        ]);
    }

    /**
     * The page, which keeps nothing and sends no referrer.
     *
     * @param  array<string, mixed>  $values  What the view draws.
     */
    private function page(array $values): Response
    {
        return new Response($this->views->make('public.noShowAppeals.show', [
            'sent' => false,
            'readRefusal' => null,
            'classTitle' => '',
            'day' => null,
            'lastDay' => '',
            'action' => '',
            'idempotencyKey' => '',
            'faults' => FormFaults::fromSession($this->sessionStore),
            ...$values,
        ])->render(), 200, ['Cache-Control' => 'no-store, private']);
    }
}
