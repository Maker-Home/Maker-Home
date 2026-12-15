<?php

declare(strict_types=1);

namespace App\Support\Files;

use App\Support\PublicId;

/**
 * The addresses of the reads that give a picture (docs/design.md MEM-13, EVT-1, SVC-1, API-4): the server's
 * own address, then the path of the operation. A person's photo is replaced under one record, so its address
 * carries a query `v` that changes when the picture does; a session's, a program's, an item's and a session review's picture is a
 * new record with a new id each time it is set, and a receipt of a reimbursement request is never replaced,
 * so its address changes by its path and needs no query. A
 * client may keep a picture as long as it likes and asks for the new one at once. An answer gives a picture
 * as one of these addresses, never as a flag or a time a client builds an address from.
 */
final readonly class PictureUrls
{
    /** The query that tells one picture from another. */
    public const string VERSION = 'v';

    /**
     * @param  string  $serverUrl  The server's own address, as the environment gives it.
     */
    public function __construct(private string $serverUrl) {}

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
     * The address of `readSessionInstructorPhoto`: the photo an instructor of a session gave.
     *
     * @param  PublicId  $sessionId  The session.
     * @param  PublicId  $personId  The instructor.
     * @param  \DateTimeInterface  $keptAt  When the picture on file now was kept.
     */
    public function ofSessionInstructor(PublicId $sessionId, PublicId $personId, \DateTimeInterface $keptAt): string
    {
        return $this->at('/sessions/'.rawurlencode($sessionId->value).'/instructors/'.rawurlencode($personId->value).'/photo', $personId->value, $keptAt);
    }

    /**
     * The address of `readRegistrationPhoto`: the photo a roster shows of a person registered.
     *
     * @param  PublicId  $registrationId  The registration.
     * @param  \DateTimeInterface  $keptAt  When the picture the roster gives was kept.
     */
    public function ofRegistration(PublicId $registrationId, \DateTimeInterface $keptAt): string
    {
        return $this->at('/registrations/'.rawurlencode($registrationId->value).'/photo', $registrationId->value, $keptAt);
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
     * The address of `readProgramPicture`: a program's picture.
     *
     * @param  string  $programId  The program's public id.
     * @param  PublicId  $pictureId  The picture.
     */
    public function ofProgramPicture(string $programId, PublicId $pictureId): string
    {
        return $this->base().self::programPicturePath($programId, $pictureId);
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
     * The address of `readSessionReviewPicture`: a picture added to a session review, read under its own collection,
     * so its address names no review.
     *
     * @param  PublicId  $pictureId  The picture.
     */
    public function ofSessionReviewPicture(PublicId $pictureId): string
    {
        return $this->base().'/sessionReviewPictures/'.rawurlencode($pictureId->value);
    }

    /**
     * The address of `readProgramReviewPicture`: an approved picture of a review of a session of a program.
     *
     * @param  PublicId  $programId  The program.
     * @param  PublicId  $pictureId  The picture.
     */
    public function ofProgramReviewPicture(PublicId $programId, PublicId $pictureId): string
    {
        return $this->base().'/programs/'.rawurlencode($programId->value).'/sessionReviewPictures/'.rawurlencode($pictureId->value);
    }

    /**
     * The path of a program's picture, under the API or the reference frontend's address alike.
     *
     * @param  string  $programId  The program's public id.
     * @param  PublicId  $pictureId  The picture.
     */
    public static function programPicturePath(string $programId, PublicId $pictureId): string
    {
        return '/programs/'.rawurlencode($programId).'/pictures/'.rawurlencode($pictureId->value);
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
        return rtrim($this->serverUrl, '/').'/api/v1';
    }
}
