<?php

declare(strict_types=1);

namespace App\Http\Resources\SessionReviews;

use App\Enums\Contract\StringFormat;
use App\Http\Resources\SessionRequests\SessionSummary;
use App\Support\Contract\Example;
use App\Support\Contract\Format;
use App\Support\PublicId;

/**
 * An approved picture of a review of a session of a program, as the program's answer gives it (EVT-47, POR-8,
 * SEC-17): the URL of its public read, with its id, its width and height, as its header gave them, and the
 * session it was taken at. It names nobody and tells nothing of the review it came with.
 */
#[Example(['id' => 'Bs5kD8tL', 'url' => 'https://server.example.org/api/v1/programs/Bs5kD8tL/reviewPictures/Hn6bT2sW', 'width' => 1200, 'height' => 900])]
final readonly class ProgramReviewPicture
{
    /**
     * @param  PublicId  $id  The picture's id.
     * @param  string  $url  The URL of `readProgramReviewPicture` for it, which gives it to anyone.
     * @param  int  $width  Its width, in pixels.
     * @param  int  $height  Its height, in pixels.
     * @param  SessionSummary  $session  The session it was taken at, with its title and when it started.
     */
    public function __construct(
        public PublicId $id,
        #[Format(StringFormat::Uri)] public string $url,
        public int $width,
        public int $height,
        public SessionSummary $session,
    ) {}
}
