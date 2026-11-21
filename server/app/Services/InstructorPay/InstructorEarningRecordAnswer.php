<?php

declare(strict_types=1);

namespace App\Services\InstructorPay;

use App\Contracts\PathRecordAnswer;
use App\Http\Controllers\Api\InstructorPay\ListPersonInstructorEarnings;
use App\Http\Resources\InstructorPay\InstructorEarning as Answer;
use App\Models\Events\Event;
use App\Models\InstructorPay\InstructorEarning;
use App\Support\Api\Caller;
use App\Support\Api\ReadPermission;
use App\Support\Api\ResolvedPath;

/**
 * A line of an instructor's earnings as a row of the lists gives it to the caller, built again under its
 * row's lock, for the check of an approval's, a question's, an answer's or a correction's `If-Match`
 * (docs/design.md API-26, PAY-21): its class's row locked `FOR UPDATE` and then its own, the order an approval
 * and a correction take them in, and the row {@see ListPersonInstructorEarnings} gives, since a line has no
 * read of one. A caller who may not read the line, as the person's list asks, drew no version, and is asked
 * no tag.
 */
final readonly class InstructorEarningRecordAnswer implements PathRecordAnswer
{
    /** The path parameter that names a line. */
    public const string PARAMETER = 'instructorEarningId';

    /**
     * @param  InstructorEarningAnswers  $answers  The list's row.
     * @param  ReadPermission  $reads  Whether the caller holds the permission the list declares for the line.
     */
    public function __construct(
        private InstructorEarningAnswers $answers,
        private ReadPermission $reads,
    ) {}

    /**
     * Lock the line the path names, after its class, and answer it as a row of the list; nothing where the
     * list would refuse.
     *
     * @param  ResolvedPath  $path  The path's records, the line among them.
     * @param  Caller  $caller  Who is calling.
     */
    #[\Override]
    public function lockAndAnswer(ResolvedPath $path, Caller $caller): ?Answer
    {
        $named = $path->records[self::PARAMETER] ?? null;
        if (! $named instanceof InstructorEarning || ! $this->reads->holdsFor($caller, ListPersonInstructorEarnings::class, $named)) {
            return null;
        }
        Event::query()->whereKey($named->event_id)->lockForUpdate()->first();
        $locked = InstructorEarning::query()->whereKey($named->id)->lockForUpdate()->first();

        return $locked instanceof InstructorEarning ? $this->answers->one($locked) : null;
    }
}
