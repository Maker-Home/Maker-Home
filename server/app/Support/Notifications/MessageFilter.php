<?php

declare(strict_types=1);

namespace App\Support\Notifications;

use App\Enums\Notifications\Channel;
use App\Enums\Notifications\MessageSource;
use App\Enums\Notifications\MessageState;

/**
 * Which messages to a person a list keeps (docs/design.md MSG-8, ADM-1): their sources, channels and states,
 * each any of several; a span of moments they were made in; one person they went to; and words found in the
 * recipient's name. Each left empty keeps every message.
 */
final readonly class MessageFilter
{
    /**
     * @param  list<MessageSource>  $sources  The sources kept; none for every one.
     * @param  list<Channel>  $channels  The channels kept; none for every one.
     * @param  list<MessageState>  $states  The states kept; none for every one.
     * @param  ?\DateTimeImmutable  $from  Made at or after this moment; null for no bound.
     * @param  ?\DateTimeImmutable  $before  Made before this moment; null for no bound.
     * @param  ?int  $personKey  The row key of the one person they went to; null for everyone.
     * @param  list<string>  $words  Words each found in the recipient's name; none for no search.
     */
    public function __construct(
        public array $sources = [],
        public array $channels = [],
        public array $states = [],
        public ?\DateTimeImmutable $from = null,
        public ?\DateTimeImmutable $before = null,
        public ?int $personKey = null,
        public array $words = [],
    ) {}

    /**
     * The same filter kept to one person.
     *
     * @param  int  $personKey  The person's row key.
     */
    public function forPerson(int $personKey): self
    {
        return new self($this->sources, $this->channels, $this->states, $this->from, $this->before, $personKey, $this->words);
    }
}
