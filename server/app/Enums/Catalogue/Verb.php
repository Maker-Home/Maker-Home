<?php

declare(strict_types=1);

namespace App\Enums\Catalogue;

/**
 * The catalogue of verbs (API-1, API-10): each verb a custom method's path may end in, the catalogue
 * `x-catalogues.verbs`.
 *
 * A custom method is a POST whose path's last word is a case of this enum, and a word that is not one is
 * never a verb. The verb is the action of the permission the operation asks. A verb's name is an
 * imperative verb in lowerCamelCase, with its noun where the verb alone would not say what. It holds none
 * of the words with, for, by, from, of, to and at as a word of its own, and it does not begin with get,
 * list, create, update or delete; three keep a preposition by name, which the standards test lists.
 * Adding a verb is adding a case here, kept by hand.
 */
enum Verb: string
{
    case SendEmailConfirmationLink = 'sendEmailConfirmationLink';

    case RequestReauthentication = 'requestReauthentication';

    case Reset = 'reset';

    case ChangeSignInAddress = 'changeSignInAddress';

    case Identify = 'identify';

    case Merge = 'merge';

    case MergeWithSignIn = 'mergeWithSignIn';

    case Suspend = 'suspend';

    case Reinstate = 'reinstate';

    case Accept = 'accept';

    case Decline = 'decline';

    case Cancel = 'cancel';

    case ChangePricingLevel = 'changePricingLevel';

    case Reactivate = 'reactivate';

    case End = 'end';

    case SendSetUpLink = 'sendSetUpLink';

    case SetTemporaryPassword = 'setTemporaryPassword';

    case Preview = 'preview';

    case PreviewNeeds = 'previewNeeds';

    case Take = 'take';

    case Release = 'release';

    case Resolve = 'resolve';

    case SendTest = 'sendTest';

    case Answer = 'answer';

    case Replace = 'replace';

    case Enable = 'enable';

    case Disable = 'disable';

    case Test = 'test';

    case Refuse = 'refuse';

    case Replay = 'replay';

    case Retry = 'retry';

    case Connect = 'connect';

    case FinishConnection = 'finishConnection';

    case Disconnect = 'disconnect';

    case Repost = 'repost';

    case SettleGoneRecord = 'settleGoneRecord';

    case Confirm = 'confirm';

    case ReleaseCredit = 'releaseCredit';

    case Settle = 'settle';

    case Pay = 'pay';

    case RecordHandedOverMethods = 'recordHandedOverMethods';

    case SwitchBiller = 'switchBiller';

    case Complete = 'complete';

    case Save = 'save';

    case QuotePrice = 'quotePrice';

    case Pause = 'pause';

    case Resume = 'resume';

    case Subscribe = 'subscribe';

    case Unsubscribe = 'unsubscribe';

    case ExportPersonalData = 'exportPersonalData';

    case ConfirmEmpty = 'confirmEmpty';

    case PreviewTake = 'previewTake';

    case Renew = 'renew';

    case ChargeDue = 'chargeDue';

    case Close = 'close';

    case Hold = 'hold';

    case SendReminder = 'sendReminder';

    case Assign = 'assign';

    case Send = 'send';

    case CancelSend = 'cancelSend';

    case InstallRelease = 'installRelease';

    case Unlock = 'unlock';

    case Lock = 'lock';

    case TakeOutOfService = 'takeOutOfService';

    case ReturnToService = 'returnToService';

    case Publish = 'publish';

    case Repeat = 'repeat';

    case Message = 'message';

    case MarkPosted = 'markPosted';

    case ResetUrl = 'resetUrl';

    case ConfirmAddress = 'confirmAddress';

    case AcknowledgeNoShow = 'acknowledgeNoShow';

    case ReissuePass = 'reissuePass';

    case SubmitAttendance = 'submitAttendance';

    case Approve = 'approve';

    case ExcuseNoShow = 'excuseNoShow';

    case ClearNoShowExcuse = 'clearNoShowExcuse';

    case Lift = 'lift';

    case Correct = 'correct';

    case Start = 'start';

    case Void = 'void';

    case Rebuild = 'rebuild';

    case Revoke = 'revoke';

    case Check = 'check';

    case Reopen = 'reopen';

    case Submit = 'submit';

    case Withdraw = 'withdraw';

    case Retire = 'retire';

    case Move = 'move';

    case Review = 'review';

    case AddPerson = 'addPerson';

    case SignAgreement = 'signAgreement';

    case Sign = 'sign';

    case Invoke = 'invoke';

    /**
     * The words a screen shows for the verb: its name split into words, the first capitalized, or its
     * written label where splitting the name gives the wrong words.
     */
    public function label(): string
    {
        if ($this === self::SendSetUpLink) {
            return 'Send set-up link';
        }
        $words = strtolower((string) preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', ' ', $this->value));

        return ucfirst($words);
    }
}
