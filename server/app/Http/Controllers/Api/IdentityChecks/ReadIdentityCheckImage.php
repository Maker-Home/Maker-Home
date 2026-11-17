<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\IdentityChecks;

use App\Models\IdentityChecks\IdentityCheck;
use App\Services\IdentityChecks\IdentityDocumentImages;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Files\StoredFileDownload;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Open the image of an identity document (docs/design.md SEC-35, MEM-18, D123, AUD-2), called when an admin
 * or the person presses Open image on a check that has one: the file, as an attachment nothing along the
 * way may keep. It is given to a role that carries the permission to open identity documents and to the
 * person, each behind a reauthentication; anyone else, a key, a personal token, a link and a hand-over
 * among them, is refused or answered not found, exactly as a check that does not exist or has no image.
 * Each opening is recorded and the person is told of it, their own openings included. A `HEAD` of the path,
 * which the router gives every read, opens nothing: it is answered as a method the path does not take
 * is, not found, so that no opening is recorded or told for an answer with no image in it.
 */
final readonly class ReadIdentityCheckImage
{
    /**
     * @param  IdentityDocumentImages  $images  Opens the image.
     */
    public function __construct(private IdentityDocumentImages $images) {}

    /**
     * The image.
     *
     * @param  Request  $request  The request, which carries the caller.
     * @param  IdentityCheck  $identityCheckId  The check the path names.
     * @return StoredFileDownload|Refusal A refusal with code `notFound` where the check has no image, and
     *                                    for a `HEAD`;
     *                                    `unavailable` when it cannot be given now.
     */
    public function __invoke(Request $request, IdentityCheck $identityCheckId): StoredFileDownload|Refusal
    {
        if ($request->isMethod('HEAD')) {
            return StandardRefusals::notFound();
        }

        return $this->images->open(Caller::of($request), $identityCheckId);
    }
}
