<?php

declare(strict_types=1);

namespace App\Http\Resources\Tools;

use App\Enums\Access\AccessNotice;
use App\Enums\Access\AccessReason;
use App\Http\Resources\Reference;
use App\Support\Access\AccessResult;
use App\Support\Access\AgreementNotCurrent;
use App\Support\Contract\Example;
use App\Support\Contract\References;

/**
 * What a tool is to the caller now (CERT-10, ACC-1, ACC-3, P11): the one decider's answer
 * for them at it, with every reason it found, what lacks of each certification and each agreement the place
 * requires that they are not current in, so a member sees what it would take to use it.
 */
#[Example(['allowed' => true, 'notice' => null, 'reasons' => []])]
final readonly class ToolYours
{
    /**
     * @param  bool  $allowed  Whether the caller may use it now, as the one decider answers (ACC-1).
     * @param  ?AccessNotice  $notice  What an allowed answer also tells, such as a certification that expires soon; null for nothing, and for a refusal.
     * @param  list<AccessReason>  $reasons  Every reason it is refused, in the order the decision checks them, the one a reader shows first; empty when allowed.
     * @param  list<MissingCertification>  $missing  What lacks of the certifications it asks for, one for each certification reason, in their order; empty when none lacks.
     * @param  list<Reference>  $missingAgreements  Each agreement the place requires that the caller is not current in, by its title at its current version, in the place's order; empty when none.
     */
    public function __construct(
        public bool $allowed,
        public ?AccessNotice $notice,
        public array $reasons,
        public array $missing,
        #[References('document')] public array $missingAgreements,
    ) {}

    /**
     * The answer for the decider's answer.
     *
     * @param  AccessResult  $answer  The decider's answer for the caller at the tool.
     */
    public static function of(AccessResult $answer): self
    {
        return new self($answer->allowed, $answer->notice, $answer->reasons, array_map(MissingCertification::of(...), $answer->shortfalls), array_map(static fn (AgreementNotCurrent $agreement): Reference => Reference::byId($agreement->id, $agreement->title), $answer->missingAgreements));
    }
}
