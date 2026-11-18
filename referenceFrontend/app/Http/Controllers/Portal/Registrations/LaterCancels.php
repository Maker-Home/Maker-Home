<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Registrations;

use App\ApiClient\HeldUpRegistration;
use App\ApiClient\RefusalErrorHeldUp;
use App\Support\Portal\OnItsWayWords;
use Illuminate\Contracts\Session\Session;

/**
 * The later registrations a cancel takes with it (docs/design.md CERT-5, EVT-7), for the box that
 * confirms the cancel: those the read of the registration names, or, where the server refused a cancel
 * as `registrationsRestOnThis`, those its refusal names, kept for the page drawn after it so the box
 * comes back open with the warning. The box then sends {@see FIELD}, and the cancel says to cancel them
 * too.
 */
final readonly class LaterCancels
{
    /** The form's field that says to cancel the later registrations too. */
    public const string FIELD = 'cancelLater';

    /** The session key under which a refusal's later registrations are kept for the next page. */
    private const string KEPT = 'registrations.laterCancels';

    /**
     * @param  Session  $session  The browser's session.
     */
    public function __construct(private Session $session) {}

    /**
     * Keep a refusal's later registrations for the page drawn next.
     *
     * @param  string  $registrationId  The registration whose cancel was refused.
     * @param  list<RefusalErrorHeldUp>  $later  The later registrations the refusal names.
     */
    public function remember(string $registrationId, array $later): void
    {
        $this->session->flash(self::KEPT, ['registrationId' => $registrationId, 'later' => OnItsWayWords::named($later)]);
    }

    /**
     * The later registrations the box that cancels one registration names: those a refusal of its cancel
     * just named, or those its read names.
     *
     * @param  string  $registrationId  The registration.
     * @param  list<HeldUpRegistration>  $read  What its read names; empty where it was not read.
     * @return array{later: list<array{title: string, day: string}>, refused: bool} `refused` is true where a
     *                                                                              refusal named them, so
     *                                                                              the box is drawn open.
     */
    public function of(string $registrationId, array $read): array
    {
        $kept = $this->session->get(self::KEPT);
        if (is_array($kept) && ($kept['registrationId'] ?? null) === $registrationId && is_array($kept['later'] ?? null)) {
            $later = [];
            foreach ($kept['later'] as $one) {
                if (is_array($one) && is_string($one['title'] ?? null) && is_string($one['day'] ?? null)) {
                    $later[] = ['title' => $one['title'], 'day' => $one['day']];
                }
            }
            if ($later !== []) {
                return ['later' => $later, 'refused' => true];
            }
        }

        return ['later' => OnItsWayWords::named($read), 'refused' => false];
    }
}
