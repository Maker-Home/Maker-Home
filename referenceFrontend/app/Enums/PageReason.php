<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Why a write answers with a page, or to a script, and not through FormOutcome with the notice
 * (docs/codingStandards.md, Pages: a write's answer, rule 4, and the forms marked data-mh-page). The list
 * is fixed: a write that answers with a page for any other reason answers through FormOutcome. A
 * controller names its reason with App\Support\Admin\RespondsWith.
 */
enum PageReason: string
{
    /** The answer is another record, or another address. */
    case OtherAddress = 'otherAddress';

    /** The answer is the next step of a flow, such as joining, checkout or signing while joining. */
    case FlowStep = 'flowStep';

    /** The form holds a sign-in secret. */
    case SignInSecret = 'signInSecret';

    /** The form takes a payment. */
    case Payment = 'payment';

    /** The answer shows a secret once. */
    case ShownOnce = 'shownOnce';

    /** The answer is a file to download. */
    case Download = 'download';

    /** The write signs the person out. */
    case SignOut = 'signOut';

    /** The answer is the dialog that confirms it is the person. */
    case ConfirmItIsYou = 'confirmItIsYou';

    /** The write is a call a page's script makes, and its answer is read by that script. */
    case ScriptCall = 'scriptCall';
}
