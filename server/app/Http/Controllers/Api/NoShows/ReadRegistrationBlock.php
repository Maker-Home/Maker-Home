<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\NoShows;

use App\Http\Resources\NoShows\RegistrationBlock;
use App\Models\NoShows\RegistrationBlock as RegistrationBlockRecord;
use App\Services\NoShows\RegistrationBlockAnswers;

/**
 * Read one block from registering (docs/design.md EVT-21), as the list answers it. It is its person's
 * record: one whose person the caller may not name is refused exactly as an id that names nothing is
 * refused them (SEC-10).
 */
final readonly class ReadRegistrationBlock
{
    /**
     * @param  RegistrationBlockAnswers  $answers  The answer.
     */
    public function __construct(private RegistrationBlockAnswers $answers) {}

    /**
     * The block.
     *
     * @param  RegistrationBlockRecord  $registrationBlockId  The block the path names.
     */
    public function __invoke(RegistrationBlockRecord $registrationBlockId): RegistrationBlock
    {
        return $this->answers->of([$registrationBlockId])[0];
    }
}
