<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Reviews;

use App\ApiClient\FileAnswer;
use App\ApiClient\SinglePurposeLinkType;
use App\Services\Links\LinkApi;
use App\Services\Links\LinkTokens;
use App\Support\Portal\PictureData;
use Illuminate\Http\Response;
use Psr\Clock\ClockInterface;

/**
 * A picture of the review a link is for, as the thumbnail of the page that link opens draws it (EVT-47, SEC-32,
 * SEC-62).
 *
 * It is read with the link's token, since its reader holds no person's credentials, while the link works; kept by
 * no one, and not found once the link has stopped working.
 */
final readonly class ShowSessionReviewLinkPicture
{
    /**
     * @param  LinkApi  $links  The API with the link's token.
     * @param  LinkTokens  $tokens  The link's token.
     * @param  ClockInterface  $clock  Now.
     */
    public function __construct(
        private LinkApi $links,
        private LinkTokens $tokens,
        private ClockInterface $clock,
    ) {}

    /**
     * The picture.
     */
    public function __invoke(string $sessionReviewId, string $sessionReviewPictureId): Response
    {
        $token = $this->tokens->tokenFor($sessionReviewId, SinglePurposeLinkType::SessionReview->value, $this->clock->now()->getTimestamp());
        $file = $token === null ? null : $this->links->client($token)->readSessionReviewPicture($sessionReviewPictureId);
        $type = $file instanceof FileAnswer ? PictureData::typeOf($file) : null;
        if (! $file instanceof FileAnswer || $type === null) {
            return new Response('', 404, ['Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff']);
        }

        return new Response($file->bytes, 200, ['Content-Type' => $type, 'Content-Disposition' => 'inline', 'Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff']);
    }
}
