<?php

declare(strict_types=1);

namespace Tests\Support\Integrations\Conformance\Broken;

/**
 * The ways the fake payment plugin is broken on purpose in {@see BrokenPaymentSuite}, each a rule of the
 * payment interface's conformance suite that it then breaks.
 */
enum BrokenPaymentFlaw: string
{
    /** A checkout completed again after its method was removed saves a method anew. */
    case SavesAgainAfterRemoval = 'savesAgainAfterRemoval';

    /** A refund finds its charge by the payment company's id alone, whatever reference it names. */
    case RefundsByCompanyIdAlone = 'refundsByCompanyIdAlone';

    /** A refund finds its charge by the system's reference alone, whatever id it names. */
    case RefundsByReferenceAlone = 'refundsByReferenceAlone';

    /** What is kept of a call about a saved card holds the cardholder's name beside the card's hints. */
    case KeepsASavedCardsHolder = 'keepsASavedCardsHolder';
}
