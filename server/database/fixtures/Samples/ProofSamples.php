<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

use App\Models\People\Person;
use App\Models\People\ProofType;
use App\Services\People\Proofs;
use App\Services\People\ProofTypes;
use App\Services\Pricing\DiscountCodes;
use App\Services\Pricing\DiscountRedemptions;
use App\Support\ActedBy;
use App\Support\Pricing\NewDiscountCode;
use App\Support\Refusal;
use Carbon\CarbonImmutable;

/**
 * The sample proofs for a lower price (docs/design.md MEM-23, PAY-17), made at the end of a load: the
 * types "Student ID" and "Educator ID", three holders of a student ID, one of whose proofs runs out inside
 * the notice's days and one of which was ended early, each recorded by the sample admin, and the discount
 * "Student price", a fifth off, limited to the holders of a student ID, that applies by itself. Each type
 * and the discount are made where none has the name, and the proofs where no proof of a student ID is on
 * record, so a second load makes nothing.
 */
final readonly class ProofSamples
{
    /** The types, by name. */
    private const array TYPES = ['Student ID', 'Educator ID'];

    /** The type the holders and the discount name. */
    private const string STUDENT = 'Student ID';

    /** The discount's code, which nobody types, and its words. */
    private const array DISCOUNT = ['STUDENT-PRICE', 'Student price'];

    /** The share the discount takes off, in millionths: a fifth. */
    private const int SHARE = 200_000;

    /** The holders' proofs, in roster order: how many days from today each runs out, and why it was ended, or null. */
    private const array HELD = [[200, null], [10, null], [300, 'No longer enrolled']];

    /**
     * @param  ProofTypes  $types  Names the types.
     * @param  Proofs  $proofs  Records and ends the proofs.
     * @param  DiscountCodes  $codes  Makes the discount.
     * @param  DiscountRedemptions  $redemptions  Finds the discount made already.
     */
    public function __construct(
        private ProofTypes $types,
        private Proofs $proofs,
        private DiscountCodes $codes,
        private DiscountRedemptions $redemptions,
    ) {}

    /**
     * Make the types, the discount and the proofs where they are not.
     *
     * @param  SampleContext  $context  The load.
     * @return int How many records were made.
     */
    public function made(SampleContext $context): int
    {
        $made = 0;
        foreach (self::TYPES as $name) {
            if ($this->types->named($name) === null) {
                self::accepted($this->types->create($name));
                $made++;
            }
        }
        $student = $this->types->named(self::STUDENT) ?? throw new \LogicException('The student ID type is made above.');
        if ($this->redemptions->findByCode(self::DISCOUNT[0]) === null) {
            self::accepted($this->codes->create(new NewDiscountCode(self::DISCOUNT[0], self::DISCOUNT[1], null, null, self::SHARE, proofType: $student, appliesByItself: true)));
            $made++;
        }

        return $made + $this->proofsMade($context, $student);
    }

    /**
     * The three holders' proofs, where no proof of the type is on record: the first three people of the
     * roster but the sample admin, each recorded by the admin.
     *
     * @param  SampleContext  $context  The load.
     * @param  ProofType  $student  The type.
     */
    private function proofsMade(SampleContext $context, ProofType $student): int
    {
        if ($this->proofs->anyOf($student)) {
            return 0;
        }
        $admin = $context->admin();
        $by = ActedBy::person($admin);
        $numbers = array_keys($context->people);
        sort($numbers);
        $holders = array_values(array_filter(array_map(static fn (int $number): Person => $context->people[$number], $numbers), static fn (Person $person): bool => $person->id !== $admin->id && ! $person->isMerged()));
        $made = 0;
        foreach (self::HELD as $place => [$days, $endReason]) {
            $holder = $holders[$place] ?? null;
            if ($holder === null) {
                break;
            }
            $proof = $this->proofs->record($holder, $student, CarbonImmutable::parse($context->today())->addDays($days)->format('Y-m-d'), $by);
            $made++;
            if ($endReason !== null) {
                self::accepted($this->proofs->end($proof, $endReason, $by));
            }
        }

        return $made;
    }

    /**
     * An answer that is not a refusal.
     *
     * @template T
     *
     * @param  T|Refusal  $answer  The answer.
     * @return T
     *
     * @throws \LogicException For a refusal, which a sample never meets.
     */
    private static function accepted(mixed $answer): mixed
    {
        if ($answer instanceof Refusal) {
            throw new \LogicException("A sample was refused: {$answer->devMessage}");
        }

        return $answer;
    }
}
