<?php

declare(strict_types=1);

namespace Tests\Support\Standards;

use App\Http\Middleware\CheckPermission;

/**
 * The censuses of the path rule ({@see PathRule}, docs/codingStandards.md, API): what passes only by name, each
 * line with its reason, as the API's paths stand once every operation declares its permission by its route. A
 * new line is one a reviewer reads, and a line whose route is gone fails.
 */
final class PathCensus
{
    /**
     * The parts, by address with each id written `*`, with the methods that end on each: the one thing of its
     * type that a record keeps, set whole by a PUT, changed by a PATCH or cleared by a DELETE.
     *
     * @var array<string, list<string>>
     */
    public const array PARTS = [
        '/people/*/password' => ['PUT'],
        '/people/*/courseFields' => ['PATCH'],
        '/people/*/dateOfBirth' => ['PUT'],
        '/people/*/legalName' => ['PUT'],
        '/people/*/note' => ['PUT'],
        '/people/*/photo' => ['PUT', 'DELETE'],
        '/people/*/privatePhoto' => ['PUT'],
        '/people/*/profileFields' => ['PUT'],
        '/memberships/*/graceExtension' => ['PUT', 'DELETE'],
        '/people/*/textConsent' => ['PUT', 'DELETE'],
        '/integrationKeys/*/allowedNetworks' => ['PUT', 'DELETE'],
        '/plugins/*/settings' => ['PATCH'],
        '/organization/logo' => ['PUT', 'DELETE'],
        '/courses/*/lineTypes/*/taxClass' => ['PUT'],
        '/events/*/lineTypes/*/taxClass' => ['PUT'],
        '/items/*/taxClass' => ['PUT'],
        '/lineTypes/*/taxClass' => ['PUT'],
        '/agreementSignatures/*/scan' => ['PUT'],
        '/purchases/*/discountCode' => ['PUT', 'DELETE'],
        '/taskLists/*/tasks/*/assignee' => ['PUT', 'DELETE'],
        '/purchases/*/donation' => ['PUT', 'DELETE'],
        '/addressSubscriptions' => ['PUT'],
        // Switched off with the website directory's routes (routes/api/personProfile.php).
        // '/people/*/websiteDirectoryListing' => ['PUT'],
        '/documents/*/signing' => ['PUT', 'DELETE'],
        '/memberships/*/renewalByInvoice' => ['PUT', 'DELETE'],
        '/memberships/*/renewalHold' => ['DELETE'],
        '/people/*/referralCode' => ['PUT'],
        '/payments/*/providerReference' => ['PUT'],
        '/legacySubscriptions/*/membership' => ['PUT'],
        '/hardware/*/health' => ['PUT'],
        '/hardware/*/credentialTypes' => ['PUT'],
        '/hardware/*/location' => ['PUT', 'DELETE'],
        '/hardware/*/screen' => ['PUT'],
        '/hardware/*/settings' => ['PUT'],
        '/tools/*/ageLines' => ['PUT'],
        '/tools/*/requirements' => ['PUT'],
        '/areas/*/ageLines' => ['PUT'],
        '/areas/*/hours' => ['PUT'],
        '/areas/*/requirements' => ['PUT'],
        '/courses/*/picture' => ['PUT', 'DELETE'],
        '/courses/*/text' => ['PATCH'],
        '/events/*/links' => ['PUT'],
        '/events/*/picture' => ['PUT', 'DELETE'],
        '/events/*/text' => ['PATCH'],
        '/eventPublishers/*/defaults' => ['PUT'],
        '/eventRegistrations/*/completion' => ['PUT', 'DELETE'],
        '/eventRegistrations/*/noShow' => ['PUT', 'DELETE'],
        '/courses/*/payArrangement' => ['PUT'],
        '/events/*/payArrangement' => ['PUT', 'DELETE'],
        '/certifications/*/permissions' => ['PUT'],
    ];

    /**
     * The collections set or removed whole, by operation, with the method, the path and the reason.
     *
     * @var array<string, array{method: string, path: string, reason: string}>
     */
    public const array WHOLE_COLLECTIONS = [
        'endAllSignInSessions' => ['method' => 'DELETE', 'path' => '/people/{personId}/signInSessions', 'reason' => 'Signs the person out everywhere: every session of the collection ends, each of which is also ended at its own address. It sends nothing but the address, so it is a delete of the whole collection.'],
        'setEventInstructors' => ['method' => 'PUT', 'path' => '/events/{eventId}/instructors', 'reason' => 'Sets who teaches an event, the list whole: a list is replaced as one thing, as a part is. One instructor\'s photo is read under the same address.'],
    ];

