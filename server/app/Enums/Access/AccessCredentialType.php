<?php

declare(strict_types=1);

namespace App\Enums\Access;

use App\Services\Access\CredentialResolvers;

/**
 * The types of thing a person shows a reader to be let in (docs/design.md ACC-4): each type is one
 * resolver in {@see CredentialResolvers}, which asks them in the order of these cases. Every type is
 * added. What a reader reads is a fact on its own record (ACC-24): a type it does not read is answered
 * there as a code that belongs to nobody, and {@see codes()} are the types a camera or a 2D scanner
 * reads, which a new reader starts from and a caller with no reader is read for. The record of each check
 * keeps the type of what was shown, never what was shown, and its read gives that type.
 */
enum AccessCredentialType: string
{
    /** A long random code bound to one person, which an admin makes and a scanner reads (ACC-4). */
    case PrintedCode = 'printedCode';

    /** The code a member's enrolled phone makes anew every few seconds and shows as a QR code (ACC-5). */
    case Badge = 'badge';

    /** The fixed code in the confirmation of a nonmember's registration, good at the places and in the times its class names (EVT-33, EVT-34). */
    case ClassPass = 'classPass';

    /** An access card's number, which a card reader reads (ACC-6). */
    case AccessCard = 'accessCard';

    /**
     * The types a camera or a 2D scanner reads: every type but the access card, whose number a card
     * reader reads, so a card's number shown as a QR code is nobody's where only these are read.
     *
     * @return list<self> In the order of the cases.
     */
    public static function codes(): array
    {
        $codes = [];
        foreach (self::cases() as $type) {
            if ($type !== self::AccessCard) {
                $codes[] = $type;
            }
        }

        return $codes;
    }

    /**
     * Types as given, each once, in the order of the cases, as a reader's record keeps them.
     *
     * @param  list<self>  $types  The types, in any order, each any number of times.
     * @return list<self>
     */
    public static function inOrder(array $types): array
    {
        return array_values(array_filter(self::cases(), static fn (self $type): bool => in_array($type, $types, true)));
    }
}
