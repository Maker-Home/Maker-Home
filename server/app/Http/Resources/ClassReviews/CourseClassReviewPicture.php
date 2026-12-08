<?php

declare(strict_types=1);

namespace App\Http\Resources\ClassReviews;

use App\Enums\Contract\StringFormat;
use App\Http\Resources\ClassRequests\ClassSummary;
use App\Support\Contract\Format;
use App\Support\PublicId;

/**
 * An approved picture of a review of a class of a course, as the course's answer gives it (docs/design.md
 * EVT-47, POR-8, SEC-17): the URL of its public read, with its id, its width and height, as its header gave
 * them, and the class it was taken at. It names nobody and tells nothing of the review it came with.
 */
final readonly class CourseClassReviewPicture
{
    /**
     * @param  PublicId  $id  The picture's id.
     * @param  string  $url  The URL of `readCourseClassReviewPicture` for it, which gives it to anyone.
     * @param  int  $width  Its width, in pixels.
     * @param  int  $height  Its height, in pixels.
     * @param  ClassSummary  $event  The class it was taken at, with its title and when its first meeting started.
     */
    public function __construct(
        public PublicId $id,
        #[Format(StringFormat::Uri)] public string $url,
        public int $width,
        public int $height,
        public ClassSummary $event,
    ) {}
}
