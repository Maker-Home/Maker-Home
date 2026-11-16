<?php

declare(strict_types=1);

namespace App\Support\Purchases;

/**
 * What was typed for a purchase not yet completed (docs/design.md PAY-2, MEM-4): working state, kept
 * under the keyring and never in a record, a job, a log line, an audit entry or a hook. It is deleted when
 * the purchase is completed or canceled, and purged by age otherwise.
 */
final readonly class PurchaseDetails
{
    /**
     * @param  ?string  $name  The name a buyer not on record typed; null for a buyer on record.
     * @param  ?string  $email  The email a buyer not on record typed; null for a buyer on record.
     * @param  array<string, mixed>  $typed  The type's own typed details, kept unread by the ground.
     * @param  ?string  $code  The discount code as typed; null for none.
     * @param  list<KeptSignature>  $signatures  Each agreement signed before the person is on record, in the order signed.
     */
    public function __construct(
        public ?string $name,
        public ?string $email,
        public array $typed = [],
        public ?string $code = null,
        public array $signatures = [],
    ) {}

    /**
     * The same, with one more signature, in place of one for the same agreement and attendee.
     *
     * @param  KeptSignature  $signature  The signature.
     */
    public function withSignature(KeptSignature $signature): self
    {
        $kept = array_values(array_filter($this->signatures, static fn (KeptSignature $before): bool => $before->agreementKey !== $signature->agreementKey || $before->attendee !== $signature->attendee));
        $kept[] = $signature;

        return new self($this->name, $this->email, $this->typed, $this->code, $kept);
    }
}
