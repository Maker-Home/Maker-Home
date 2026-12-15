<?php

declare(strict_types=1);

namespace App\Support\Portal;

use App\ApiClient\RegistrationMessage;
use App\ApiClient\RegistrationMessageDelivery;
use App\ApiClient\RegistrationMessageWrittenAs;
use App\ApiClient\SessionRequestMessage;
use App\ApiClient\SessionRequestMessageWrittenAs;
use App\Support\Admin\RecoveryWords;

/**
 * The words of a registration's thread of messages (docs/design.md EVT-46), as its pages draw it: each message
 * newest first, with who wrote it, when, its words, and how many attachments a reply carried that were not
 * kept. The writer is "You" for the person reading, their name where the server gives it, and else what they
 * were to the registration: "Instructor", "Student", "Guardian", "Registered by" or "Admin". Neither side is
 * ever given an address. Where the server gives whom each message went to, as it does an admin who reads every
 * registration, each delivery is a line: the recipient, the channel and where it stands.
 *
 * A class suggestion's thread (EVT-17) is drawn the same way, between the person who suggested it and the
 * stewards of its area: its writer is "You", their name, or "Member", "Steward" or "Admin".
 */
final readonly class MessageThread
{
    /** Why the person may not write about a suggestion whose area has no steward now (EVT-17). */
    public const string NO_STEWARD = 'This area has no steward yet.';

    /**
     * The rows of a thread.
     *
     * @param  list<RegistrationMessage>  $messages  The messages, newest first, as the server lists them.
     * @param  ?string  $readerId  The id of the person reading; null for the link that manages a registration.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     * @return list<array{id: string, who: string, as: string, when: string, text: string, dropped: ?string, deliveries: list<string>}>
     */
    public static function rows(array $messages, ?string $readerId, \DateTimeZone $zone): array
    {
        return array_map(static fn (RegistrationMessage $message): array => [
            'id' => $message->id,
            'who' => self::who($message, $readerId),
            'as' => self::writtenAs($message->writtenAs),
            'when' => $message->createdAt->setTimezone($zone)->format('D j M, g:i a'),
            'text' => $message->text,
            'dropped' => self::dropped($message->attachmentsDropped),
            'deliveries' => array_map(static fn (RegistrationMessageDelivery $delivery): string => ($delivery->recipient->name ?? 'Someone').', '.RecoveryWords::channel($delivery->channel).': '.RecoveryWords::messageState($delivery->state), $message->deliveries ?? []),
        ], $messages);
    }

    /**
     * The rows of a class suggestion's thread, as {@see rows()} gives a registration's.
     *
     * @param  list<SessionRequestMessage>  $messages  The messages, newest first, as the server lists them.
     * @param  ?string  $readerId  The id of the person reading.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     * @return list<array{id: string, who: string, as: string, when: string, text: string, dropped: ?string, deliveries: list<string>}>
     */
    public static function suggestionRows(array $messages, ?string $readerId, \DateTimeZone $zone): array
    {
        return array_map(static function (SessionRequestMessage $message) use ($readerId, $zone): array {
            $as = match ($message->writtenAs) {
                SessionRequestMessageWrittenAs::Member => 'Member',
                SessionRequestMessageWrittenAs::Steward => 'Steward',
                SessionRequestMessageWrittenAs::Admin => 'Admin',
                default => 'Someone',
            };
            $who = match (true) {
                $readerId !== null && $message->writtenBy?->id === $readerId => 'You',
                $message->writtenBy !== null && $message->writtenBy->name !== '' => $message->writtenBy->name,
                default => $as,
            };

            return ['id' => $message->id, 'who' => $who, 'as' => $as, 'when' => $message->createdAt->setTimezone($zone)->format('D j M, g:i a'), 'text' => $message->text, 'dropped' => null, 'deliveries' => []];
        }, $messages);
    }

    /**
     * The words of Message the steward, with how many messages the suggestion's thread has where it has any:
     * "Message the steward (2)".
     *
     * @param  int  $count  How many messages there are about the suggestion.
     */
    public static function stewardButton(int $count): string
    {
        return 'Message the steward'.($count > 0 ? ' ('.$count.')' : '');
    }

    /**
     * The words of Message the instructor, with how many messages the thread has where it has any:
     * "Message the instructor (2)".
     *
     * @param  int  $count  How many messages there are about the registration.
     */
    public static function button(int $count): string
    {
        return 'Message the instructor'.($count > 0 ? ' ('.$count.')' : '');
    }

    /**
     * The line of a thread whose time for messages has passed: "Messages closed {day}."
     *
     * @param  \DateTimeImmutable  $until  When the class's time for messages ended.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     */
    public static function closed(\DateTimeImmutable $until, \DateTimeZone $zone): string
    {
        return 'Messages closed '.$until->setTimezone($zone)->format('D j M').'.';
    }

    /**
     * The name of the person on the person's side a thread is with, as the newest message of that side names
     * them; null where none of the thread's messages gives one.
     *
     * @param  list<RegistrationMessage>  $messages  The messages, newest first.
     */
    public static function with(array $messages): ?string
    {
        foreach ($messages as $message) {
            if (in_array($message->writtenAs, [RegistrationMessageWrittenAs::Student, RegistrationMessageWrittenAs::Guardian, RegistrationMessageWrittenAs::Registrar], true) && $message->writtenBy !== null) {
                return $message->writtenBy->name;
            }
        }

        return null;
    }

    /**
     * Who wrote a message, for the person reading.
     *
     * @param  RegistrationMessage  $message  The message.
     * @param  ?string  $readerId  The id of the person reading.
     */
    private static function who(RegistrationMessage $message, ?string $readerId): string
    {
        if ($readerId !== null && $message->writtenBy?->id === $readerId) {
            return 'You';
        }
        if ($message->writtenBy !== null && $message->writtenBy->name !== '') {
            return $message->writtenBy->name;
        }

        return self::writtenAs($message->writtenAs);
    }

    /**
     * What the writer of a message was to the registration: "Instructor", "Student", "Guardian", "Registered
     * by" or "Admin".
     *
     * @param  RegistrationMessageWrittenAs|string  $writtenAs  What they wrote as.
     */
    public static function writtenAs(RegistrationMessageWrittenAs|string $writtenAs): string
    {
        return match ($writtenAs) {
            RegistrationMessageWrittenAs::Instructor => 'Instructor',
            RegistrationMessageWrittenAs::Student => 'Student',
            RegistrationMessageWrittenAs::Guardian => 'Guardian',
            RegistrationMessageWrittenAs::Registrar => 'Registered by',
            RegistrationMessageWrittenAs::Admin => 'Admin',
            default => 'Someone',
        };
    }

    /**
     * The line of the attachments a reply carried that were not kept; null for none.
     *
     * @param  int  $count  How many.
     */
    private static function dropped(int $count): ?string
    {
        return match (true) {
            $count <= 0 => null,
            $count === 1 => '1 attachment was not kept.',
            default => $count.' attachments were not kept.',
        };
    }
}
