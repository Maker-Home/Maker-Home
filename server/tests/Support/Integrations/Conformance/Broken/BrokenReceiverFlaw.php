<?php

declare(strict_types=1);

namespace Tests\Support\Integrations\Conformance\Broken;

/**
 * The ways {@see BrokenWebhookReceiver} is broken on purpose, each a rule of the webhook receiver's
 * conformance suite that it then breaks; the last two are the ways its suite's subclass,
 * {@see BrokenReceiverSuite}, is.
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

    /** Asked back while its sender cannot be reached or answers with an error, it refuses the call. */
    case RefusesWhileTheSenderIsDown = 'refusesWhileTheSenderIsDown';

    /** A call to be asked back says its signature verified whenever it carries one, verified or not. */
    case SaysSignedForAnySignature = 'saysSignedForAnySignature';

    /** Asking back refuses a call whose session was made long before the call arrived. */
    case AppliesAnAgeRule = 'appliesAnAgeRule';

    /** A refused call's reason holds a card's number. */
    case ReasonHoldsACard = 'reasonHoldsACard';

    /** A proven call's sender's id holds a card's number. */
    case SenderIdHoldsACard = 'senderIdHoldsACard';

    /** The subclass gives no call to be asked back, though the receiver asks back. */
    case GivesNoCallToAskBack = 'givesNoCallToAskBack';

    /** The subclass says the receiver's manifest does not declare asking back, though it proves by asking back. */
    case DeclaresNoAskingBack = 'declaresNoAskingBack';

    /**
     * Its sender signs a call and signs no time into it, so it proves at the door with no age rule, and it
     * names no call it proves.
     */
    case SignsNoTimeAndNamesNoCall = 'signsNoTimeAndNamesNoCall';
}
