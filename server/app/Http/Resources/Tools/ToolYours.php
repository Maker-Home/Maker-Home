<?php

declare(strict_types=1);

namespace App\Http\Resources\Tools;

use App\Enums\Access\AccessNotice;
use App\Enums\Access\AccessReason;
use App\Services\Access\AccessDecision;
use App\Support\Access\AccessAnswer;

/**
 * What a tool is to the caller now (docs/design.md CERT-10, ACC-1, ACC-3, P11): the one decider's answer
 * for them at it, with every reason it found and what lacks of each certification, so a member sees what
 * it would take to use it.
 */
final readonly class ToolYours
{
    /**
     * @param  bool  $allowed  Whether the caller may use it now, as {@see AccessDecision} answers.
     * @param  ?AccessNotice  $notice  What an allowed answer also tells, such as a certification that expires soon; null for nothing, and for a refusal.
     * @param  list<AccessReason>  $reasons  Every reason it is refused, in the order the decision checks them, the one a reader shows first; empty when allowed.
     * @param  list<MissingCertification>  $missing  What lacks of the certifications it asks for, one for each certification reason, in their order; empty when none lacks.
     */
    public function __construct(
        public bool $allowed,
        public ?AccessNotice $notice,
        public array $reasons,
        public array $missing,
    ) {}

    /**
     * The answer for the decider's answer.
     *
     * @param  AccessAnswer  $answer  The decider's answer for the caller at the tool.
     */
    public static function of(AccessAnswer $answer): self
    {
        return new self($answer->allowed, $answer->notice, $answer->reasons, array_map(MissingCertification::of(...), $answer->shortfalls));
    }
}
