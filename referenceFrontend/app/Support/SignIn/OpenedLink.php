<?php

declare(strict_types=1);

namespace App\Support\SignIn;

use App\ApiClient\FrontendLinkKind;
use App\ApiClient\OpenedSignInLink;

/**
 * What the server said of an emailed link this browser opened, kept for the pages that follow its
 * landing (docs/design.md SEC-20, SEC-32, D199): what a press of it does, whose it is, whose sign-in a
 * press replaces, and for a link that sets a password the least and the suggested length.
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
    private const string ID_SHAPE = '/^[0-9A-Za-z]{22}\z/';

    /**
     * @param  string  $kind  What a press does, as the API names it: `signIn`, `passwordReset`, or a
     *                        value a newer server may send.
     * @param  string  $name  The name of the person the link is for.
     * @param  ?string  $signInAddress  Their sign-in address; null where they have none now.
     * @param  ?string  $replaces  The name of the person this browser is signed in as now, whose
     *                             sign-in a press replaces; null for none.
     * @param  ?int  $leastLength  For a link that sets a password, its least length in characters;
     *                             null otherwise.
     * @param  ?int  $suggestedLength  For a link that sets a password, the length suggested beside the
     *                                 least; null for none.
     * @param  string  $openingId  The id the server gave this opening, which a press names.
     */
    public function __construct(
        public string $kind,
        public string $name,
        public ?string $signInAddress,
        public ?string $replaces,
        public ?int $leastLength,
        public ?int $suggestedLength,
        public string $openingId,
    ) {}

    /**
     * What the API answered for an opened link.
     *
     * @param  OpenedSignInLink  $opened  The answer of `openSignInLink`.
     */
    public static function of(OpenedSignInLink $opened): self
    {
        return new self(
            $opened->kind instanceof FrontendLinkKind ? $opened->kind->value : $opened->kind,
            $opened->name,
            $opened->signInAddress,
            $opened->replaces,
            $opened->leastLength,
            $opened->suggestedLength,
            $opened->openingId,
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
     * Whether a press of it signs the browser in, as against setting a password.
     */
    public function signsIn(): bool
    {
        return $this->kind === FrontendLinkKind::SignIn->value;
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
        if (! is_string($stored['kind'] ?? null) || ! is_string($stored['name'] ?? null)
            || ! is_string($stored['openingId'] ?? null) || preg_match(self::ID_SHAPE, $stored['openingId']) !== 1) {
            return null;
        }

        return new self(
            $stored['kind'],
            $stored['name'],
            is_string($stored['signInAddress'] ?? null) ? $stored['signInAddress'] : null,
            is_string($stored['replaces'] ?? null) ? $stored['replaces'] : null,
            is_int($stored['leastLength'] ?? null) ? $stored['leastLength'] : null,
            is_int($stored['suggestedLength'] ?? null) ? $stored['suggestedLength'] : null,
            $stored['openingId'],
        );
    }

    /**
     * The fields as the session keeps them.
     *
     * @return array{kind: string, name: string, signInAddress: ?string, replaces: ?string, leastLength: ?int, suggestedLength: ?int, openingId: string}
     */
    public function toArray(): array
    {
        return [
            'kind' => $this->kind,
            'name' => $this->name,
            'signInAddress' => $this->signInAddress,
            'replaces' => $this->replaces,
            'leastLength' => $this->leastLength,
            'suggestedLength' => $this->suggestedLength,
            'openingId' => $this->openingId,
        ];
    }
}
