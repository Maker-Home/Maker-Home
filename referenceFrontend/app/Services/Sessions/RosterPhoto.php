<?php

declare(strict_types=1);

namespace App\Services\Sessions;

use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * One person's photo on a roster, drawn large (docs/design.md POR-12, MEM-13), the page a tap on the photo of
 * their row opens in the kit's modal, for any page that takes attendance: a record to read titled with the
 * person's name, holding the photo at the address the row draws it from, and Close back to the roster. The
 * roster is read as the roster reads it ({@see RosterReader}), so whoever may read the roster sees the page,
 * and a refusal of that read stands in the photo's place, in the server's words. It is drawn in the layout
 * of the roster it was opened from, by the view sessions/rosterPhoto.
 */
final readonly class RosterPhoto
{
    /** The page's title where the roster cannot be read. */
    public const string TITLE = 'Photo';

    /**
     * @param  RosterReader  $roster  The roster.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private RosterReader $roster,
        private Factory $views,
    ) {}

    /**
     * The page of one person's photo.
     *
     * @param  string  $sessionId  The session.
     * @param  string  $registrationId  The registration.
     * @param  string  $back  The roster.
     * @param  string  $layout  The layout of the roster it was opened from.
     *
     * @throws NotFoundHttpException For a registration that is not a confirmed one of the session, or a person with no photo.
     */
    public function page(string $sessionId, string $registrationId, string $back, string $layout): Response
    {
        $lines = $this->roster->lines($sessionId);
        $refused = $lines instanceof ShownRefusal ? $lines : null;
        $line = null;
        foreach (is_array($lines) ? $lines : [] as $candidate) {
            if ($candidate->registrationId === $registrationId) {
                $line = $candidate;
            }
        }
        if ($refused === null && ($line === null || $line->photo === null)) {
            throw new NotFoundHttpException('The roster has no photo of such a registration.');
        }

        return new Response($this->views->make('sessions.rosterPhoto', [
            'layout' => $layout,
            'title' => $line->name ?? self::TITLE,
            'back' => $back,
            'refused' => $refused,
            'photo' => $line?->photo,
        ])->render());
    }
}
