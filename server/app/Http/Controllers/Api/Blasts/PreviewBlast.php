<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Blasts;

use App\Http\Requests\Blasts\PreviewBlastRequest;
use App\Http\Resources\Blasts\BlastPreview;
use App\Models\Blasts\Blast;
use App\Services\Blasts\BlastPreviews;

/**
 * Preview a blast as its recipients will get it (docs/design.md MSG-4, MSG-5, D201): its page shows each
 * channel's message, from the saved versions or from versions not yet saved, and how many it would go to
 * now, before it is sent. Nothing is sent and nothing is stored.
 */
final readonly class PreviewBlast
{
    /**
     * @param  BlastPreviews  $previews  Makes the preview.
     */
    public function __construct(private BlastPreviews $previews) {}

    /**
     * The preview.
     *
     * @param  PreviewBlastRequest  $request  The versions not yet saved, if any.
     * @param  Blast  $blastId  The blast the path names.
     */
    public function __invoke(PreviewBlastRequest $request, Blast $blastId): BlastPreview
    {
        return $this->previews->of($blastId, $request->longVersion(), $request->shortBody());
    }
}
