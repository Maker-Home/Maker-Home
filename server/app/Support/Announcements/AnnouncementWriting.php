<?php

declare(strict_types=1);

namespace App\Support\Announcements;

use App\Enums\Blasts\BlastChannel;
use App\Support\Notifications\SharedPlace;

/**
 * An announcement as an admin posts it (docs/design.md MSG-12): its title and body, whether the website
 * shows it too, and the ticks of where else it is sent: email and text to the members in good standing, and
 * each shared place a post goes to. The homes always show it.
 */
final readonly class AnnouncementWriting
{
    /**
     * @param  string  $title  Its title, one line.
     * @param  string  $body  Its body, with the documents' marks, every line ended by a line feed.
     * @param  bool  $onWebsite  Whether the visitors' home shows it too.
     * @param  list<BlastChannel>  $channels  Email or text or both, each once, in their fixed order; never a post, which its places say.
     * @param  list<SharedPlace>  $places  The shared places a post goes to.
     */
    public function __construct(
        public string $title,
        public string $body,
        public bool $onWebsite,
        public array $channels,
        public array $places,
    ) {}

    /**
     * Whether it is sent anywhere beyond the homes and the website, so a blast carries it.
     */
    public function sends(): bool
    {
        return $this->channels !== [] || $this->places !== [];
    }
}
