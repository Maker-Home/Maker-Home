<?php

declare(strict_types=1);

namespace App\Http\Resources\Recovery;

use App\Contracts\PersonRecordAnswer;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Recovery\RecoveryMethodRequestReason;
use App\Enums\Recovery\RecoveryMethodRequestState;
use App\Http\Resources\Roles\PersonSummary;
use App\Models\People\Person;
use App\Models\Recovery\MethodRequest;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\PublicId;

/**
 * A request that a person save a payment method while nothing is owed, as the API gives it (docs/design.md
 * PAY-49, W-91): who is asked, why, when, where it stands and when they saved one, where they have, and
 * when a link of it was last opened and when its newest link runs out. The person is named whole; the rest
 * is their money.
 */
final readonly class RecoveryMethodRequest implements PersonRecordAnswer
{
    /**
     * @param  PublicId  $id  The request's id.
     * @param  PersonSummary  $person  Who is asked.
     * @param  RecoveryMethodRequestReason  $reason  Why.
     * @param  \DateTimeInterface  $requestedAt  When.
     * @param  ?\DateTimeInterface  $savedAt  When they saved a method after it; null while they have not.
     * @param  RecoveryMethodRequestState  $state  Where it stands: saved where `savedAt` is given, pending otherwise.
     * @param  ?\DateTimeInterface  $linkOpenedAt  When a link of it was last opened; null where none was.
     * @param  ?\DateTimeInterface  $linkExpiresAt  When its newest link runs out; null where none was sent.
     */
    public function __construct(
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public PublicId $id,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public PersonSummary $person,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public RecoveryMethodRequestReason $reason,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public \DateTimeInterface $requestedAt,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public ?\DateTimeInterface $savedAt,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public RecoveryMethodRequestState $state,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public ?\DateTimeInterface $linkOpenedAt,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public ?\DateTimeInterface $linkExpiresAt,
    ) {}

    /**
     * The answer for one request.
     *
     * @param  MethodRequest  $request  The request.
     * @param  Person  $person  Who it asks.
     * @param  ?\DateTimeInterface  $savedAt  When they saved a method after it.
     * @param  ?\DateTimeInterface  $linkOpenedAt  When a link of it was last opened.
     * @param  ?\DateTimeInterface  $linkExpiresAt  When its newest link runs out.
     */
    public static function of(MethodRequest $request, Person $person, ?\DateTimeInterface $savedAt, ?\DateTimeInterface $linkOpenedAt, ?\DateTimeInterface $linkExpiresAt): self
    {
        return new self(
            $request->publicId(),
            PersonSummary::of($person),
            $request->reason,
            $request->requested_at,
            $savedAt,
            $savedAt === null ? RecoveryMethodRequestState::Pending : RecoveryMethodRequestState::Saved,
            $linkOpenedAt,
            $linkExpiresAt,
        );
    }

    /**
     * The person asked.
     */
    #[\Override]
    public function belongsTo(): PublicId
    {
        return $this->person->id;
    }
}
