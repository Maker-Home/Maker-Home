<?php

declare(strict_types=1);

namespace App\Http\Resources\InstructorPay;

use App\Enums\Catalogue\Permission;
use App\Http\Resources\Roles\PersonSummary;
use App\Support\Contract\ShownWith;
use App\Support\PublicId;

/**
 * The latest question an instructor asked on a line of what they earned, as the API gives it
 * (docs/design.md INS-7): what they asked and when, and once the treasurer answers it, the answer, when,
 * and by whom. While it waits for its answer, the line is in the treasurer's queue of instructor pay.
 */
final readonly class EarningQuestion
{
    /**
     * @param  string  $note  What the instructor asked, in their words.
     * @param  \DateTimeInterface  $askedAt  When.
     * @param  ?string  $answer  The treasurer's answer; null while it waits for one.
     * @param  ?\DateTimeInterface  $answeredAt  When it was answered; null while it waits for an answer.
     * @param  ?PersonSummary  $answeredBy  The person who answered it; null while it waits, where the caller may not see their name, and where a key did.
     * @param  ?PublicId  $answeredByIntegrationKeyId  The integration key that answered it, where a key did; null otherwise. Given only to a caller who may see integration keys.
     */
    public function __construct(
        public string $note,
        public \DateTimeInterface $askedAt,
        public ?string $answer,
        public ?\DateTimeInterface $answeredAt,
        public ?PersonSummary $answeredBy,
        #[ShownWith(Permission::SystemIntegrationKeyView)] public ?PublicId $answeredByIntegrationKeyId,
    ) {}
}
