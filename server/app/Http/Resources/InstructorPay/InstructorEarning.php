<?php

declare(strict_types=1);

namespace App\Http\Resources\InstructorPay;

use App\Enums\Catalogue\Permission;
use App\Enums\InstructorPay\InstructorEarningStatus;
use App\Enums\InstructorPay\InstructorEarningType;
use App\Http\Resources\Memberships\Money;
use App\Support\Contract\ShownWith;
use App\Support\PublicId;

/**
 * A line of what one instructor earned for one class, as the API gives it (docs/design.md INS-4, INS-5):
 * a `pay` line worked out when the class's attendance was submitted, or a `correction` that names the line
 * it corrects and says why. Lines are only ever added, so what an instructor is owed for a class is the
 * total of their lines. Its status is worked out from the treasurer's approval and the payments it is on.
 * Its instructor may question it, and the latest question is given with it (INS-7).
 */
final readonly class InstructorEarning
{
    /**
     * @param  PublicId  $id  The line's id.
     * @param  EarningInstructor  $instructor  Whom it is for.
     * @param  EarningClass  $event  The class it is for.
     * @param  InstructorEarningType  $type  A `pay` line, or a `correction`.
     * @param  Money  $amount  How much, with its sign: a correction may be below nothing.
     * @param  ?PublicId  $corrects  The line a correction corrects; null for a `pay` line.
     * @param  ?string  $reason  Why a correction was made; null for a `pay` line.
     * @param  ?PublicId  $madeByIntegrationKeyId  The integration key that made a correction, where a key did; null otherwise. Given only to a caller who may see integration keys.
     * @param  ?EarningFacts  $facts  What the system worked it out from; null for a correction the treasurer made by hand.
     * @param  InstructorEarningStatus  $status  Whether it waits for the treasurer's approval, is approved and owed, or is paid.
     * @param  ?PublicId  $approvedByIntegrationKeyId  The integration key that approved it, where a key did; null otherwise. Given only to a caller who may see integration keys.
     * @param  ?EarningPayment  $payment  The payment it is on, while it is paid; null otherwise.
     * @param  ?EarningQuestion  $question  The latest question its instructor asked on it, answered or not; null where it was never questioned.
     */
    public function __construct(
        public PublicId $id,
        public EarningInstructor $instructor,
        public EarningClass $event,
        public InstructorEarningType $type,
        public Money $amount,
        public ?PublicId $corrects,
        public ?string $reason,
        #[ShownWith(Permission::SystemIntegrationKeyView)] public ?PublicId $madeByIntegrationKeyId,
        public ?EarningFacts $facts,
        public InstructorEarningStatus $status,
        #[ShownWith(Permission::SystemIntegrationKeyView)] public ?PublicId $approvedByIntegrationKeyId,
        public ?EarningPayment $payment,
        public ?EarningQuestion $question,
    ) {}
}
