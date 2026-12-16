<?php

declare(strict_types=1);

namespace App\Support\SignIn;

use App\ApiClient\FrontendLinkType;
use App\ApiClient\OpenedSignInLink;
use App\Support\Ids;

/**
 * What the server said of an emailed link this browser opened, kept for the pages that follow its
 * landing (docs/design.md API-13, SEC-14, SEC-20, SEC-32, MEM-21, D199): what a press of it does, whose
 * it is, whose sign-in a press replaces, the address a confirming link names and whether confirming a
 * new sign-in address moves the messages too, and for a link that sets a password the least and the
 * suggested length. The undo of a changed sign-in address and the confirming of an address for messages
 * name nobody.
 *
 * It holds nothing secret: the link's secret was passed on once, in the body of the call that opened it,
 * and the server's session for this browser remembers which link is open. These are only the words the
 * next page shows, as the server answered them, so a page reads them instead of asking again.
 *
 * Each opening has an id of its own, which the server answers when the link is opened and the press form
 * and the new password form carry back as the hidden field {@see FIELD}, the body field the server's press
 * names it in (SEC-32, S-13). A form whose id is not
 * the opening's now was drawn for another link than the one open in this browser, so it is never sent on:
 * a second tab, or another site sending a window to its own link, cannot make "This link signs in A" sign
 * in B; and the server, which holds the opening for this browser, refuses a press that names another
 * (`anotherLinkOpened`). The id names the opening and holds nothing of the link.
 */
final readonly class OpenedLink
{
    /** The hidden field a form of an opened link carries its opening's id in. */
    public const string FIELD = 'openingId';

    /** The shape of an opening's id: a public id of the server's, twenty-two letters and digits. */
    private const string ID_SHAPE = Ids::REGEX;

    /**
     * @param  string  $type  What a press does, as the API names it: a case of `FrontendLinkType`, or a
     *                        value a newer server may send.
     * @param  ?string  $name  The name of the person the link is for; null where the link names nobody.
     * @param  ?string  $signInAddress  Their sign-in address; null where they have none now, or the link
     *                                  names nobody.
     * @param  ?string  $replaces  The name of the person this browser is signed in as now, whose
     *                             sign-in a press replaces; null for none.
     * @param  ?int  $minPasswordLength  For a link that sets a password, its least length in characters;
     *                                   null otherwise.
     * @param  ?int  $suggestedPasswordLength  For a link that sets a password, the length suggested beside the
     *                                         least; null for none.
     * @param  string  $openingId  The id the server gave this opening, which a press names.
     * @param  ?string  $address  The address a confirming link names; null for any other link.
     * @param  bool  $messagesMove  For a link that confirms a new sign-in address, whether confirming it
     *                              moves the person's messages there too.
     */
    public function __construct(
        public string $type,
        public ?string $name,
        public ?string $signInAddress,
        public ?string $replaces,
        public ?int $minPasswordLength,
        public ?int $suggestedPasswordLength,
        public string $openingId,
        public ?string $address = null,
        public bool $messagesMove = false,
    ) {}

    /**
     * What the API answered for an opened link.
     *
     * @param  OpenedSignInLink  $opened  The answer of `openSignInLink`.
     */
    public static function of(OpenedSignInLink $opened): self
    {
        return new self(
            $opened->type instanceof FrontendLinkType ? $opened->type->value : $opened->type,
            $opened->name,
            $opened->signInAddress,
            $opened->replaces,
            $opened->minPasswordLength,
            $opened->suggestedPasswordLength,
            $opened->openingId,
            $opened->address,
            $opened->messagesMove,
        );
    }

    /**
     * Whether a form was drawn for this opening: the id it carried is this opening's.
     *
     * @param  string  $posted  What the form carried in {@see FIELD}; empty when it carried nothing.
     */
    public function isOpening(string $posted): bool
    {
        return hash_equals($this->openingId, $posted);
    }

    /**
     * Whether it is a sign-in link, whose press signs the browser in.
     */
    public function signsIn(): bool
    {
        return $this->type === FrontendLinkType::SignIn->value;
    }

    /**
     * Whether it is a link that sets a password, a set-up link or a reset link.
     */
    public function setsPassword(): bool
    {
        return in_array($this->type, [FrontendLinkType::PasswordReset->value, FrontendLinkType::SetUp->value], true);
    }

    /**
     * Whether it is a link of a type, as the API names it.
     *
     * @param  FrontendLinkType  $type  The type.
     */
    public function is(FrontendLinkType $type): bool
    {
        return $this->type === $type->value;
    }

    /**
     * Read one back from the session.
     *
     * @param  array<array-key, mixed>  $stored  What the session held, as {@see toArray()} wrote it, or
     *                                           of another shape.
     * @return ?self Null when it is not one, an opening's id of another shape included.
     */
    public static function fromStored(array $stored): ?self
    {
        if (! is_string($stored['type'] ?? null)
            || ! is_string($stored['openingId'] ?? null) || preg_match(self::ID_SHAPE, $stored['openingId']) !== 1) {
            return null;
        }

        return new self(
            $stored['type'],
            is_string($stored['name'] ?? null) ? $stored['name'] : null,
            is_string($stored['signInAddress'] ?? null) ? $stored['signInAddress'] : null,
            is_string($stored['replaces'] ?? null) ? $stored['replaces'] : null,
            is_int($stored['minPasswordLength'] ?? null) ? $stored['minPasswordLength'] : null,
            is_int($stored['suggestedPasswordLength'] ?? null) ? $stored['suggestedPasswordLength'] : null,
            $stored['openingId'],
            is_string($stored['address'] ?? null) ? $stored['address'] : null,
            ($stored['messagesMove'] ?? false) === true,
        );
    }

    /**
     * The fields as the session keeps them.
     *
     * @return array{type: string, name: ?string, signInAddress: ?string, replaces: ?string, minPasswordLength: ?int, suggestedPasswordLength: ?int, openingId: string, address: ?string, messagesMove: bool}
     */
    public function toArray(): array
    {
        return [
            'type' => $this->type,
            'name' => $this->name,
            'signInAddress' => $this->signInAddress,
            'replaces' => $this->replaces,
            'minPasswordLength' => $this->minPasswordLength,
            'suggestedPasswordLength' => $this->suggestedPasswordLength,
            'openingId' => $this->openingId,
            'address' => $this->address,
            'messagesMove' => $this->messagesMove,
        ];
    }
}
