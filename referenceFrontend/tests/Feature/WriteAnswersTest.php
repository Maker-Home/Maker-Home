<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Admin\AdminFeedback;
use App\Services\Admin\FormOutcome;
use Illuminate\Routing\Router;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * A write is answered through FormOutcome (docs/codingStandards.md, Pages). Every route that is not a
 * read is walked, and its controller is read, comments removed, for each rule:
 * - `answer`: it, or a service its constructor takes, names FormOutcome, or it carries `#[AnswersWith]`;
 * - `redirect`: it builds no redirect of its own (a RedirectResponse, the helpers redirect(), back() and
 *   to_route(), the facade Redirect or the Redirector), unless it carries `#[AnswersWith]`, whose page
 *   may be reached by one;
 * - `abort`: it calls no abort(), abort_if() or abort_unless(), and throws no error of HTTP;
 * - `flash`: it flashes nothing to the session.
 * And every class of the frontend is read for the rule `feedback`: no class but FormOutcome writes
 * AdminFeedback (its done(), refused(), sentBack() or keep()).
 *
 * What breaks a rule today is named in {@see NOT_MOVED}, each list in order. A name there that now
 * keeps the rule fails the test, so each list only shrinks.
 *
 * It holds a rule over the whole contract or the whole code, so it is in the group rules, which `mh test rules`
 * runs before every change is landed.
 */
