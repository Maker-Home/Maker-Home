<?php

declare(strict_types=1);

namespace App\Support\Classes;

use App\ApiClient\Course;
use App\ApiClient\CourseClassReviewPicture;
use App\Support\Portal\ClassReviewForm;

/**
 * The card Pictures from classes on a course's page, a visitor's and a member's alike (docs/design.md POR-8,
 * EVT-47): the approved pictures of its classes' reviews as the course's answer gives them, newest first, each
 * as the kit's gallery draws it, and the picture's own page. The card is left out where the course has none.
 */
final class CourseGallery
{
    /** The card's title, which names the gallery too. */
    public const string TITLE = 'Pictures from classes';

    /**
     * The gallery's items: each picture with the address of its own page and what a screen reader is told of it,
     * the class's name and day.
     *
     * @param  Course  $course  The course, read whole.
     * @param  \Closure(string): string  $href  The address of a picture's own page, by its id.
     * @param  \DateTimeZone  $zone  The organization's time zone, in which a day is shown.
     * @return list<array{picture: CourseClassReviewPicture, href: string, alt: string}>
     */
    public static function items(Course $course, \Closure $href, \DateTimeZone $zone): array
    {
        return array_map(static fn (CourseClassReviewPicture $picture): array => [
            'picture' => $picture,
            'href' => $href($picture->id),
            'alt' => self::caption($picture, $zone),
        ], $course->classReviewPictures ?? []);
    }

    /**
     * One of the course's pictures by its id; null where the course does not show it.
     *
     * @param  Course  $course  The course, read whole.
     * @param  string  $pictureId  The picture's id.
     */
    public static function find(Course $course, string $pictureId): ?CourseClassReviewPicture
    {
        return array_find($course->classReviewPictures ?? [], static fn (CourseClassReviewPicture $picture): bool => $picture->id === $pictureId);
    }

    /**
     * The words that go with a picture: the class it was taken at, by its name and day.
     *
     * @param  CourseClassReviewPicture  $picture  The picture.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     */
    public static function caption(CourseClassReviewPicture $picture, \DateTimeZone $zone): string
    {
        $day = ClassReviewForm::day($picture->event->startsAt, $zone);

        return $day === null ? $picture->event->title : $picture->event->title.', '.$day;
    }
}
