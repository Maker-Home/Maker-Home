<?php

declare(strict_types=1);

namespace App\Support\Programs;

use App\ApiClient\Program;
use App\ApiClient\ProgramReviewPicture;
use App\Support\Portal\SessionReviewForm;

/**
 * The card Pictures from classes on a program's page, a visitor's and a member's alike (docs/design.md POR-8,
 * EVT-47): the approved pictures of its classes' reviews as the program's answer gives them, newest first, each
 * as the kit's gallery draws it, and the picture's own page. The card is left out where the program has none.
 */
final class ProgramGallery
{
    /** The card's title, which names the gallery too. */
    public const string TITLE = 'Pictures from classes';

    /**
     * The gallery's items: each picture with the address of its own page and what a screen reader is told of it,
     * the class's name and day.
     *
     * @param  Program  $program  The program, read whole.
     * @param  \Closure(string): string  $href  The address of a picture's own page, by its id.
     * @param  \DateTimeZone  $zone  The organization's time zone, in which a day is shown.
     * @return list<array{picture: ProgramReviewPicture, href: string, alt: string}>
     */
    public static function items(Program $program, \Closure $href, \DateTimeZone $zone): array
    {
        return array_map(static fn (ProgramReviewPicture $picture): array => [
            'picture' => $picture,
            'href' => $href($picture->id),
            'alt' => self::caption($picture, $zone),
        ], $program->sessionReviewPictures);
    }

    /**
     * One of the program's pictures by its id; null where the program does not show it.
     *
     * @param  Program  $program  The program, read whole.
     * @param  string  $pictureId  The picture's id.
     */
    public static function find(Program $program, string $pictureId): ?ProgramReviewPicture
    {
        return array_find($program->sessionReviewPictures, static fn (ProgramReviewPicture $picture): bool => $picture->id === $pictureId);
    }

    /**
     * The words that go with a picture: the class it was taken at, by its name and day.
     *
     * @param  ProgramReviewPicture  $picture  The picture.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     */
    public static function caption(ProgramReviewPicture $picture, \DateTimeZone $zone): string
    {
        $day = SessionReviewForm::day($picture->session->startsAt, $zone);

        return $day === null ? $picture->session->title : $picture->session->title.', '.$day;
    }
}
