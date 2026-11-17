<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Blasts;

use App\Http\Resources\Blasts\Blast;
use App\Models\Blasts\Blast as BlastRecord;
use App\Services\Blasts\BlastAnswers;
use App\Support\Api\Caller;
use Illuminate\Http\Request;

/**
 * Read one blast, whole (docs/design.md MSG-4): its page draws its words, its lists, its shared places, its
 * send and what came of it.
 */
final readonly class ReadBlast
{
    /**
     * @param  BlastAnswers  $answers  The answer.
     */
    public function __construct(private BlastAnswers $answers) {}

    /**
     * Read it.
     *
     * @param  Request  $request  The call, which carries the caller.
     * @param  BlastRecord  $blastId  The blast the path names.
     */
    public function __invoke(Request $request, BlastRecord $blastId): Blast
    {
        return $this->answers->one($blastId, Caller::of($request));
    }
}
