<?php

declare(strict_types=1);

namespace App\Support\People;

use App\Support\PublicId;

/**
 * The addresses of the reads that give a person's picture (docs/design.md MEM-13, API-4): the server's own
 * address, then the path of the operation, with a query `v` that changes when the picture does, so a
 * client may keep a picture as long as it likes and asks for the new one at once. An answer gives a picture
 * as one of these addresses, never as a flag or a time a client builds an address from.
 */
final readonly class PhotoAddresses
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
