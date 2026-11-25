<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\NoShows;

use App\Http\Resources\NoShows\NoShowAppeal;
use App\Models\NoShows\NoShowAppeal as NoShowAppealRecord;
use App\Services\NoShows\NoShowAppealAnswers;

/**
 * Read one appeal of a no-show (docs/design.md EVT-22), for the admin who reads blocks from registering.
 * It is its person's record: one whose person the caller may not name is refused exactly as an id that
 * names nothing is refused them (SEC-10).
 */
final readonly class ReadNoShowAppeal
{
    /**
     * @param  NoShowAppealAnswers  $answers  The answer.
     */
    public function __construct(private NoShowAppealAnswers $answers) {}

    /**
     * The appeal.
     *
     * @param  NoShowAppealRecord  $noShowAppealId  The appeal the path names.
     */
    public function __invoke(NoShowAppealRecord $noShowAppealId): NoShowAppeal
    {
        return $this->answers->of($noShowAppealId);
    }
}
