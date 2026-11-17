<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\IdentityChecks;

use App\Http\Requests\IdentityChecks\SetIdentityCheckImageRequest;
use App\Http\Resources\IdentityChecks\IdentityCheck;
use App\Models\IdentityChecks\IdentityCheck as IdentityCheckRecord;
use App\Services\IdentityChecks\IdentityChecks;
use App\Services\IdentityChecks\IdentityDocumentImages;
use App\Support\Api\Caller;
use App\Support\Files\FileRefused;
use App\Support\Refusal;

/**
 * Keep the image of an identity document (docs/design.md MEM-18, SEC-35, SEC-17): the person photographs
 * their own document in the portal, or an admin whose role keeps identity documents adds a photograph or a
 * scan right after the check is recorded. Only while the setting keeps images; a new image takes the place of the one the check
 * had. Its type is read from its bytes, whatever it is said to be, and it is kept encrypted. It answers
 * the check as its list gives it, and never the image.
 */
final readonly class SetIdentityCheckImage
{
    /**
     * @param  IdentityDocumentImages  $images  Keeps the image.
     * @param  IdentityChecks  $checks  Names the people of the check.
     */
    public function __construct(
        private IdentityDocumentImages $images,
        private IdentityChecks $checks,
    ) {}

    /**
     * Keep it.
     *
     * @param  SetIdentityCheckImageRequest  $request  The image.
     * @param  IdentityCheckRecord  $identityCheckId  The check the path names.
     * @return IdentityCheck|Refusal A refusal with code `notFound` for a caller who may not keep the
     *                               check's image, as for a check that does not exist; `imageNotKept` while only
     *                               the record of a check is kept; `fileRefused` for an image of a type
     *                               not taken, too large or empty; `requestTooLarge` for a body past what
     *                               one request may carry; `unavailable` when no file can be kept now, or
     *                               when fewer bytes arrived than the call stated.
     *
     * @throws \LogicException When the check's person or checker is not on file, which a check never allows.
     */
    public function __invoke(SetIdentityCheckImageRequest $request, IdentityCheckRecord $identityCheckId): IdentityCheck|Refusal
    {
        $may = $this->images->mayAdd(Caller::of($request), $identityCheckId);
        if ($may instanceof Refusal) {
            return $may;
        }
        $notTaken = $this->images->notTaken();
        if ($notTaken !== null) {
            return $notTaken;
        }
        $sent = $request->sentFile($this->images->largestBytes());
        if ($sent instanceof Refusal) {
            return $sent;
        }
        $kept = $this->images->set($identityCheckId, $sent);
        if ($kept instanceof FileRefused) {
            return $kept->refusal();
        }
        if ($kept instanceof Refusal) {
            return $kept;
        }
        [$person, $checkedBy] = $this->checks->peopleOf($identityCheckId);

        return IdentityCheck::of($identityCheckId, $person, $checkedBy, true);
    }
}