    /**
     * The creates whose record is read at another address, by operation, with the path and what it makes.
     *
     * @var array<string, array{path: string, reason: string}>
     */
    public const array CREATES_READ_ELSEWHERE = [
        'startMembershipPurchase' => ['path' => '/plans/{planId}/purchases', 'reason' => 'It makes a purchase, read at /purchases.'],
        'addTaskNote' => ['path' => '/taskLists/{taskListKey}/tasks/{taskId}/notes', 'reason' => 'It makes a note of the task, read with the task.'],
        'beginPhoneConfirmation' => ['path' => '/people/{personId}/phoneConfirmations', 'reason' => 'It makes a phone confirmation, answered at its /answer.'],
        'receiveIncomingWebhook' => ['path' => '/plugins/{pluginId}/incomingWebhooks', 'reason' => 'It makes a stored incoming webhook, read at /incomingWebhooks.'],
        'addTaxRate' => ['path' => '/taxClasses/{taxClassKey}/taxes', 'reason' => 'It makes a rate of its tax class, read with the tax table.'],
        'signAgreement' => ['path' => '/people/{personId}/agreementSignatures', 'reason' => 'It makes an agreement signature, read with the signed agreements.'],
        'recordPaperSignature' => ['path' => '/people/{personId}/paperSignatures', 'reason' => 'It makes an agreement signature, read with the signed agreements.'],
        'startItemPurchase' => ['path' => '/items/{itemId}/purchases', 'reason' => 'It makes a purchase, read at /purchases.'],
        'signPurchaseAgreement' => ['path' => '/purchases/{purchaseId}/agreementSignatures', 'reason' => 'It makes an agreement signature, read with the person\'s signed agreements.'],
        'startPurchaseCheckout' => ['path' => '/purchases/{purchaseId}/checkouts', 'reason' => 'It makes a checkout, read at /checkouts.'],
        'runReport' => ['path' => '/reports/{reportKey}/runs', 'reason' => 'It makes a report run, read at /reportRuns.'],
        'addDisputeNote' => ['path' => '/disputes/{disputeId}/notes', 'reason' => 'It makes a note of the dispute, read with the dispute.'],
        'createHardwareSignatureRequest' => ['path' => '/hardware/current/signatureRequests', 'reason' => 'It makes a signature request, read at /signatureRequests.'],
        'scheduleClass' => ['path' => '/courses/{courseId}/classes', 'reason' => 'It makes an event, read at /events.'],
        'createSignatureRequest' => ['path' => '/eventCheckIns/{eventCheckInId}/signatureRequests', 'reason' => 'It makes a signature request, read at /signatureRequests.'],
        'acceptWaitlistOffer' => ['path' => '/eventWaitlistEntries/{eventWaitlistEntryId}/purchases', 'reason' => 'It makes a purchase, read at /purchases.'],
        'signSignatureRequestAgreement' => ['path' => '/signatureRequests/{signatureRequestId}/agreementSignatures', 'reason' => 'It makes an agreement signature, read with the person\'s signed agreements.'],
        'appealNoShow' => ['path' => '/eventRegistrations/{eventRegistrationId}/noShowAppeals', 'reason' => 'It makes a no-show appeal, read at /noShowAppeals.'],
        'createCertificationDocument' => ['path' => '/certifications/{certificationId}/documents', 'reason' => 'It makes a document, read at /documents.'],
        'createInvoiceAdjustment' => ['path' => '/invoices/{invoiceId}/adjustments', 'reason' => 'It makes an adjustment of a line, read with its invoice.'],
        'recordExternalPayment' => ['path' => '/invoices/{invoiceId}/payments', 'reason' => 'It makes a payment made outside, read at /payments.'],
        'recordExternalRefund' => ['path' => '/payments/{paymentId}/refunds', 'reason' => 'It makes a refund made outside, read with its payment.'],
        'orderRefund' => ['path' => '/payments/{paymentId}/refundOrders', 'reason' => 'It makes a refund order, read at /refundOrders.'],
        'createReimbursementRequest' => ['path' => '/people/{personId}/reimbursementRequests', 'reason' => 'It makes a reimbursement request, read at /reimbursementRequests.'],
        'sendAdminMessage' => ['path' => '/people/{personId}/adminMessages', 'reason' => 'It makes an admin\'s message to the person, whose deliveries are read at /messages, each naming its writer.'],
    ];