#[Group('rules')]
final class WriteAnswersTest extends TestCase
{
    /**
     * The controllers, by their names under App\Http\Controllers, and for `feedback` the classes, by
     * their names under App, that break each rule, each list in order.
     *
     * @var array<string, list<string>>
     */
    private const array NOT_MOVED = [
        'answer' => [
            'Admin\\Announcements\\ReviewAnnouncement',
            'Admin\\Clients\\RemoveClient',
            'Admin\\Closures\\ReviewClosure',
            'Admin\\Closures\\ReviewLiftClosure',
            'Admin\\Closures\\ShowClosureEvents',
            'Admin\\Courses\\AddCourseInstructor',
            'Admin\\Documents\\AddDocumentFile',
            'Admin\\Hooks\\AddWebhookSubscription',
            'Admin\\Hooks\\ChangeWebhookSubscription',
            'Admin\\Hooks\\RefuseIncomingWebhook',
            'Admin\\Hooks\\RemoveWebhookSubscription',
            'Admin\\Hooks\\ReplayIncomingWebhook',
            'Admin\\Hooks\\ReplayWebhookDelivery',
            'Admin\\Imports\\LinkImportedRecord',
            'Admin\\Imports\\SettleGoneImportRecord',
            'Admin\\Imports\\StartImportRun',
            'Admin\\Imports\\UnlinkImportedRecord',
            'Admin\\Jobs\\RemoveScheduledJob',
            'Admin\\Jobs\\RetryJobQueueItem',
            'Admin\\Jobs\\ScheduleJob',
            'Admin\\Keys\\ReplaceIntegrationKey',
            'Admin\\Keys\\RevokeIntegrationKey',
            'Admin\\Limits\\BlockAddress',
            'Admin\\Limits\\PausePublicCheckout',
            'Admin\\Limits\\ResumePublicCheckout',
            'Admin\\Limits\\UnblockAddress',
            'Admin\\MailingLists\\ChangeMailingListCharge',
            'Admin\\Notifications\\PreviewNotification',
            'Admin\\Notifications\\SendNotificationTest',
            'Admin\\Plugins\\ChangePluginSettings',
            'Admin\\Plugins\\DisablePlugin',
            'Admin\\Plugins\\EnablePlugin',
            'Admin\\Plugins\\TestPlugin',
            'Admin\\Roles\\ChangeRole',
            'Admin\\Roles\\EndGivenRole',
            'Admin\\Roles\\RetireRole',
            'Admin\\Roles\\ReviewRoleChange',
            'Admin\\Roles\\SaveShellAccess',
            'Admin\\SearchEngine\\RebuildSearchCopy',
            'Admin\\Sessions\\EndAllSignInSessions',
            'Admin\\Sessions\\EndSignInSession',
            'Admin\\Sessions\\MakePersonalToken',
            'Admin\\Sessions\\ResetSecondFactor',
            'Admin\\Sessions\\RevokePersonalToken',
            'Admin\\Settings\\ChangeSetting',
            'Admin\\Settings\\ClearSetting',
            'Admin\\Settings\\SetOrganizationLogo',
            'Admin\\Settings\\SetSetting',
            'Admin\\Store\\AddItemPicture',
            'Admin\\System\\RetryMigrationSteps',
            'Checkout\\CompleteCheckout',
            'Checkout\\RetryCheckout',
            'ConfirmLink\\RequestReauthenticationLink',
            'Feedback\\SendFeedback',
            'Hardware\\Tablet\\CancelTabletSigning',
            'Hardware\\Tablet\\CheckInAtTablet',
            'Hardware\\Tablet\\MakeTabletSignatureRequest',
            'Hardware\\Tablet\\MarkTabletSigningHidden',
            'Hardware\\Tablet\\ScanAtTablet',
            'Hardware\\Tablet\\ScanToSignAtTablet',
            'Hardware\\Tablet\\ShowTabletClass',
            'Kit\\SaveSampleForm',
            'Kit\\SendInPlaceSample',
            'Kit\\SendPermissionsSample',
            'Kit\\SendRosterSample',
            'Kit\\SendScanSample',
            'Portal\\Badge\\EnrollPhone',
            'Portal\\Onboarding\\Grant',
            'Portal\\Passkeys\\RegisterPasskey',
            'Portal\\SecondFactors\\ConfirmAuthenticatorSetUp',
            'Portal\\SignInSecurity\\ChangePassword',
            'Portal\\SignInSecurity\\ChangeSignInAddress',
            'Portal\\SignInSecurity\\SendReauthenticationLink',
            'Portal\\Teaching\\Practice\\KeepPracticeDone',
            'Portal\\Teaching\\Practice\\PracticeChangeRequests',
            'Portal\\Teaching\\Practice\\PracticeMarks',
            'Portal\\Teaching\\Practice\\PracticePresses',
            'Public\\Events\\ClearPanelDonation',
            'Public\\Events\\FinishWithEventPurchase',
            'Public\\Events\\MovedPurchaseAgreement',
            'Public\\Join\\FinishWithJoining',
            'Public\\Join\\MovedJoiningAgreement',
            'Public\\Links\\PayByLink',
            'Public\\Lists\\ChangeAddressSubscriptions',
            'Public\\Lists\\ConfirmListSubscription',
            'Public\\MembershipInvitation\\AnswerMembershipInvitation',
            'Public\\NoShowAppeals\\SendNoShowAppealLink',
            'Reauthentication\\ConfirmPage',
            'Search\\ShowSearchResults',
            'SignIn\\Links\\AskForLink',
            'SignIn\\Links\\PressLink',
            'SignIn\\Links\\SetNewPassword',
            'SignIn\\SecondFactor\\AnswerSecondFactorStep',
            'SignIn\\SignInWithPassword',
            'SignIn\\SignOut',
            'Theme\\ChooseTheme',
            'Tours\\KeepTourTaken',
            'edirectController',
        ],
        'redirect' => [
            'Admin\\Announcements\\ChangeAnnouncement',
            'Admin\\Announcements\\ReviewAnnouncement',
            'Admin\\Broadcasts\\PreviewBroadcast',
            'Admin\\Broadcasts\\SendBroadcast',
            'Admin\\Broadcasts\\SendBroadcastTest',
            'Admin\\Certifications\\CreateCertificationDocument',
            'Admin\\Certifications\\ReviewCertificationPermissions',
            'Admin\\Certifications\\SaveCertificationPermissions',
            'Admin\\Closures\\ReviewLiftClosure',
            'Admin\\Courses\\ChangeCourse',
            'Admin\\Courses\\CreateCourse',
            'Admin\\DirectorySyncs\\AddDirectorySync',
            'Admin\\Documents\\AddDocumentFile',
            'Admin\\Documents\\ChangeDocument',
            'Admin\\Documents\\CreateDocument',
            'Admin\\Documents\\SetDocumentSigning',
            'Admin\\Events\\ChangeEvent',
            'Admin\\Events\\CorrectTimeEntry',
            'Admin\\Events\\CreateEvent',
            'Admin\\Hardware\\AddHardware',
            'Admin\\Hardware\\StartDemonstration',
            'Admin\\Hardware\\UpdateAllHardware',
            'Admin\\Hardware\\UpdateHardware',
            'Admin\\Hardware\\UploadHardwareRelease',
            'Admin\\Hooks\\ChangeWebhookSubscription',
            'Admin\\Imports\\StartImportRun',
            'Admin\\Keys\\ChangeIntegrationKey',
            'Admin\\Keys\\MakeIntegrationKey',
            'Admin\\Limits\\BlockAddress',
            'Admin\\Limits\\PausePublicCheckout',
            'Admin\\MailingLists\\SaveMailingList',
            'Admin\\Memberships\\ChangeMembershipPlan',
            'Admin\\Memberships\\GiveFreeMonths',
            'Admin\\Money\\Invoices\\ChargeInvoice',
            'Admin\\Money\\PaymentSettings\\SetImportedPaymentsPlugin',
            'Admin\\Money\\PaymentSettings\\SetPluginPriorities',
            'Admin\\Money\\PaymentSettings\\SetPluginUse',
            'Admin\\Notifications\\ChangeNotification',
            'Admin\\Notifications\\PreviewNotification',
            'Admin\\People\\AttachScan',
            'Admin\\People\\ChangePerson',
            'Admin\\People\\RecordIdentityCheck',
            'Admin\\People\\RecordPaperSignature',
            'Admin\\Places\\ChangePlace',
            'Admin\\Places\\SavePlace',
            'Admin\\Plugins\\ChangePluginSettings',
            'Admin\\Plugins\\TestPlugin',
            'Admin\\Reports\\CreateReportSchedule',
            'Admin\\Reports\\RunReport',
            'Admin\\Roles\\ChangeGivenRole',
            'Admin\\Roles\\GiveRole',
            'Admin\\Sessions\\EndAllSignInSessions',
            'Admin\\Sessions\\EndSignInSession',
            'Admin\\Settings\\SetOrganizationLogo',
            'Admin\\Store\\AddItemPicture',
            'Admin\\Store\\AssignItem',
            'Checkout\\CompleteCheckout',
            'Checkout\\RetryCheckout',
            'Hardware\\SetUpHardware',
            'Hardware\\Tablet\\CancelTabletSigning',
            'Hardware\\Tablet\\ShowTabletClass',
            'Kit\\SaveSampleForm',
            'Kit\\SendInPlaceSample',
            'Kit\\SendPermissionsSample',
            'Kit\\SendRosterSample',
            'Kit\\SendScanSample',
            'Portal\\Agreements\\SignAgreement',
            'Portal\\Agreements\\SignChildAgreement',
            'Portal\\Membership\\ChangeMembershipPlan',
            'Portal\\Notifications\\AnswerPhoneConfirmation',
            'Portal\\Notifications\\BeginPhoneConfirmation',
            'Portal\\Onboarding\\IdentifyByScan',
            'Portal\\Onboarding\\RecordIdentityCheck',
            'Portal\\Onboarding\\RecordPaperSignature',
            'Portal\\Onboarding\\SaveStatedAge',
            'Portal\\Onboarding\\ScanBadge',
            'Portal\\Onboarding\\SetPrivatePhoto',
            'Portal\\Passkeys\\RegisterPasskey',
            'Portal\\Payments\\PayWithNewCard',
            'Portal\\Payments\\PayWithSavedMethod',
            'Portal\\Payments\\SaveMethod',
            'Portal\\Profile\\UpdateProfile',
            'Portal\\SecondFactors\\ConfirmAuthenticatorSetUp',
            'Portal\\Security\\EndAllSignInSessions',
            'Portal\\Security\\EndSignInSession',
            'Portal\\Security\\MakePersonalToken',
            'Portal\\Store\\BuyItem',
            'Portal\\Store\\KeepRecurringItem',
            'Portal\\Store\\SaveCardToBuy',
            'Portal\\Store\\SaveCardToKeep',
            'Portal\\Teaching\\ChangeCourseText',
            'Portal\\Teaching\\Practice\\PracticeChangeRequests',
            'Portal\\Teaching\\Practice\\PracticeMarks',
            'Portal\\Teaching\\Practice\\PracticePresses',
            'Public\\Donations\\GiveDonation',
            'Public\\Donations\\PayForDonation',
            'Public\\Events\\ApplyEventPurchaseCode',
            'Public\\Events\\ApplyPanelCode',
            'Public\\Events\\ChangeEventPurchaseAddress',
            'Public\\Events\\ClearEventPurchaseDonation',
            'Public\\Events\\ClearPanelDonation',
            'Public\\Events\\FinishEventPurchase',
            'Public\\Events\\FinishWithEventPurchase',
            'Public\\Events\\LetSeatsGo',
            'Public\\Events\\MovedPurchaseAgreement',
            'Public\\Events\\PayForEventPurchase',
            'Public\\Events\\RegisterForEvent',
            'Public\\Events\\RemoveEventPurchaseCode',
            'Public\\Events\\SetEventPurchaseDonation',
            'Public\\Events\\SetPanelDonation',
            'Public\\Events\\SignPurchaseAgreement',
            'Public\\Events\\StartEventPurchase',
            'Public\\Events\\TakeWaitlistSeat',
            'Public\\Join\\CancelJoining',
            'Public\\Join\\ChangeJoiningAddress',
            'Public\\Join\\ClearJoiningDonation',
            'Public\\Join\\CompleteJoining',
            'Public\\Join\\FinishWithJoining',
            'Public\\Join\\MovedJoiningAgreement',
            'Public\\Join\\PayForJoining',
            'Public\\Join\\SetJoiningDonation',
            'Public\\Join\\SignJoiningAgreement',
            'Public\\Join\\StartJoining',
            'Public\\Links\\PayByLink',
            'Public\\Lists\\ChangeAddressSubscriptions',
            'Public\\Lists\\ConfirmListSubscription',
            'Public\\Lists\\RequestListSubscription',
            'Public\\MembershipInvitation\\AnswerMembershipInvitation',
            'Public\\NoShowAppeals\\SendNoShowAppealLink',
            'Public\\Registrations\\CancelManagedRegistration',
            'Public\\Registrations\\ConfirmAddress',
            'Public\\Signing\\SignSignatureRequest',
            'Public\\Waitlist\\LeaveWaitlistPlace',
            'Public\\Waitlist\\TakeOfferedSeat',
            'SignIn\\Links\\AskForLink',
            'SignIn\\SignInWithPassword',
            'SignIn\\SignOut',
            'Theme\\ChooseTheme',
            'edirectController',
        ],
        'abort' => [
            'Admin\\Money\\Recovery\\ClearGraceExtension',
            'Admin\\Money\\Recovery\\ExtendGrace',
            'Admin\\Store\\MakeItemPictureFirst',
            'Checkout\\CompleteCheckout',
            'Checkout\\RetryCheckout',
            'Kit\\SendInPlaceSample',
            'Portal\\Teaching\\OfferToTeach',
            'Portal\\Teaching\\Practice\\PracticeMarks',
            'SignIn\\SecondFactor\\AnswerSecondFactorStep',
        ],
        'flash' => [
            'Admin\\Announcements\\ChangeAnnouncement',
            'Admin\\Announcements\\ReviewAnnouncement',
            'Admin\\BillingSwitch\\RefreshSwitchMember',
            'Admin\\Broadcasts\\SendBroadcast',
            'Admin\\Certifications\\CreateCertificationDocument',
            'Admin\\Certifications\\ReviewCertificationPermissions',
            'Admin\\Certifications\\SaveCertificationPermissions',
            'Admin\\Closures\\ReviewLiftClosure',
            'Admin\\Courses\\ChangeCourse',
            'Admin\\DirectorySyncs\\AddDirectorySync',
            'Admin\\Documents\\AddDocumentFile',
            'Admin\\Documents\\ChangeDocument',
            'Admin\\Documents\\CreateDocument',
            'Admin\\Documents\\SetDocumentSigning',
            'Admin\\Events\\ChangeEvent',
            'Admin\\Events\\CorrectTimeEntry',
            'Admin\\Hardware\\AddHardware',
            'Admin\\Hardware\\StartDemonstration',
            'Admin\\Hardware\\UpdateAllHardware',
            'Admin\\Hardware\\UploadHardwareRelease',
            'Admin\\Keys\\ChangeIntegrationKey',
            'Admin\\Keys\\MakeIntegrationKey',
            'Admin\\Limits\\BlockAddress',
            'Admin\\Limits\\PausePublicCheckout',
            'Admin\\MailingLists\\SaveMailingList',
            'Admin\\Memberships\\GiveFreeMonths',
            'Admin\\People\\ChangePerson',
            'Admin\\People\\CreatePerson',
            'Admin\\People\\RecordIdentityCheck',
            'Admin\\People\\RecordPaperSignature',
            'Admin\\Places\\ChangePlace',
            'Admin\\Places\\SavePlace',
            'Admin\\Reports\\CreateReportSchedule',
            'Admin\\Roles\\ChangeGivenRole',
            'Admin\\Roles\\GiveRole',
            'Admin\\Store\\AddItemPicture',
            'Admin\\Store\\AssignItem',
            'Kit\\SaveSampleForm',
            'Kit\\SendInPlaceSample',
            'Kit\\SendPermissionsSample',
            'Portal\\Onboarding\\RecordIdentityCheck',
            'Portal\\Onboarding\\RecordPaperSignature',
            'Portal\\Passkeys\\RegisterPasskey',
            'Portal\\Profile\\UpdateProfile',
            'Portal\\SecondFactors\\ConfirmAuthenticatorSetUp',
            'Portal\\Security\\MakePersonalToken',
            'Public\\Events\\ApplyPanelCode',
            'Public\\Events\\ChangeEventPurchaseAddress',
            'Public\\Events\\ClearPanelDonation',
            'Public\\Events\\RegisterForEvent',
            'Public\\Events\\RemovePanelCode',
            'Public\\Events\\SetEventPurchaseDonation',
            'Public\\Events\\SetPanelDonation',
            'Public\\Events\\StartEventPurchase',
            'Public\\Join\\ChangeJoiningAddress',
            'Public\\Join\\SetJoiningDonation',
            'Public\\Lists\\ChangeAddressSubscriptions',
            'Public\\MembershipInvitation\\AnswerMembershipInvitation',
            'Public\\NoShowAppeals\\SendNoShowAppealLink',
            'Public\\Registrations\\ConfirmAddress',
            'Public\\Signing\\SignSignatureRequest',
            'SignIn\\Links\\AskForLink',
        ],
        'feedback' => [
            'Http\\Controllers\\Admin\\Announcements\\ChangeAnnouncement',
            'Http\\Controllers\\Admin\\Announcements\\ReviewAnnouncement',
            'Http\\Controllers\\Admin\\Broadcasts\\PreviewBroadcast',
            'Http\\Controllers\\Admin\\Broadcasts\\SendBroadcast',
            'Http\\Controllers\\Admin\\Broadcasts\\SendBroadcastTest',
            'Http\\Controllers\\Admin\\Certifications\\CreateCertificationDocument',
            'Http\\Controllers\\Admin\\Certifications\\ReviewCertificationPermissions',
            'Http\\Controllers\\Admin\\Certifications\\SaveCertificationPermissions',
            'Http\\Controllers\\Admin\\Closures\\ReviewLiftClosure',
            'Http\\Controllers\\Admin\\Courses\\ChangeCourse',
            'Http\\Controllers\\Admin\\Courses\\CreateCourse',
            'Http\\Controllers\\Admin\\DirectorySyncs\\AddDirectorySync',
            'Http\\Controllers\\Admin\\Documents\\AddDocumentFile',
            'Http\\Controllers\\Admin\\Documents\\ChangeDocument',
            'Http\\Controllers\\Admin\\Documents\\CreateDocument',
            'Http\\Controllers\\Admin\\Documents\\SetDocumentSigning',
            'Http\\Controllers\\Admin\\Events\\ChangeEvent',
            'Http\\Controllers\\Admin\\Events\\CorrectTimeEntry',
            'Http\\Controllers\\Admin\\Events\\CreateEvent',
            'Http\\Controllers\\Admin\\Events\\EventPictureInput',
            'Http\\Controllers\\Admin\\Events\\ReissueRegistrantPass',
            'Http\\Controllers\\Admin\\Hardware\\AddHardware',
            'Http\\Controllers\\Admin\\Hardware\\StartDemonstration',
            'Http\\Controllers\\Admin\\Hardware\\UpdateAllHardware',
            'Http\\Controllers\\Admin\\Hardware\\UpdateHardware',
            'Http\\Controllers\\Admin\\Hardware\\UploadHardwareRelease',
            'Http\\Controllers\\Admin\\Hooks\\ChangeWebhookSubscription',
            'Http\\Controllers\\Admin\\Imports\\StartImportRun',
            'Http\\Controllers\\Admin\\Keys\\ChangeIntegrationKey',
            'Http\\Controllers\\Admin\\Keys\\MakeIntegrationKey',
            'Http\\Controllers\\Admin\\Limits\\BlockAddress',
            'Http\\Controllers\\Admin\\Limits\\PausePublicCheckout',
            'Http\\Controllers\\Admin\\MailingLists\\SaveMailingList',
            'Http\\Controllers\\Admin\\Memberships\\GiveFreeMonths',
            'Http\\Controllers\\Admin\\Money\\MoneyForms',
            'Http\\Controllers\\Admin\\Money\\PaymentSettings\\SetImportedPaymentsPlugin',
            'Http\\Controllers\\Admin\\Money\\PaymentSettings\\SetPluginPriorities',
            'Http\\Controllers\\Admin\\Money\\PaymentSettings\\SetPluginUse',
            'Http\\Controllers\\Admin\\Notifications\\ChangeNotification',
            'Http\\Controllers\\Admin\\Notifications\\PreviewNotification',
            'Http\\Controllers\\Admin\\People\\AttachScan',
            'Http\\Controllers\\Admin\\People\\ChangePerson',
            'Http\\Controllers\\Admin\\People\\PersonPhotoInput',
            'Http\\Controllers\\Admin\\People\\RecordIdentityCheck',
            'Http\\Controllers\\Admin\\People\\RecordPaperSignature',
            'Http\\Controllers\\Admin\\Places\\ChangePlace',
            'Http\\Controllers\\Admin\\Places\\SavePlace',
            'Http\\Controllers\\Admin\\Plugins\\ChangePluginSettings',
            'Http\\Controllers\\Admin\\Plugins\\TestPlugin',
            'Http\\Controllers\\Admin\\Reports\\CreateReportSchedule',
            'Http\\Controllers\\Admin\\Roles\\ChangeGivenRole',
            'Http\\Controllers\\Admin\\Roles\\GiveRole',
            'Http\\Controllers\\Admin\\Settings\\SetOrganizationLogo',
            'Http\\Controllers\\Admin\\Store\\AddItemPicture',
            'Http\\Controllers\\Admin\\Store\\AssignItem',
            'Http\\Controllers\\Checkout\\CompleteCheckout',
            'Http\\Controllers\\Checkout\\RetryCheckout',
            'Http\\Controllers\\Hardware\\SetUpHardware',
            'Http\\Controllers\\Kit\\SaveSampleForm',
            'Http\\Controllers\\Kit\\SendInPlaceSample',
            'Http\\Controllers\\Kit\\SendScanSample',
            'Http\\Controllers\\Portal\\Agreements\\ShowChildAgreement',
            'Http\\Controllers\\Portal\\Agreements\\ShowSignAgreement',
            'Http\\Controllers\\Portal\\Agreements\\SignAgreement',
            'Http\\Controllers\\Portal\\Agreements\\SignChildAgreement',
            'Http\\Controllers\\Portal\\Onboarding\\IdentifyByScan',
            'Http\\Controllers\\Portal\\Onboarding\\RecordIdentityCheck',
            'Http\\Controllers\\Portal\\Onboarding\\RecordPaperSignature',
            'Http\\Controllers\\Portal\\Onboarding\\ScanBadge',
            'Http\\Controllers\\Portal\\Onboarding\\SetPrivatePhoto',
            'Http\\Controllers\\Portal\\Passkeys\\RegisterPasskey',
            'Http\\Controllers\\Portal\\Profile\\UpdateProfile',
            'Http\\Controllers\\Portal\\Registrations\\ReissuePass',
            'Http\\Controllers\\Portal\\SecondFactors\\ConfirmAuthenticatorSetUp',
            'Http\\Controllers\\Portal\\Security\\MakePersonalToken',
            'Http\\Controllers\\Portal\\Teaching\\ChangeCourseText',
            'Http\\Controllers\\Public\\Events\\RegisterForEvent',
            'Http\\Controllers\\Public\\Events\\SetEventPurchaseDonation',
            'Http\\Controllers\\Public\\Events\\SetPanelDonation',
            'Http\\Controllers\\Public\\Join\\SetJoiningDonation',
            'Http\\Controllers\\Public\\Join\\SignJoiningAgreement',
            'Http\\Controllers\\Public\\Links\\OpenPayLink',
            'Http\\Controllers\\Public\\Links\\PayByLink',
            'Http\\Controllers\\Public\\Lists\\ChangeAddressSubscriptions',
            'Http\\Controllers\\Public\\Lists\\ConfirmListSubscription',
            'Http\\Controllers\\Public\\Lists\\OpenListLink',
            'Http\\Controllers\\Public\\Lists\\RequestListSubscription',
            'Http\\Controllers\\Public\\MembershipInvitation\\AnswerMembershipInvitation',
            'Http\\Controllers\\Public\\NoShowAppeals\\SendNoShowAppealLink',
            'Http\\Controllers\\Public\\Registrations\\OpenRegistrationLink',
            'Http\\Controllers\\Public\\Signing\\SignSignatureRequest',
            'Http\\Controllers\\Public\\Waitlist\\OpenWaitlistLink',
            'Http\\Controllers\\SignIn\\SignInWithPassword',
            'Services\\Admin\\AdminAnswers',
            'Services\\Admin\\IntegrationScreenAnswers',
            'Services\\Admin\\Reauthentications',
            'Services\\Admin\\SystemScreenAnswers',
            'Services\\Events\\RosterActions',
            'Services\\Portal\\SecurityForms',
            'Services\\SignIn\\LinkPages',
            'Support\\Admin\\SeveralCallSave',
            'Support\\Hardware\\TabletAnswers',
        ],
    ];

