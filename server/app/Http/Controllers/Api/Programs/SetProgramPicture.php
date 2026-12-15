<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Programs;

use App\Http\Requests\Programs\SetProgramPictureRequest;
use App\Http\Resources\Programs\Program;
use App\Models\Programs\Program as ProgramRecord;
use App\Services\Programs\ProgramPictures;
use App\Services\Programs\ProgramResources;
use App\Support\Api\Caller;
use App\Support\Files\FileRefused;
use App\Support\Programs\ProgramForAudience;
use App\Support\Refusal;

/**
 * Set a program's picture, in place of the one it had (docs/design.md EVT-1, EVT-38, SEC-17): a program has
 * one, and every session of it shows it as its own. Its type is read from its bytes, whatever it is said to
 * be, and its width and height from its own header. It has a new id each time, and the earlier picture is
 * removed in the same change. A retired program's is still set. Each session of it still shown is announced
 * as changed, so each place it is posted shows the new picture. The answer is the program as its read gives
 * it to the caller, which names the new picture, with its new tag.
 */
final readonly class SetProgramPicture
{
    /**
     * @param  ProgramPictures  $pictures  Keeps the picture.
     * @param  ProgramResources  $resources  The program as its read gives it to the caller.
     */
    public function __construct(
        private ProgramPictures $pictures,
        private ProgramResources $resources,
    ) {}

    /**
     * Set it.
     *
     * @param  SetProgramPictureRequest  $request  The picture.
     * @param  ProgramRecord|ProgramForAudience  $programId  The program the path names.
     * @return Program|Refusal A refusal with code `fileRefused` for a picture of a type not taken, too
     *                         large, too wide or tall, or empty; `requestTooLarge` for a body past
     *                         what one request may carry; `unavailable` when no file can be kept
     *                         now, or when fewer bytes arrived than the call stated.
     */
    public function __invoke(SetProgramPictureRequest $request, ProgramRecord|ProgramForAudience $programId): Program|Refusal
    {
        $sent = $request->sentFile($this->pictures->largestBytes());
        if ($sent instanceof Refusal) {
            return $sent;
        }
        $program = ProgramForAudience::programOf($programId);
        $kept = $this->pictures->set($program, $sent);
        if ($kept instanceof FileRefused) {
            return $kept->refusal();
        }

        return $kept instanceof Refusal ? $kept : $this->resources->program($program->refresh(), Caller::of($request));
    }
}
