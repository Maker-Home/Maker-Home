<?php

declare(strict_types=1);

namespace App\Http\Resources\Claims;

use App\Contracts\PersonRecordAnswer;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Claims\ClaimHeldBack;
use App\Enums\Claims\ClaimState;
use App\Http\Resources\Roles\PersonSummary;
use App\Support\Api\Visibility;
use App\Support\Claims\ClaimStateView;
use App\Support\Contract\AlwaysPresent;
use App\Support\PublicId;

/**
 * Where one person the move brought stands in claiming their record (docs/design.md MIG-4, W-72):
 * claimed, invited, link run out, not invited, or held back and why. It names its person whole, so it
 * is given only to a caller who may see the person's name, and each field is of the class `name`: the
 * operation that answers it already asks its own permission of the caller (R129).
 */
final readonly class ClaimStateEntry implements PersonRecordAnswer
{
    /**
     * @param  PersonSummary  $person  The person.
     * @param  ClaimState  $state  Where they stand.
     * @param  ?ClaimHeldBack  $heldBack  Why no invitation goes to them now; null where one may.
     * @param  ?\DateTimeInterface  $invitedAt  When they were last invited; null for never.
     * @param  ?\DateTimeInterface  $linkExpiresAt  When the last link sent to them runs out, or ran out; null where none was sent.
     */
    public function __construct(
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public PersonSummary $person,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public ClaimState $state,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public ?ClaimHeldBack $heldBack,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public ?\DateTimeInterface $invitedAt,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public ?\DateTimeInterface $linkExpiresAt,
    ) {}

    /**
     * The answer for where a person stands.
     *
     * @param  ClaimStateView  $view  Where they stand.
     */
    public static function of(ClaimStateView $view): self
    {
        return new self(PersonSummary::of($view->person), $view->state, $view->heldBack, $view->invitedAt, $view->linkExpiresAt);
    }

    /**
     * The person it is about.
     */
    #[\Override]
    public function belongsTo(): PublicId
    {
        return $this->person->id;
    }
}