    /**
     * The steps of a first-party frontend's sign-in flow, by the address they are under, with the operations
     * there and the reason. A step is a first-party POST under one of these addresses.
     *
     * @var array<string, array{operations: list<string>, reason: string}>
     */
    public const array SIGN_IN_FLOWS = [
        '/frontendSignIns' => ['operations' => ['issueSignInCode', 'signInWithPassword', 'signOutFrontendBrowser', 'pressSignInLink', 'requestSignInLink', 'setPasswordFromLink', 'openSignInLink', 'confirmSignInAddressFromLink', 'undoSignInAddressFromLink', 'confirmMessageAddressFromLink', 'answerSecondFactorStep', 'beginSecondFactorStep'], 'reason' => 'A browser\'s sign-in on a first-party frontend, which ends in the one-time code the client exchanges at the token address: the person\'s side of OAuth 2\'s authorization code grant (RFC 6749, section 4.1). How the server authenticates the person is outside that standard (its section 3.1), so the steps are the sign-in pages\' own, one for one (API-13).'],
        '/frontendReauthentications' => ['operations' => ['answerReauthenticationByLink', 'openReauthenticationLink', 'answerReauthentication', 'sendReauthenticationLink', 'giveSecondFactorAgain', 'beginSecondFactorAgain'], 'reason' => 'A reauthentication in a first-party frontend\'s dialog (SEC-59): the same steps for a person signed in already. A passkey\'s answer is WebAuthn\'s assertion in two calls, the options with their challenge and then the authenticator\'s answer (Web Authentication Level 2, section 7.2), which is why each is a begin and an answer.'],
        '/people/*/ownSignInAddressChanges' => ['operations' => ['requestOwnSignInAddressChange'], 'reason' => 'A person\'s own change of sign-in address, which waits for the link sent to the new address (MEM-21). The step that confirms it is the link\'s own.'],
        '/people/*/authenticatorSetUps' => ['operations' => ['beginAuthenticatorSetUp'], 'reason' => 'The same two steps for an authenticator app: a secret shown, then confirmAuthenticatorSetUp with the first code it makes. The code is TOTP (RFC 6238), which leaves the set-up out of its scope, so the two steps are the sign-in pages\' own.'],
        '/people/*/recoveryCodeSets' => ['operations' => ['makeRecoveryCodes'], 'reason' => 'A set of recovery codes, made whole and shown once. Nothing reads it afterwards.'],
        '/people/*/passkeySetUps' => ['operations' => ['beginPasskeySetUp'], 'reason' => 'WebAuthn\'s registration ceremony (Web Authentication Level 2, section 7.1): the server gives the options with their challenge and keeps them until registerPasskey brings the authenticator\'s answer.'],
    ];

    /**
     * The routes declared a part of their record ({@see CheckPermission::partOf()}), by
     * operation, with the type of part: one of its own facts or files, or a note or a picture added to it.
     *
     * @var array<string, PartType>
     */
    public const array PART_OF = [
        'addDisputeNote' => PartType::Note,
        'addItemPicture' => PartType::Picture,
        'addTaskNote' => PartType::Note,
        'addViolationFile' => PartType::File,
        'addRecoveryCaseNote' => PartType::Note,
        'addTaxRate' => PartType::Fact,
        'clearHardwareLocation' => PartType::Fact,
        'clearIntegrationKeyAllowedNetworks' => PartType::Fact,
        'clearTaskAssignee' => PartType::Fact,
        'readReimbursementReceipt' => PartType::Picture,
        'clearRegistrationCompletion' => PartType::Fact,
        'clearRegistrationNoShow' => PartType::Fact,
        'removeCoursePicture' => PartType::Picture,
        'removeDocumentFile' => PartType::File,
        'removeEventPicture' => PartType::Picture,
        'removeItemPicture' => PartType::Picture,
        'removePersonPhoto' => PartType::Picture,
        'removeViolationFile' => PartType::File,
        'readViolationFile' => PartType::File,
        'setTaskAssignee' => PartType::Fact,
    ];
}
