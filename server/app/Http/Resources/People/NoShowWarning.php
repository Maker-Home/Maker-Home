<?php

declare(strict_types=1);

namespace App\Http\Resources\People;

use App\Enums\Contract\StringFormat;
use App\Http\Resources\Reference;
use App\Support\Contract\Example;
use App\Support\Contract\Format;
use App\Support\Contract\References;
use App\Support\People\NoShowWarningView;
use App\Support\PublicId;

/**
 * A person's warning for a missed session, as the API gives it (EVT-21): the first counted
 * no-show of the ladder that the person, or their guardian, has not acknowledged yet (acknowledgeNoShow).
 * It holds nothing back.
 */
#[Example(['registrationId' => 'Wd8fJ5kE', 'endsOn' => '2030-04-20'])]
final readonly class NoShowWarning
{
    /**
     * @param  PublicId  $registrationId  The registration that is the no-show, which is acknowledged.
     * @param  Reference  $session  Its session.
     * @param  string  $endsOn  The day the session ended, where the organization is.
     */
    public function __construct(
        public PublicId $registrationId,
        #[References('session')] public Reference $session,
        #[Format(StringFormat::Date)] public string $endsOn,
    ) {}

    /**
     * The answer for a warning, or null for none.
     *
     * @param  ?NoShowWarningView  $view  The warning.
     */
    public static function of(?NoShowWarningView $view): ?self
    {
        return $view === null ? null : new self($view->registrationId, Reference::byId($view->sessionId, $view->sessionTitle), $view->endsOn);
    }
}
