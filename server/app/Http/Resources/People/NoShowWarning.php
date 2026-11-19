<?php

declare(strict_types=1);

namespace App\Http\Resources\People;

use App\Enums\Contract\StringFormat;
use App\Support\Contract\Format;
use App\Support\People\NoShowWarningView;
use App\Support\PublicId;

/**
 * A person's warning for a missed class, as the API gives it (docs/design.md EVT-21): the first counted
 * no-show of the ladder that the person, or their guardian, has not acknowledged yet (acknowledgeNoShow).
 * It holds nothing back.
 */
final readonly class NoShowWarning
{
    /**
     * @param  PublicId  $registrationId  The registration that is the no-show, which is acknowledged.
     * @param  PublicId  $eventId  Its class.
     * @param  string  $eventTitle  The class's title.
     * @param  string  $endsOn  The day the class ended, where the organization is.
     */
    public function __construct(
        public PublicId $registrationId,
        public PublicId $eventId,
        public string $eventTitle,
        #[Format(StringFormat::Date)] public string $endsOn,
    ) {}

    /**
     * The answer for a warning, or null for none.
     *
     * @param  ?NoShowWarningView  $view  The warning.
     */
    public static function of(?NoShowWarningView $view): ?self
    {
        return $view === null ? null : new self($view->registrationId, $view->eventId, $view->eventTitle, $view->endsOn);
    }
}
