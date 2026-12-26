<?php

declare(strict_types=1);

namespace App\Http\Resources\FrontendSignInLinks;

use App\Enums\FrontendSignIn\FrontendLinkType;
use App\Enums\SignInPages\LinkType;
use App\Support\Contract\Example;
use App\Support\SignInPages\LinkDetails;

/**
 * A link a browser opened on a first-party frontend and has not pressed (API-13, SEC-14,
 * SEC-20, SEC-32, MEM-21): what the page it lands on says before the press, as the
 * server's own page says it. Whose link it is, by name and sign-in address, so a person sent somebody
 * else's link is told before they press it, except for the undo of a changed sign-in address and the
 * confirming of an address for messages, which name nobody; whose sign-in a press would replace in this
 * browser; the address a confirming link names, and whether confirming a new sign-in address moves the
 * person's messages there too; for a link that sets a password, how long the password must be and
 * whether the person's second factor is asked first; and the id of this opening, which the press names,
 * so it acts on this link and not on one opened in the browser after. Opening a link changes nothing.
 */
#[Example(['type' => 'passwordReset', 'name' => 'Sample Member', 'signInAddress' => 'member@example.org', 'replaces' => null, 'minPasswordLength' => 12, 'suggestedPasswordLength' => 16, 'secondFactorFirst' => false, 'address' => null, 'messagesMove' => false, 'openingId' => 'Zr2gY6nB'])]
final readonly class OpenedSignInLink
{
    /**
     * @param  FrontendLinkType  $type  What a press of it does.
     * @param  ?string  $name  The name of the person the link is for; null for the undo of a changed sign-in
     *                         address and the confirming of an address for messages, whose pages name nobody.
     * @param  ?string  $signInAddress  Their sign-in address; null where they have none now, where the page names
     *                                  nobody, and for a link that confirms a new sign-in address, which may have
     *                                  reached a stranger by a mistyped address.
     * @param  ?string  $replaces  The name of the person this browser is signed in as now, whose sign-in a
     *                             press replaces; null where it is signed in as nobody, or as the link's person,
     *                             and for a link whose press signs nobody in.
     * @param  ?int  $minPasswordLength  For a link that sets a password, the least length of the password, in
     *                                   characters; null for any other link.
     * @param  ?int  $suggestedPasswordLength  For a link that sets a password, the length suggested beside the least;
     *                                         null for any other link, and where the least already asks as much.
     * @param  bool  $secondFactorFirst  For a link that sets a password, whether the person's second factor is
     *                                   given first, in this browser, for this link (`beginSecondFactorStep`
     *                                   with the step `link`), before a password is taken; false for any other
     *                                   link, whose second factor, where it asks one, follows the press.
     * @param  ?string  $address  The address a confirming link names: the new sign-in address, or the address
     *                            for messages; null for any other link.
     * @param  bool  $messagesMove  For a link that confirms a new sign-in address, whether confirming it moves
     *                              the person's messages there too; false for any other link.
     * @param  string  $openingId  The id of this opening, a public id, which the press names: another link
     *                             opened in the browser after replaces it, and a press naming this one is
     *                             then refused `anotherLinkOpened`.
     */
    public function __construct(
        public FrontendLinkType $type,
        public ?string $name,
        public ?string $signInAddress,
        public ?string $replaces,
        public ?int $minPasswordLength,
        public ?int $suggestedPasswordLength,
        public bool $secondFactorFirst,
        public ?string $address,
        public bool $messagesMove,
        public string $openingId,
    ) {}

    /**
     * The answer for what the flow says of a link opened.
     *
     * @param  LinkDetails  $facts  What the link says.
     * @param  string  $openingId  The id of the opening.
     *
     * @throws \LogicException When the link is of a type a frontend does not open, a reauthentication's,
     *                         which the operation never asks the flow for.
     */
    public static function of(LinkDetails $facts, string $openingId): self
    {
        $setsPassword = $facts->type->setsPassword();

        return new self(
            match ($facts->type) {
                LinkType::SignIn => FrontendLinkType::SignIn,
                LinkType::Reset, LinkType::TemporaryPassword => FrontendLinkType::PasswordReset,
                LinkType::SetUp => FrontendLinkType::SetUp,
                LinkType::SignInAddress => FrontendLinkType::SignInAddress,
                LinkType::UndoSignInAddress => FrontendLinkType::UndoSignInAddress,
                LinkType::MessageAddress => FrontendLinkType::MessageAddress,
                default => throw new \LogicException('A first-party frontend opens no reauthentication\'s link here.'),
            },
            $facts->name,
            $facts->signInAddress,
            $facts->replaces,
            $setsPassword ? $facts->minPasswordLength : null,
            $setsPassword ? $facts->suggestedPasswordLength : null,
            $setsPassword && $facts->stepFirst !== null,
            $facts->url,
            $facts->messagesMove,
            $openingId,
        );
    }
}
