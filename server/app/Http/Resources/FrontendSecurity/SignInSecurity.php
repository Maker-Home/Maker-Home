<?php

declare(strict_types=1);

namespace App\Http\Resources\FrontendSecurity;

use App\Contracts\PersonRecordResource;
use App\Enums\Catalogue\VisibilityClass;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * How a person signs in, as their own security page shows it (SEC-20, MEM-21):
 * the address they sign in with, whether they have a password, how long a new one must be, and until
 * when a further change of their own sign-in address waits for the undo of their last one.
 */
#[Example(['signInAddress' => 'member@example.org', 'hasPassword' => true, 'minPasswordLength' => 12, 'suggestedPasswordLength' => 16, 'signInAddressChangeWaitsUntil' => null])]
final readonly class SignInSecurity implements PersonRecordResource
{
    /**
     * @param  ?string  $signInAddress  The address the person signs in with; null where they have none.
     * @param  bool  $hasPassword  Whether the person has a password. One that an undo of a moved sign-in
     *                             address forgot is no password: it signs nobody in until a new one is set
     *                             from an emailed link.
     * @param  int  $minPasswordLength  The fewest characters a new password of this person has, which can be
     *                                  fewer where they have a second factor. Any characters will do.
     * @param  ?int  $suggestedPasswordLength  The length the pages suggest for a new password; null where the
     *                                         least length already asks as much.
     * @param  ?\DateTimeInterface  $signInAddressChangeWaitsUntil  Until when the person's own change of
     *                                                              sign-in address is refused `undoPending`,
     *                                                              because the undo of their last one can still
     *                                                              be pressed; null when they may change it now.
     * @param  PublicId  $personId  The person, who names whose fields these are; not a field.
     */
    public function __construct(
        #[Visibility(VisibilityClass::Private)] #[AlwaysPresent] public ?string $signInAddress,
        #[Visibility(VisibilityClass::Private)] #[AlwaysPresent] public bool $hasPassword,
        #[Visibility(VisibilityClass::Private)] #[AlwaysPresent] public int $minPasswordLength,
        #[Visibility(VisibilityClass::Private)] #[AlwaysPresent] public ?int $suggestedPasswordLength,
        #[Visibility(VisibilityClass::Private)] #[AlwaysPresent] public ?\DateTimeInterface $signInAddressChangeWaitsUntil,
        private PublicId $personId,
    ) {}

    /**
     * The person it is about.
     */
    #[\Override]
    public function personId(): PublicId
    {
        return $this->personId;
    }
}
