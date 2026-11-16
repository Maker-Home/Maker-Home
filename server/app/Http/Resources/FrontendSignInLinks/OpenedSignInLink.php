<?php

declare(strict_types=1);

namespace App\Http\Resources\FrontendSignInLinks;

use App\Enums\FrontendSignIn\FrontendLinkType;
use App\Enums\SignInPages\LinkType;
use App\Support\SignInPages\LinkFacts;

/**
 * A link a browser opened on a first-party frontend and has not pressed (docs/design.md SEC-20, SEC-32,
 * R96, R141): what the page it lands on says before the press, as the server's own page says it. Whose
 * link it is, by name and sign-in address, so a person sent somebody else's link is told before they
 * press it; whose sign-in a press would replace in this browser; and, for a link that sets a password,
 * how long the password must be and whether the person's second factor is asked first; and the id of
 * this opening, which the press names, so it acts on this link and not on one opened in the browser
 * after. Opening a link changes nothing.
 */
final readonly class OpenedSignInLink
{
    /**
     * @param  FrontendLinkType  $type  What a press of it does.
     * @param  string  $name  The name of the person the link is for.
     * @param  ?string  $signInAddress  Their sign-in address; null where they have none now.
     * @param  ?string  $replaces  The name of the person this browser is signed in as now, whose sign-in a
     *                             press replaces; null where it is signed in as nobody, or as the link's person.
     * @param  ?int  $minPasswordLength  For a link that sets a password, the least length of the password, in
     *                                   characters; null for a sign-in link.
     * @param  ?int  $suggestedPasswordLength  For a link that sets a password, the length suggested beside the least;
     *                                         null for a sign-in link, and where the least already asks as much.
     * @param  bool  $secondFactorFirst  For a link that sets a password, whether the person's second factor is
     *                                   given first, in this browser, for this link (`beginSecondFactorStep`
     *                                   with the step `link`), before a password is taken; false for a sign-in
     *                                   link, whose second factor follows the press.
     * @param  string  $openingId  The id of this opening, a public id, which `pressSignInLink` or
     *                             `setPasswordFromLink` names: another link opened in the browser after
     *                             replaces it, and a press naming this one is then refused `anotherLinkOpened`.
     */
    public function __construct(
        public FrontendLinkType $type,
        public string $name,
        public ?string $signInAddress,
        public ?string $replaces,
        public ?int $minPasswordLength,
        public ?int $suggestedPasswordLength,
        public bool $secondFactorFirst,
        public string $openingId,
    ) {}

    /**
     * The answer for what the flow says of a link opened.
     *
     * @param  LinkFacts  $facts  What the link says.
     * @param  string  $openingId  The id of the opening.
     *
     * @throws \LogicException When the link is of a type a frontend does not open, which the operation
     *                         never asks the flow for.
     */
    public static function of(LinkFacts $facts, string $openingId): self
    {
        $setsPassword = $facts->type === LinkType::Reset;

        return new self(
            match ($facts->type) {
                LinkType::SignIn => FrontendLinkType::SignIn,
                LinkType::Reset => FrontendLinkType::PasswordReset,
                default => throw new \LogicException('A first-party frontend opens a sign-in link or a reset link, and no other type.'),
            },
            $facts->name,
            $facts->signInAddress,
            $facts->replaces,
            $setsPassword ? $facts->minPasswordLength : null,
            $setsPassword ? $facts->suggestedPasswordLength : null,
            $setsPassword && $facts->stepFirst !== null,
            $openingId,
        );
    }
}