    /** The methods of AdminFeedback that write. */
    private const string WRITES = '(?:done|refused|sentBack|keep)';

    public function test_every_write_is_answered_through_form_outcome(): void
    {
        $found = $this->walk();

        $this->assertGreaterThan(300, count($this->writeControllers()), 'Every route that is not a read is walked.');
        foreach (self::NOT_MOVED as $rule => $notMoved) {
            $sorted = $notMoved;
            sort($sorted);
            $this->assertSame($sorted, array_values(array_unique($notMoved)), "The list {$rule} of NOT_MOVED is in order, each name once.");
            $this->assertSame([], array_values(array_diff($found[$rule], $notMoved)), "Each of these breaks the rule {$rule}: answer through FormOutcome.");
            $this->assertSame([], array_values(array_diff($notMoved, $found[$rule])), "Each of these keeps the rule {$rule} now: take it out of NOT_MOVED.");
        }
    }

    public function test_the_check_finds_a_write_answered_by_hand_and_passes_one_through_form_outcome(): void
    {
        $byHand = <<<'PHP'
            <?php
            /** Answered through FormOutcome, the comment says, which is not read. */
            final readonly class AddPicture
            {
                public function __construct(private AdminFeedback $feedback, private Pictures $pictures) {}

                public function __invoke(Request $request): RedirectResponse
                {
                    if ($request->input('picture') === null) {
                        abort(404);
                    }
                    $this->feedback->done('The picture was added.');
                    $request->session()->flash('_old_input', []);

                    return new RedirectResponse('/back', 303);
                }
            }
            PHP;
        $service = <<<'PHP'
            <?php
            final readonly class Pictures
            {
                public function __construct(private FormOutcome $outcome) {}
            }
            PHP;
        $throughOutcome = <<<'PHP'
            <?php
            final readonly class RemovePicture
            {
                public function __construct(private FormOutcome $outcome) {}

                public function __invoke(Request $request): RedirectResponse
                {
                    return $this->outcome->done($request, '/back', 'The picture was removed.');
                }
            }
            PHP;
        $page = <<<'PHP'
            <?php
            #[AnswersWith(PageReason::ShownOnce)]
            final readonly class ReplaceKey
            {
                public function __invoke(Request $request): RedirectResponse
                {
                    return redirect('/shown');
                }
            }
            PHP;

        $this->assertSame(['answer', 'redirect', 'abort', 'flash'], $this->faults($this->code($byHand), []));
        $this->assertSame(['redirect', 'abort', 'flash'], $this->faults($this->code($byHand), [$this->code($service)]), 'A service the constructor takes that names FormOutcome is the one path.');
        $this->assertSame([], $this->faults($this->code($throughOutcome), []));
        $this->assertSame([], $this->faults($this->code($page), []), 'A write that says why it answers with a page may be sent there.');
        $this->assertTrue($this->writesFeedback($this->code($byHand)));
        $this->assertFalse($this->writesFeedback($this->code('<?php $notice = app(AdminFeedback::class)->notice();')), 'Reading what was kept is not writing it.');
        $this->assertTrue($this->writesFeedback($this->code('<?php app(\App\Services\Admin\AdminFeedback::class)->refused($refusal);')));
    }

