<?php

declare(strict_types=1);

namespace Tests\Support\Integrations\Conformance\Broken;

/**
 * The ways {@see BrokenWebhookReceiver} is broken on purpose, each a rule of the webhook receiver's
 * conformance suite that it then breaks.
 */
enum BrokenReceiverFlaw: string
{
    /** Asking back decides from the call's body alone and asks its sender nothing. */
    case JudgesByBody = 'judgesByBody';

    /** Asking back asks an address the call names, in place of the one its settings fix. */
    case AsksTheCallsAddress = 'asksTheCallsAddress';

    /** The door asks the sender, for any caller. */
    case AsksAtTheDoor = 'asksAtTheDoor';

    /** Asking back asks its sender twice about one call. */
    case AsksTwice = 'asksTwice';

    /** A call proven by asking back is named by no sender's id. */
    case NamesNoCall = 'namesNoCall';

    /** A call proven by asking back is named by when it arrived, so the same call sent again is named another. */
    case NamesByArrival = 'namesByArrival';

    /** Every call to be asked back says its signature verified. */
    case SaysSigned = 'saysSigned';

    /** No call to be asked back says its signature verified, though it did. */
    case SaysUnsigned = 'saysUnsigned';

    /** Processing has its effect again whatever idempotency key it is handed. */
    case ForgetsTheKey = 'forgetsTheKey';
}
