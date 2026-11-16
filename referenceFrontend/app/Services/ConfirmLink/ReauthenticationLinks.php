<?php

declare(strict_types=1);

namespace App\Services\ConfirmLink;

use App\Support\ConfirmLink\LinkLanding;
use Illuminate\Contracts\Session\Session;

/**
 * What the browser's session keeps between the pages of a reauthentication given by an emailed link
 * (docs/design.md SEC-59): the last link that landed, so the page the browser is sent on to, whose
 * address holds no secret, knows what it found, and a press by link gives only the reauthentication that link names
 * (App\Services\Admin\Reauthentications). It holds no secret: a link's secret is passed on to the API once, in
 * the body of a call, and kept nowhere here. What a link gives the reauthentication for is the form the dialog keeps
 * for that reauthentication, never something kept here. A newer landing replaces the one before it.
 */
final readonly class ReauthenticationLinks
{
    /** The session key of the last link that landed. */
    public const string LANDING_KEY = 'confirmLink.landing';

    /**
     * @param  Session  $session  The browser's session.
     */
    public function __construct(private Session $session) {}

    /**
     * Keep what a link's landing found, in place of the last one.
     *
     * @param  LinkLanding  $landing  What it found.
     */
    public function keepLanding(LinkLanding $landing): void
    {
        $this->session->put(self::LANDING_KEY, $landing->toArray());
    }

    /**
     * What the last link's landing found.
     *
     * @return ?LinkLanding Null when no link landed in this browser's session.
     */
    public function landing(): ?LinkLanding
    {
        $stored = $this->session->get(self::LANDING_KEY);

        return is_array($stored) ? LinkLanding::fromStored($stored) : null;
    }
}
