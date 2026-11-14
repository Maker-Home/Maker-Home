<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Integrations\DeliveryReportKind;

/**
 * A bounce or a complaint a transport reports back about a message it carried (docs/design.md section
 * 14.1, MSG-6, R104). The core lists the address on its own record of the message where it finds the
 * message, so the address here counts only for a message it does not know.
 */
final readonly class DeliveryReport
{
    /**
     * @param  string  $providerMessageId  The outside system's id of the message, as {@see SentMessage} gave it.
     * @param  DeliveryReportKind  $kind  What happened.
     * @param  string  $address  The address the message was sent to, never one the outside system forwarded it to.
     * @param  bool  $permanent  Whether the address will not work again, as against a passing failure.
     * @param  \DateTimeImmutable  $at  When it happened, by the outside system.
     *
     * @throws ProviderNonsense When the id or the address is empty.
     */
    public function __construct(
        public string $providerMessageId,
        public DeliveryReportKind $kind,
        public string $address,
        public bool $permanent,
        public \DateTimeImmutable $at,
    ) {
        if (trim($providerMessageId) === '' || trim($address) === '') {
            throw new ProviderNonsense('A delivery report names the message and the address.');
        }
    }
}
