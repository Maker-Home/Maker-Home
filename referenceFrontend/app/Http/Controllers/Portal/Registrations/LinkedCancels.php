<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Registrations;

use App\ApiClient\LinkedRegistration;
use App\ApiClient\RefusalErrorLinked;
use App\Support\Portal\OnItsWayWords;
use Illuminate\Contracts\Session\Session;

/**
 * The linked registrations a cancel takes with it (docs/design.md CERT-5, EVT-7), for the box that
 * confirms the cancel: those the read of the registration names, or, where the server refused a cancel
 * as `cancelsLinked`, those its refusal names, kept for the page drawn after it so the box comes back
 * open with the warning. The box then sends {@see FIELD}, and the cancel says to cancel them too.
 */
final readonly class LinkedCancels
{
    /** The form's field that says to cancel the linked registrations too. */
    public const string FIELD = 'cancelLinked';

    /** The session key under which a refusal's linked registrations are kept for the next page. */
    private const string KEPT = 'registrations.linkedCancels';

    /**
     * @param  Session  $session  The browser's session.
     */
    public function __construct(private Session $session) {}

    /**
     * Keep a refusal's linked registrations for the page drawn next.
     *
     * @param  string  $registrationId  The registration whose cancel was refused.
     * @param  list<RefusalErrorLinked>  $linked  The linked registrations the refusal names.
     */
    public function remember(string $registrationId, array $linked): void
    {
        $this->session->flash(self::KEPT, ['registrationId' => $registrationId, 'linked' => OnItsWayWords::named($linked)]);
    }

    /**
     * The linked registrations the box that cancels one registration names: those a refusal of its cancel
     * just named, or those its read names.
     *
     * @param  string  $registrationId  The registration.
     * @param  list<LinkedRegistration>  $read  What its read names; empty where it was not read.
     * @return array{linked: list<array{id: string, title: string, day: string, link: string}>, refused: bool} `refused` is true where a refusal named them, so the box is drawn open.
     */
    public function of(string $registrationId, array $read): array
    {
        $kept = $this->session->get(self::KEPT);
        if (is_array($kept) && ($kept['registrationId'] ?? null) === $registrationId && is_array($kept['linked'] ?? null)) {
            $linked = [];
            foreach ($kept['linked'] as $one) {
                if (is_array($one) && is_string($one['id'] ?? null) && is_string($one['title'] ?? null) && is_string($one['day'] ?? null) && is_string($one['link'] ?? null)) {
                    $linked[] = ['id' => $one['id'], 'title' => $one['title'], 'day' => $one['day'], 'link' => $one['link']];
                }
            }
            if ($linked !== []) {
                return ['linked' => $linked, 'refused' => true];
            }
        }

        return ['linked' => OnItsWayWords::named($read), 'refused' => false];
    }
}
