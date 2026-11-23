<?php

declare(strict_types=1);

namespace App\Support\WebsiteDirectory;

/**
 * A person's choices for the website directory (docs/design.md DIR-1): whether they are listed, whether
 * their photo and their certifications show, and which of their own fields' values
 * show, by the fields' keys. The name shows whenever they are listed: a listing is of a named person.
 * Nothing is chosen until the person chooses it, so the choices of a person who never chose are
 * {@see none()}.
 */
final readonly class ListingChoices
{
    /**
     * @param  bool  $listed  Whether they are in the website directory.
     * @param  bool  $showPhoto  Whether their photo shows.
     * @param  bool  $showCertifications  Whether their certifications show, once a later phase records them.
     * @param  list<string>  $shownFields  The keys of the fields whose values show, in key order.
     */
    public function __construct(
        public bool $listed,
        public bool $showPhoto,
        public bool $showCertifications,
        public array $shownFields,
    ) {}

    /**
     * The choices of a person who has chosen nothing: not listed, nothing shown.
     */
    public static function none(): self
    {
        return new self(false, false, false, []);
    }
}
