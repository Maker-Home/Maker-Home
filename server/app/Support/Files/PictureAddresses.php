<?php

declare(strict_types=1);

namespace App\Support\Files;

use App\Support\PublicId;

/**
 * The addresses of the reads that give a picture (docs/design.md MEM-13, EVT-1, SVC-1, API-4): the server's
 * own address, then the path of the operation. A person's photo is replaced under one record, so its address
 * carries a query `v` that changes when the picture does; an event's, a course's, an item's and a class review's picture is a
 * new record with a new id each time it is set, and a receipt of a reimbursement request is never replaced,
 * so its address changes by its path and needs no query. A
 * client may keep a picture as long as it likes and asks for the new one at once. An answer gives a picture
 * as one of these addresses, never as a flag or a time a client builds an address from.
 */
final readonly class PictureAddresses
{
    /** The query that tells one picture from another. */
    public const string VERSION = 'v';

    /**
     * @param  string  $serverAddress  The server's own address, as the environment gives it.
     */
    public function __construct(private string $serverAddress) {}

    /**
     * The address of `readPersonPhoto`: the picture a person is shown by.
     *
     * @param  PublicId  $personId  The person.
     * @param  \DateTimeInterface  $keptAt  When the picture on file now was kept.
     */
    public function ofPerson(PublicId $personId, \DateTimeInterface $keptAt): string
    {
        return $this->at('/people/'.rawurlencode($personId->value).'/photo', $personId->value, $keptAt);
    }

    /**
     * The address of `readPersonPrivatePhoto`: the private photo on record.
     *
     * @param  PublicId  $personId  The person.
     * @param  \DateTimeInterface  $takenAt  When the picture on record now was taken.
     */
    public function ofPrivatePhoto(PublicId $personId, \DateTimeInterface $takenAt): string
    {
        return $this->at('/people/'.rawurlencode($personId->value).'/privatePhoto', $personId->value, $takenAt);
    }

    /**
     * The address of `readEventInstructorPhoto`: the photo an instructor of an event gave.
     *
     * @param  PublicId  $eventId  The event.
     * @param  PublicId  $personId  The instructor.
     * @param  \DateTimeInterface  $keptAt  When the picture on file now was kept.
     */
    public function ofEventInstructor(PublicId $eventId, PublicId $personId, \DateTimeInterface $keptAt): string
    {
        return $this->at('/events/'.rawurlencode($eventId->value).'/instructors/'.rawurlencode($personId->value).'/photo', $personId->value, $keptAt);
    }

    /**
     * The address of `readEventRegistrationPhoto`: the photo a roster shows of a person registered.
     *
     * @param  PublicId  $registrationId  The registration.
     * @param  \DateTimeInterface  $keptAt  When the picture the roster gives was kept.
     */
    public function ofEventRegistration(PublicId $registrationId, \DateTimeInterface $keptAt): string
    {
        return $this->at('/eventRegistrations/'.rawurlencode($registrationId->value).'/photo', $registrationId->value, $keptAt);
    }

    /**
     * The address of `readPresencePhoto`: the photo the roster of who is in the building shows. Its file's
     * id is in the path, and a replaced photo is a new file, so the address changes with it and needs no query.
     *
     * @param  PublicId  $fileId  The photo's file.
     */
    public function ofPresencePhoto(PublicId $fileId): string
    {
        return $this->base().'/presencePhotos/'.rawurlencode($fileId->value);
    }

    /**
     * The address of the website directory's photo of a person.
     *
     * @param  PublicId  $personId  The person.
     * @param  \DateTimeInterface  $keptAt  When the picture on file now was kept.
     */
    public function ofWebsiteDirectoryListing(PublicId $personId, \DateTimeInterface $keptAt): string
    {
        return $this->at('/websiteDirectoryListings/'.rawurlencode($personId->value).'/photo', $personId->value, $keptAt);
    }

    /**
     * The address of `readEventPicture`: an event's picture, a class's its course's under the class's own address.
     *
     * @param  PublicId  $eventId  The event.
     * @param  PublicId  $pictureId  The picture: a general event's own, or a class's course's.
     */
    public function ofEventPicture(PublicId $eventId, PublicId $pictureId): string
    {
        return $this->base().self::eventPicturePath($eventId, $pictureId);
    }

    /**
     * The address of `readCoursePicture`: a course's picture.
     *
     * @param  PublicId  $courseId  The course.
     * @param  PublicId  $pictureId  The picture.
     */
    public function ofCoursePicture(PublicId $courseId, PublicId $pictureId): string
    {
        return $this->base().'/courses/'.rawurlencode($courseId->value).'/pictures/'.rawurlencode($pictureId->value);
    }

    /**
     * The address of `readItemPicture`: a picture of an item.
     *
     * @param  PublicId  $itemId  The item.
     * @param  PublicId  $pictureId  The picture.
     */
    public function ofItemPicture(PublicId $itemId, PublicId $pictureId): string
    {
        return $this->base().'/items/'.rawurlencode($itemId->value).'/pictures/'.rawurlencode($pictureId->value);
    }

    /**
     * The address of `readReimbursementReceipt`: a picture of a reimbursement request's receipt. A receipt is
     * never replaced, so its address changes by its path alone.
     *
     * @param  PublicId  $requestId  The request.
     * @param  PublicId  $receiptId  The receipt.
     */
    public function ofReimbursementReceipt(PublicId $requestId, PublicId $receiptId): string
    {
        return $this->base().'/reimbursementRequests/'.rawurlencode($requestId->value).'/receipts/'.rawurlencode($receiptId->value);
    }

    /**
     * The address of `readClassReviewPicture`: a picture added to a class review, read under its own collection,
     * so its address names no review.
     *
     * @param  PublicId  $pictureId  The picture.
     */
    public function ofClassReviewPicture(PublicId $pictureId): string
    {
        return $this->base().'/classReviewPictures/'.rawurlencode($pictureId->value);
    }

    /**
     * The address of `readCourseClassReviewPicture`: an approved picture of a review of a class of a course.
     *
     * @param  PublicId  $courseId  The course.
     * @param  PublicId  $pictureId  The picture.
     */
    public function ofCourseClassReviewPicture(PublicId $courseId, PublicId $pictureId): string
    {
        return $this->base().'/courses/'.rawurlencode($courseId->value).'/classReviewPictures/'.rawurlencode($pictureId->value);
    }

    /**
     * The path of `readEventPicture` under the API, which the frontend serves the picture at under its own
     * address too (docs/design.md SEC-62, EVT-38).
     *
     * @param  PublicId  $eventId  The event.
     * @param  PublicId  $pictureId  The picture.
     */
    public static function eventPicturePath(PublicId $eventId, PublicId $pictureId): string
    {
        return '/events/'.rawurlencode($eventId->value).'/pictures/'.rawurlencode($pictureId->value);
    }

    /**
     * An address with its version: a short hash of the record's id and when the picture was kept.
     *
     * @param  string  $path  The operation's path under the API.
     * @param  string  $id  The id the picture belongs to.
     * @param  \DateTimeInterface  $keptAt  When the picture was kept.
     */
    private function at(string $path, string $id, \DateTimeInterface $keptAt): string
    {
        return $this->base().$path.'?'.self::VERSION.'='.substr(hash('sha256', $id.'|'.$keptAt->format('Y-m-d\TH:i:s.uP')), 0, 16);
    }

    /**
     * The address the API's paths follow.
     */
    private function base(): string
    {
        return rtrim($this->serverAddress, '/').'/api/v1';
    }
}