    /**
     * The names that break each rule, each list in order.
     *
     * @return array<string, list<string>>
     */
    private function walk(): array
    {
        $found = array_fill_keys(array_keys(self::NOT_MOVED), []);
        foreach ($this->writeControllers() as $class) {
            $reflection = new \ReflectionClass($class);
            $dependencies = [];
            foreach ($reflection->getConstructor()?->getParameters() ?? [] as $parameter) {
                $type = $parameter->getType();
                $taken = $type instanceof \ReflectionNamedType ? $type->getName() : '';
                if (str_starts_with($taken, 'App\\') && ! str_starts_with($taken, 'App\\ApiClient\\') && class_exists($taken)) {
                    $dependencies[] = $this->code((string) file_get_contents((string) (new \ReflectionClass($taken))->getFileName()));
                }
            }
            foreach ($this->faults($this->code((string) file_get_contents((string) $reflection->getFileName())), $dependencies) as $rule) {
                $found[$rule][] = substr($class, strlen('App\\Http\\Controllers\\'));
            }
        }
        $walk = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path(), \FilesystemIterator::SKIP_DOTS));
        foreach ($walk as $file) {
            if (! $file instanceof \SplFileInfo || ! str_ends_with($file->getFilename(), '.php')) {
                continue;
            }
            $name = str_replace('/', '\\', substr($file->getPathname(), strlen(app_path()) + 1, -4));
            if (! str_starts_with($name, 'ApiClient\\') && ! in_array('App\\'.$name, [FormOutcome::class, AdminFeedback::class], true) && $this->writesFeedback($this->code((string) file_get_contents($file->getPathname())))) {
                $found['feedback'][] = $name;
            }
        }
        foreach ($found as $rule => $names) {
            sort($names);
            $found[$rule] = $names;
        }

        return $found;
    }

    /**
     * The controllers of the routes that are not reads, each once.
     *
     * @return list<class-string>
     */
    private function writeControllers(): array
    {
        $controllers = [];
        foreach ($this->app->make(Router::class)->getRoutes()->getRoutes() as $route) {
            if (array_diff($route->methods(), ['GET', 'HEAD', 'OPTIONS']) === []) {
                continue;
            }
            $class = $route->getControllerClass();
            if ($class === null || ! class_exists($class)) {
                $this->fail("The write {$route->uri()} has a controller of its own.");
            }
            $controllers[$class] = true;
        }

        return array_keys($controllers);
    }

    /**
     * The rules a controller breaks, in the order of NOT_MOVED.
     *
     * @param  string  $code  The controller's code, as {@see code()} gives it.
     * @param  list<string>  $dependencies  The code of each class of the frontend its constructor takes.
     * @return list<string>
     */
    private function faults(string $code, array $dependencies): array
    {
        $page = preg_match('/#\[ \\\\?(?:App\\\\Support\\\\Admin\\\\)?AnswersWith \(/', $code) === 1;
        $named = static fn (string $code): bool => preg_match('/(?<![\w\\\\])(?:\\\\?App\\\\Services\\\\Admin\\\\)?FormOutcome\b/', $code) === 1;
        $called = '(?<!-> )(?<!\?-> )(?<!:: )(?<!function )';
        $faults = [];
        if (! $page && ! $named($code) && array_filter($dependencies, $named) === []) {
            $faults[] = 'answer';
        }
        if (! $page && preg_match('/new [\w\\\\]*RedirectResponse\b|'.$called.'\b(?:redirect|back|to_route) \(|\bRedirect ::|[\w\\\\]*\bRedirector\b/', $code) === 1) {
            $faults[] = 'redirect';
        }
        if (preg_match('/'.$called.'\babort(?:_if|_unless)? \(|throw new [\w\\\\]*HttpException\b/', $code) === 1) {
            $faults[] = 'abort';
        }
        if (preg_match('/-> (?:flash|flashOnly|flashExcept|flashInput|reflash|withInput|withErrors) \(/', $code) === 1) {
            $faults[] = 'flash';
        }

        return $faults;
    }

    /**
     * Whether a class writes AdminFeedback: calls a method that writes on a value it takes as one, or on
     * one the container gives it.
     *
     * @param  string  $code  The class's code, as {@see code()} gives it.
     */
    private function writesFeedback(string $code): bool
    {
        preg_match_all('/\bAdminFeedback \$(\w+)/', $code, $held);
        foreach ($held[1] as $name) {
            if (preg_match('/\$(?:this -> )?'.$name.' -> '.self::WRITES.' \(/', $code) === 1) {
                return true;
            }
        }

        return preg_match('/\b(?:app|resolve) \( [\w\\\\]*AdminFeedback :: class \) -> '.self::WRITES.' \(/', $code) === 1;
    }

    /**
     * A PHP source as the rules read it: its tokens but its comments and its white space, one space
     * between each two.
     *
     * @param  string  $php  The source.
     */
    private function code(string $php): string
    {
        $tokens = array_filter(\PhpToken::tokenize($php), static fn (\PhpToken $token): bool => ! $token->is([T_COMMENT, T_DOC_COMMENT, T_WHITESPACE, T_OPEN_TAG]));

        return implode(' ', array_map(static fn (\PhpToken $token): string => $token->text, $tokens));
    }
}
