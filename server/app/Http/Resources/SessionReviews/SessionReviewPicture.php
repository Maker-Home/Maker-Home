<?php

declare(strict_types=1);

namespace App\Http\Resources\SessionReviews;

use App\Enums\Contract\StringFormat;
use App\Models\SessionReviews\SessionReviewPicture as SessionReviewPictureRecord;
use App\Support\Contract\Example;
use App\Support\Contract\Format;
use App\Support\PublicId;

/**
 * A picture the person took at a session, added to their review of it, as the API gives it (EVT-47, SEC-17):
 * the URL of its read, with its id, its width and height, as its header gave them, and when an admin approved
 * it for the program's page. Its bytes never change under its id. It names nobody.
 */
#[Example(['id' => 'Bs5kD8tL', 'url' => 'https://server.example.org/api/v1/sessionReviews/Bs5kD8tL/pictures/Hn6bT2sW', 'width' => 1200, 'height' => 900, 'approvedAt' => null])]
final readonly class SessionReviewPicture
{
    /**
     * @param  PublicId  $id  The picture's id.
     * @param  string  $url  The URL of `readSessionReviewPicture` for it, which decides again who is given the bytes.
     * @param  int  $width  Its width, in pixels.
     * @param  int  $height  Its height, in pixels.
     * @param  ?\DateTimeInterface  $approvedAt  When an admin approved it for the program's page; null where it is not approved.
     */
    public function __construct(
        public PublicId $id,
        #[Format(StringFormat::Uri)] public string $url,
        public int $width,
        public int $height,
        public ?\DateTimeInterface $approvedAt,
    ) {}

    /**
     * The answer for a picture.
     *
     * @param  SessionReviewPictureRecord  $picture  The picture, saved.
     * @param  string  $url  The URL of its read.
     */
    public static function of(SessionReviewPictureRecord $picture, string $url): self
    {
        return new self($picture->publicId(), $url, $picture->width, $picture->height, $picture->approved_at);
    }
}
