<?php

declare(strict_types=1);

namespace Tests\Support\Standards;

/**
 * Where a comment is not yet read for a word of what was, for the standards test's rule `commentHistory`
 * ({@see StandardsChecker}): nothing in a comment says what was (docs/codingStandards.md, Comments,
 * documentation and voice). The comments are read one area at a time, and {@see NOT_READ} is the list of
 * the folders, and the files that stand in a type folder itself, whose comments nobody has read yet. It
 * starts as every folder the rule reads, and the package that reads an area's comments takes that area's
 * entries out of it when it lands, so the list shrinks to nothing. A file under a listed folder, or
 * listed itself, is not read.
 *
 * A comment is read, and nothing else: a string literal, a test's name and a sentence a person reads on a
 * screen are not comments. A PHP file's comments are what PHP's own tokenizer calls a comment or a doc
 * comment. A Blade template's are its own, `{{-- --}}`, and HTML's, `<!-- -->`. A Go file's are `//` to the
 * end of the line and a block comment, outside a string or a rune. Each word of {@see WORDS} is found in any case,
 * as a whole word.
 *
 * The migrations, which are never edited once they ran, lock files, the libraries copied in whole, a
 * license, the Arduino sketch and the documents are not read.
 */
final class CommentHistoryAllowlist
{
    /** @var list<string> The words of what was, each found in any case as a whole word. */
    public const array WORDS = [
        'no longer', 'used to', 'where it was', 'was once', 'previously', 'formerly', 'until now', 'not yet',
        'as built', 'is built', 'is not built', 'proposed', '@since',
    ];

    /**
     * @var list<string> The folders, and the files in a type folder itself, whose comments are not yet read, by
     *                   their path from the repository's root. A folder ends in a slash.
     */
    public const array NOT_READ = [
        // The server's app, a folder for each part under each of Laravel's type folders, and the files that stand in a type folder itself.
        'server/app/Console/Commands/Access/',
        'server/app/Console/Commands/Admin/',
        'server/app/Console/Commands/Api/',
        'server/app/Console/Commands/Backup/',
        'server/app/Console/Commands/Catalogues/',
        'server/app/Console/Commands/Client/',
        'server/app/Console/Commands/Config/',
        'server/app/Console/Commands/Db/',
        'server/app/Console/Commands/Dev/',
        'server/app/Console/Commands/Hardware/',
        'server/app/Console/Commands/Lint/',
        'server/app/Console/Commands/OneOff/',
        'server/app/Console/Commands/Plugins/',
        'server/app/Console/Commands/Scheduling/',
        'server/app/Console/Commands/Search/',
        'server/app/Console/Commands/SignIn/',
        'server/app/Console/Commands/Stubs/',
        'server/app/Console/Commands/Test/',
        'server/app/Console/Commands/Update/',
        'server/app/Console/Front/',
        'server/app/Enums/Access/',
        'server/app/Enums/Accounting/',
        'server/app/Enums/Activity/',
        'server/app/Enums/Agreements/',
        'server/app/Enums/Announcements/',
        'server/app/Enums/Audit/',
        'server/app/Enums/Backups/',
        'server/app/Enums/Billing/',
        'server/app/Enums/BillingSwitch/',
        'server/app/Enums/Broadcasts/',
        'server/app/Enums/Catalogue/',
        'server/app/Enums/Certifications/',
        'server/app/Enums/CheckoutGuard/',
        'server/app/Enums/Checkouts/',
        'server/app/Enums/Closures/',
        'server/app/Enums/Contract/',
        'server/app/Enums/DirectorySyncs/',
        'server/app/Enums/FrontendSignIn/',
        'server/app/Enums/Hardware/',
        'server/app/Enums/Hooks/',
        'server/app/Enums/IdentityChecks/',
        'server/app/Enums/IncomingWebhooks/',
        'server/app/Enums/InstructorApplications/',
        'server/app/Enums/InstructorPay/',
        'server/app/Enums/IntegrationKeys/',
        'server/app/Enums/Integrations/',
        'server/app/Enums/JobQueue/',
        'server/app/Enums/Ledger/',
        'server/app/Enums/LegacySubscriptions/',
        'server/app/Enums/MailingLists/',
        'server/app/Enums/Memberships/',
        'server/app/Enums/Metrics/',
        'server/app/Enums/NoShows/',
        'server/app/Enums/Notifications/',
        'server/app/Enums/PaymentReports/',
        'server/app/Enums/Payments/',
        'server/app/Enums/People/',
        'server/app/Enums/PeopleSets/',
        'server/app/Enums/Permissions/',
        'server/app/Enums/Pricing/',
        'server/app/Enums/Programs/',
        'server/app/Enums/Purchases/',
        'server/app/Enums/RateLimits/',
        'server/app/Enums/ReadIn/',
        'server/app/Enums/Recovery/',
        'server/app/Enums/Referrals/',
        'server/app/Enums/Registrations/',
        'server/app/Enums/Reimbursements/',
        'server/app/Enums/Reports/',
        'server/app/Enums/Requirements/',
        'server/app/Enums/Scheduling/',
        'server/app/Enums/Search/',
        'server/app/Enums/SecondFactor/',
        'server/app/Enums/SessionChangeRequests/',
        'server/app/Enums/SessionListings/',
        'server/app/Enums/SessionRequests/',
        'server/app/Enums/SessionReviews/',
        'server/app/Enums/Sessions/',
        'server/app/Enums/ShadowBilling/',
        'server/app/Enums/SignIn/',
        'server/app/Enums/SignInPages/',
        'server/app/Enums/System/',
        'server/app/Enums/Tasks/',
        'server/app/Enums/TeachingOffers/',
        'server/app/Enums/Violations/',
        'server/app/Http/Controllers/Api/Audit/',
        'server/app/Http/Controllers/Api/Badges/',
        'server/app/Http/Controllers/Api/BlockedAddresses/',
        'server/app/Http/Controllers/Api/Calendar/',
        'server/app/Http/Controllers/Api/Clients/',
        'server/app/Http/Controllers/Api/DiscountCodeClaims/',
        'server/app/Http/Controllers/Api/FrontendAuthenticators/',
        'server/app/Http/Controllers/Api/FrontendPasskeys/',
        'server/app/Http/Controllers/Api/FrontendReauthentication/',
        'server/app/Http/Controllers/Api/FrontendSecondFactorAgain/',
        'server/app/Http/Controllers/Api/FrontendSecondFactorStep/',
        'server/app/Http/Controllers/Api/FrontendSecurity/',
        'server/app/Http/Controllers/Api/FrontendSignIn/',
        'server/app/Http/Controllers/Api/FrontendSignInLinks/',
        'server/app/Http/Controllers/Api/GraceExtensions/',
        'server/app/Http/Controllers/Api/IntegrationKeys/',
        'server/app/Http/Controllers/Api/Jobs/',
        'server/app/Http/Controllers/Api/Links/',
        'server/app/Http/Controllers/Api/RateLimits/',
        'server/app/Http/Controllers/Api/Recovery/',
        'server/app/Http/Controllers/Api/SignIn/',
        'server/app/Http/Controllers/Api/System/',
        'server/app/Http/Controllers/SignIn/',
        'server/app/Http/Controllers/Stage/',
        'server/app/Http/Controllers/System/',
        'server/app/Http/Middleware/SignIn/',
        'server/app/Http/Middleware/SignInPages/',
        'server/app/Http/Requests/Audit/',
        'server/app/Http/Requests/Badges/',
        'server/app/Http/Requests/BlockedAddresses/',
        'server/app/Http/Requests/Calendar/',
        'server/app/Http/Requests/Clients/',
        'server/app/Http/Requests/DiscountCodeClaims/',
        'server/app/Http/Requests/FrontendAuthenticators/',
        'server/app/Http/Requests/FrontendPasskeys/',
        'server/app/Http/Requests/FrontendReauthentication/',
        'server/app/Http/Requests/FrontendSecondFactorAgain/',
        'server/app/Http/Requests/FrontendSecondFactorStep/',
        'server/app/Http/Requests/FrontendSecurity/',
        'server/app/Http/Requests/FrontendSignIn/',
        'server/app/Http/Requests/FrontendSignInLinks/',
        'server/app/Http/Requests/GraceExtensions/',
        'server/app/Http/Requests/Hours/',
        'server/app/Http/Requests/IntegrationKeys/',
        'server/app/Http/Requests/Jobs/',
        'server/app/Http/Requests/Links/',
        'server/app/Http/Requests/RateLimits/',
        'server/app/Http/Requests/Recovery/',
        'server/app/Http/Requests/SignIn/',
        'server/app/Http/Requests/SignInPages/',
        'server/app/Http/Requests/System/',
        'server/app/Http/Resources/Audit/',
        'server/app/Http/Resources/Backups/',
        'server/app/Http/Resources/Badges/',
        'server/app/Http/Resources/Calendar/',
        'server/app/Http/Resources/Challenges/',
        'server/app/Http/Resources/FrontendAuthenticators/',
        'server/app/Http/Resources/FrontendPasskeys/',
        'server/app/Http/Resources/FrontendReauthentication/',
        'server/app/Http/Resources/FrontendSecondFactorAgain/',
        'server/app/Http/Resources/FrontendSecondFactorStep/',
        'server/app/Http/Resources/FrontendSecurity/',
        'server/app/Http/Resources/FrontendSignIn/',
        'server/app/Http/Resources/FrontendSignInLinks/',
        'server/app/Http/Resources/Hours/',
        'server/app/Http/Resources/IntegrationKeys/',
        'server/app/Http/Resources/Jobs/',
        'server/app/Http/Resources/Links/',
        'server/app/Http/Resources/RateLimits/',
        'server/app/Http/Resources/Recovery/',
        'server/app/Http/Resources/SignIn/',
        'server/app/Http/Resources/System/',
        'server/app/Jobs/Access/',
        'server/app/Jobs/Accounting/',
        'server/app/Jobs/Agreements/',
        'server/app/Jobs/Announcements/',
        'server/app/Jobs/Api/',
        'server/app/Jobs/Backups/',
        'server/app/Jobs/Billing/',
        'server/app/Jobs/BillingSwitch/',
        'server/app/Jobs/Broadcasts/',
        'server/app/Jobs/Certifications/',
        'server/app/Jobs/CheckoutGuard/',
        'server/app/Jobs/Checkouts/',
        'server/app/Jobs/Closures/',
        'server/app/Jobs/DirectorySyncs/',
        'server/app/Jobs/Hooks/',
        'server/app/Jobs/IncomingWebhooks/',
        'server/app/Jobs/InstructorPay/',
        'server/app/Jobs/IntegrationKeys/',
        'server/app/Jobs/Integrations/',
        'server/app/Jobs/JobQueue/',
        'server/app/Jobs/Ledger/',
        'server/app/Jobs/LegacySubscriptions/',
        'server/app/Jobs/MailingLists/',
        'server/app/Jobs/Memberships/',
        'server/app/Jobs/NoShows/',
        'server/app/Jobs/Notifications/',
        'server/app/Jobs/PaymentReports/',
        'server/app/Jobs/Payments/',
        'server/app/Jobs/People/',
        'server/app/Jobs/Permissions/',
        'server/app/Jobs/Purchases/',
        'server/app/Jobs/RateLimits/',
        'server/app/Jobs/ReadIn/',
        'server/app/Jobs/Recovery/',
        'server/app/Jobs/Referrals/',
        'server/app/Jobs/Registrations/',
        'server/app/Jobs/Reports/',
        'server/app/Jobs/Scheduling/',
        'server/app/Jobs/Search/',
        'server/app/Jobs/SessionChangeRequests/',
        'server/app/Jobs/SessionListings/',
        'server/app/Jobs/SessionRequests/',
        'server/app/Jobs/Sessions/',
        'server/app/Jobs/ShadowBilling/',
        'server/app/Jobs/SignIn/',
        'server/app/Jobs/SignInPages/',
        'server/app/Jobs/System/',
        'server/app/Jobs/Tasks/',
        'server/app/Jobs/TeachingOffers/',
        'server/app/Jobs/Violations/',
        'server/app/Models/Areas/',
        'server/app/Models/Concerns/',
        'server/app/Models/HardwareReleases/',
        'server/app/Models/IntegrationKeys/',
        'server/app/Models/RateLimits/',
        'server/app/Models/Recovery/',
        'server/app/Models/SecondFactor/',
        'server/app/Models/SignIn/',
        'server/app/Models/SignInPages/',
        'server/app/Models/System/',
        'server/app/Models/Tools/',
        'server/app/Services/Api/',
        'server/app/Services/Audit/',
        'server/app/Services/Backups/',
        'server/app/Services/Challenges/',
        'server/app/Services/Contract/',
        'server/app/Services/Database/',
        'server/app/Services/FirstParty/',
        'server/app/Services/FrontendAuthenticators/',
        'server/app/Services/FrontendReauthentication/',
        'server/app/Services/HardwareReleases/',
        'server/app/Services/Includes/',
        'server/app/Services/IntegrationKeys/',
        'server/app/Services/JobQueue/',
        'server/app/Services/RateLimits/',
        'server/app/Services/Recovery/',
        'server/app/Services/SecondFactor/',
        'server/app/Services/SecondFactorPages/',
        'server/app/Services/SignIn/',
        'server/app/Services/SignInPages/',
        'server/app/Services/Stubs/',
        'server/app/Services/System/',
        'server/app/Support/Access/',
        'server/app/Support/AccessCards/',
        'server/app/Support/Accounting/',
        'server/app/Support/Activity/',
        'server/app/Support/Agreements/',
        'server/app/Support/Announcements/',
        'server/app/Support/Api/',
        'server/app/Support/Areas/',
        'server/app/Support/Audit/',
        'server/app/Support/Backups/',
        'server/app/Support/Badges/',
        'server/app/Support/Billing/',
        'server/app/Support/BillingSwitch/',
        'server/app/Support/Broadcasts/',
        'server/app/Support/CalendarFeeds/',
        'server/app/Support/Certifications/',
        'server/app/Support/Challenges/',
        'server/app/Support/CheckoutGuard/',
        'server/app/Support/Checkouts/',
        'server/app/Support/Closures/',
        'server/app/Support/Contract/',
        'server/app/Support/Database/',
        'server/app/Support/Demand/',
        'server/app/Support/Dev/',
        'server/app/Support/DirectorySyncs/',
        'server/app/Support/FirstParty/',
        'server/app/Support/FrontendAuthenticators/',
        'server/app/Support/FrontendReauthentication/',
        'server/app/Support/Hardware/',
        'server/app/Support/HardwareReleases/',
        'server/app/Support/Hooks/',
        'server/app/Support/Hours/',
        'server/app/Support/Includes/',
        'server/app/Support/IncomingWebhooks/',
        'server/app/Support/InstructorApplications/',
        'server/app/Support/InstructorPay/',
        'server/app/Support/IntegrationKeys/',
        'server/app/Support/Integrations/',
        'server/app/Support/JobQueue/',
        'server/app/Support/Joining/',
        'server/app/Support/Ledger/',
        'server/app/Support/LegacySubscriptions/',
        'server/app/Support/Lists/',
        'server/app/Support/MailingLists/',
        'server/app/Support/Memberships/',
        'server/app/Support/Metrics/',
        'server/app/Support/Money/',
        'server/app/Support/NoShows/',
        'server/app/Support/Notifications/',
        'server/app/Support/PaymentReports/',
        'server/app/Support/Payments/',
        'server/app/Support/People/',
        'server/app/Support/PeopleSets/',
        'server/app/Support/Permissions/',
        'server/app/Support/Pricing/',
        'server/app/Support/Programs/',
        'server/app/Support/Purchases/',
        'server/app/Support/RateLimits/',
        'server/app/Support/ReadIn/',
        'server/app/Support/Recovery/',
        'server/app/Support/Referrals/',
        'server/app/Support/Registrations/',
        'server/app/Support/Reimbursements/',
        'server/app/Support/Reports/',
        'server/app/Support/Requirements/',
        'server/app/Support/Scheduling/',
        'server/app/Support/Search/',
        'server/app/Support/SecondFactor/',
        'server/app/Support/SecondFactorPages/',
        'server/app/Support/Secrets/',
        'server/app/Support/SessionChangeRequests/',
        'server/app/Support/SessionListings/',
        'server/app/Support/SessionRequests/',
        'server/app/Support/SessionReviews/',
        'server/app/Support/Sessions/',
        'server/app/Support/Settings/',
        'server/app/Support/ShadowBilling/',
        'server/app/Support/SignIn/',
        'server/app/Support/SignInPages/',
        'server/app/Support/Stage/',
        'server/app/Support/Stubs/',
        'server/app/Support/System/',
        'server/app/Support/Tasks/',
        'server/app/Support/TeachingOffers/',
        'server/app/Support/Tools/',
        'server/app/Support/Violations/',
        'server/app/Support/WebsiteDirectory/',
        'server/app/Console/OneOffCommand.php',
        'server/app/Console/OneOffRun.php',
        'server/app/Enums/ActorOrigin.php',
        'server/app/Enums/ActorType.php',
        'server/app/Enums/AddressVoucher.php',
        'server/app/Enums/AuditAction.php',
        'server/app/Enums/AuditClass.php',
        'server/app/Enums/AuditEntryType.php',
        'server/app/Enums/CallerType.php',
        'server/app/Enums/CredentialType.php',
        'server/app/Enums/DeferredRunOutcome.php',
        'server/app/Enums/DeferredStepState.php',
        'server/app/Enums/DeferredStepType.php',
        'server/app/Enums/EnvironmentName.php',
        'server/app/Enums/LogContextKey.php',
        'server/app/Enums/MigrationState.php',
        'server/app/Enums/MigrationStepsState.php',
        'server/app/Enums/MigrationStepState.php',
        'server/app/Enums/PersonAuthorizationType.php',
        'server/app/Enums/RefusalType.php',
        'server/app/Enums/SettingGroup.php',
        'server/app/Enums/SettingType.php',
        'server/app/Enums/StatementType.php',
        'server/app/Enums/WorkingTable.php',
        'server/app/Enums/WorkingTableWriter.php',
        'server/app/Enums/WriteVerb.php',
        'server/app/Providers/AccessCardsServiceProvider.php',
        'server/app/Providers/AccessServiceProvider.php',
        'server/app/Providers/AccountingServiceProvider.php',
        'server/app/Providers/AffiliationsServiceProvider.php',
        'server/app/Providers/AgreementsServiceProvider.php',
        'server/app/Providers/AnnouncementsServiceProvider.php',
        'server/app/Providers/ApiServiceProvider.php',
        'server/app/Providers/AuditServiceProvider.php',
        'server/app/Providers/BackupsServiceProvider.php',
        'server/app/Providers/BadgesServiceProvider.php',
        'server/app/Providers/BillingServiceProvider.php',
        'server/app/Providers/BillingSwitchServiceProvider.php',
        'server/app/Providers/BroadcastsServiceProvider.php',
        'server/app/Providers/CalendarFeedsServiceProvider.php',
        'server/app/Providers/CategoriesServiceProvider.php',
        'server/app/Providers/CertificationsServiceProvider.php',
        'server/app/Providers/ChallengesServiceProvider.php',
        'server/app/Providers/CheckoutGuardServiceProvider.php',
        'server/app/Providers/CheckoutsServiceProvider.php',
        'server/app/Providers/ClosuresServiceProvider.php',
        'server/app/Providers/ContractServiceProvider.php',
        'server/app/Providers/DatabaseServiceProvider.php',
        'server/app/Providers/DemandServiceProvider.php',
        'server/app/Providers/DirectorySyncsServiceProvider.php',
        'server/app/Providers/FirstPartyServiceProvider.php',
        'server/app/Providers/FrontendAuthenticatorsServiceProvider.php',
        'server/app/Providers/FrontendPasskeysServiceProvider.php',
        'server/app/Providers/FrontendReauthenticationServiceProvider.php',
        'server/app/Providers/HardwareServiceProvider.php',
        'server/app/Providers/HooksServiceProvider.php',
        'server/app/Providers/IdentityChecksServiceProvider.php',
        'server/app/Providers/IncomingWebhooksServiceProvider.php',
        'server/app/Providers/InstructorApplicationsServiceProvider.php',
        'server/app/Providers/InstructorPayReportsServiceProvider.php',
        'server/app/Providers/InstructorPayServiceProvider.php',
        'server/app/Providers/IntegrationKeysServiceProvider.php',
        'server/app/Providers/IntegrationsServiceProvider.php',
        'server/app/Providers/JobQueueServiceProvider.php',
        'server/app/Providers/JoiningServiceProvider.php',
        'server/app/Providers/LedgerServiceProvider.php',
        'server/app/Providers/LegacySubscriptionsServiceProvider.php',
        'server/app/Providers/MailingListsServiceProvider.php',
        'server/app/Providers/MembershipsServiceProvider.php',
        'server/app/Providers/MoneyReportsServiceProvider.php',
        'server/app/Providers/NoShowsServiceProvider.php',
        'server/app/Providers/NotificationsServiceProvider.php',
        'server/app/Providers/PaymentReportsServiceProvider.php',
        'server/app/Providers/PaymentsServiceProvider.php',
        'server/app/Providers/PeopleServiceProvider.php',
        'server/app/Providers/PermissionsServiceProvider.php',
        'server/app/Providers/PersonProfileServiceProvider.php',
        'server/app/Providers/PhoneConfirmationsServiceProvider.php',
        'server/app/Providers/PlacesServiceProvider.php',
        'server/app/Providers/PricingServiceProvider.php',
        'server/app/Providers/ProgramsServiceProvider.php',
        'server/app/Providers/PurchasesServiceProvider.php',
        'server/app/Providers/RateLimitsServiceProvider.php',
        'server/app/Providers/ReadInServiceProvider.php',
        'server/app/Providers/RecoveryReportsServiceProvider.php',
        'server/app/Providers/RecoveryServiceProvider.php',
        'server/app/Providers/ReferralsServiceProvider.php',
        'server/app/Providers/RegistrationsServiceProvider.php',
        'server/app/Providers/ReimbursementsServiceProvider.php',
        'server/app/Providers/ReportsServiceProvider.php',
        'server/app/Providers/SchedulingServiceProvider.php',
        'server/app/Providers/SearchServiceProvider.php',
        'server/app/Providers/SecondFactorPagesServiceProvider.php',
        'server/app/Providers/SecondFactorServiceProvider.php',
        'server/app/Providers/SessionChangeRequestsServiceProvider.php',
        'server/app/Providers/SessionListingsServiceProvider.php',
        'server/app/Providers/SessionRequestsServiceProvider.php',
        'server/app/Providers/SessionReviewsServiceProvider.php',
        'server/app/Providers/SessionsServiceProvider.php',
        'server/app/Providers/SettingsServiceProvider.php',
        'server/app/Providers/ShadowBillingServiceProvider.php',
        'server/app/Providers/SignInFlowsServiceProvider.php',
        'server/app/Providers/SignInPagesServiceProvider.php',
        'server/app/Providers/SignInServiceProvider.php',
        'server/app/Providers/SinglePurposeLinksServiceProvider.php',
        'server/app/Providers/StageServiceProvider.php',
        'server/app/Providers/StubsServiceProvider.php',
        'server/app/Providers/SupportServiceProvider.php',
        'server/app/Providers/SystemServiceProvider.php',
        'server/app/Providers/TasksServiceProvider.php',
        'server/app/Providers/TeachingOffersServiceProvider.php',
        'server/app/Providers/TimeEntriesServiceProvider.php',
        'server/app/Providers/ViolationsServiceProvider.php',
        'server/app/Support/ActedBy.php',
        'server/app/Support/CarbonClock.php',
        'server/app/Support/DeclaredDefaultSettings.php',
        'server/app/Support/FrontendLinks.php',
        'server/app/Support/FrontendPaths.php',
        'server/app/Support/PublicIdGenerator.php',
        'server/app/Support/PublicId.php',
        'server/app/Support/RecordKey.php',
        'server/app/Support/Refusal.php',
        'server/app/Support/RequestIds.php',
        'server/app/Support/SettingDeclaration.php',
        'server/app/Support/SettingDeclarations.php',
        'server/app/Support/SystemRandomSource.php',
        'server/app/Support/WebUrl.php',
        'server/app/Http/Middleware/AddServerTiming.php',
        'server/app/Http/Middleware/AlsoAsks.php',
        'server/app/Http/Middleware/ChangesCredentials.php',
        'server/app/Http/Middleware/CheckConnection.php',
        'server/app/Http/Middleware/CheckInput.php',
        'server/app/Http/Middleware/CheckKeyNetwork.php',
        'server/app/Http/Middleware/CheckPermission.php',
        'server/app/Http/Middleware/CheckPlainHttpCaller.php',
        'server/app/Http/Middleware/CheckReauthentication.php',
        'server/app/Http/Middleware/CheckRecordPermission.php',
        'server/app/Http/Middleware/CheckScope.php',
        'server/app/Http/Middleware/CountTarget.php',
        'server/app/Http/Middleware/DeclareRefusals.php',
        'server/app/Http/Middleware/FirstPartyOnly.php',
        'server/app/Http/Middleware/IdentifyCaller.php',
        'server/app/Http/Middleware/KeepIdempotency.php',
        'server/app/Http/Middleware/KeepRequestMemo.php',
        'server/app/Http/Middleware/KeepsOwnTransactions.php',
        'server/app/Http/Middleware/LimitPlainHttp.php',
        'server/app/Http/Middleware/LimitRequestSize.php',
        'server/app/Http/Middleware/LimitRequestTime.php',
        'server/app/Http/Middleware/MarkNoStore.php',
        'server/app/Http/Middleware/NoKeyYet.php',
        'server/app/Http/Middleware/PermissionRoute.php',
        'server/app/Http/Middleware/RateLimit.php',
        'server/app/Http/Middleware/RefuseUnknownInputIds.php',
        'server/app/Http/Middleware/RequireIdempotencyKey.php',
        'server/app/Http/Middleware/RequireIfMatch.php',
        'server/app/Http/Middleware/ResolveCallerAddress.php',
        'server/app/Http/Middleware/ResolveInputIds.php',
        'server/app/Http/Middleware/ResolvePathRecords.php',
        'server/app/Http/Middleware/RespondToOrigins.php',
        'server/app/Http/Middleware/RespondToPracticeSession.php',
        'server/app/Http/Middleware/SecureOnConnector.php',
        'server/app/Http/Middleware/SetResponseStatus.php',
        'server/app/Http/Middleware/TraceRequest.php',
        'server/app/Http/Middleware/WrapInTransaction.php',
        'server/app/Http/Requests/ApiRequest.php',
        'server/app/Http/Requests/DayRangeFields.php',
        'server/app/Http/Requests/OneLine.php',
        'server/app/Http/Requests/PagedListRequest.php',
        'server/app/Http/Requests/PagedRequest.php',
        'server/app/Http/Requests/PermissionListFields.php',
        'server/app/Http/Requests/RetiredFilter.php',
        'server/app/Http/Requests/TakesInclude.php',
        'server/app/Http/Resources/Reference.php',
        // The plugins, one each.
        'server/plugins/AffiniPay/Tests/',
        'server/plugins/FolderBackup/',
        'server/plugins/LocalDisk/',
        'server/plugins/Turnstile/',
        // The server's wiring, routes, fixtures and sign-in pages, and its tests.
        'server/bootstrap/',
        'server/config/',
        'server/routes/',
        'server/database/fixtures/',
        'server/resources/views/',
        'server/plugins/FolderBackup/Tests/',
        'server/plugins/GoogleCalendar/Tests/',
        'server/plugins/LocalDisk/Tests/',
        'server/plugins/PayPal/Tests/',
        'server/plugins/QuickBooks/Tests/',
        'server/plugins/SesEmail/Tests/',
        'server/plugins/Slack/Tests/',
        'server/plugins/Square/Tests/',
        'server/plugins/Turnstile/Tests/',
        'server/plugins/WildApricot/Tests/',
        'server/tests/',
        // The reference frontend's code, wiring, routes, views and tests.
        'referenceFrontend/app/ApiClient/',
        'referenceFrontend/app/Http/Controllers/Admin/Affiliations/',
        'referenceFrontend/app/Http/Controllers/Admin/ApiDocumentation/',
        'referenceFrontend/app/Http/Controllers/Admin/Audit/',
        'referenceFrontend/app/Http/Controllers/Admin/Backups/',
        'referenceFrontend/app/Http/Controllers/Admin/Broadcasts/',
        'referenceFrontend/app/Http/Controllers/Admin/Categories/',
        'referenceFrontend/app/Http/Controllers/Admin/Clients/',
        'referenceFrontend/app/Http/Controllers/Admin/Closures/',
        'referenceFrontend/app/Http/Controllers/Admin/Demand/',
        'referenceFrontend/app/Http/Controllers/Admin/DirectorySyncs/',
        'referenceFrontend/app/Http/Controllers/Admin/Documents/',
        'referenceFrontend/app/Http/Controllers/Admin/Hooks/',
        'referenceFrontend/app/Http/Controllers/Admin/InstructorPay/',
        'referenceFrontend/app/Http/Controllers/Admin/Jobs/',
        'referenceFrontend/app/Http/Controllers/Admin/Keys/',
        'referenceFrontend/app/Http/Controllers/Admin/Limits/',
        'referenceFrontend/app/Http/Controllers/Admin/Log/',
        'referenceFrontend/app/Http/Controllers/Admin/MailingLists/',
        'referenceFrontend/app/Http/Controllers/Admin/Memberships/',
        'referenceFrontend/app/Http/Controllers/Admin/Messages/',
        'referenceFrontend/app/Http/Controllers/Admin/NoShows/',
        'referenceFrontend/app/Http/Controllers/Admin/Notifications/',
        'referenceFrontend/app/Http/Controllers/Admin/Places/',
        'referenceFrontend/app/Http/Controllers/Admin/PluginInterfaces/',
        'referenceFrontend/app/Http/Controllers/Admin/Plugins/',
        'referenceFrontend/app/Http/Controllers/Admin/Presences/',
        'referenceFrontend/app/Http/Controllers/Admin/ProfileFields/',
        'referenceFrontend/app/Http/Controllers/Admin/Programs/',
        'referenceFrontend/app/Http/Controllers/Admin/Referrals/',
        'referenceFrontend/app/Http/Controllers/Admin/Reviews/',
        'referenceFrontend/app/Http/Controllers/Admin/Sessions/',
        'referenceFrontend/app/Http/Controllers/Admin/SignInSessions/',
        'referenceFrontend/app/Http/Controllers/Admin/Violations/',
        'referenceFrontend/app/Http/Controllers/Reauthentication/',
        'referenceFrontend/app/Http/Controllers/SignIn/',
        'referenceFrontend/app/Http/Middleware/',
        'referenceFrontend/bootstrap/',
        'referenceFrontend/config/',
        'referenceFrontend/resources/views/admin/affiliations/',
        'referenceFrontend/resources/views/admin/announcements/',
        'referenceFrontend/resources/views/admin/apiDocumentation/',
        'referenceFrontend/resources/views/admin/audit/',
        'referenceFrontend/resources/views/admin/backups/',
        'referenceFrontend/resources/views/admin/broadcasts/',
        'referenceFrontend/resources/views/admin/categories/',
        'referenceFrontend/resources/views/admin/clients/',
        'referenceFrontend/resources/views/admin/closures/',
        'referenceFrontend/resources/views/admin/demand/',
        'referenceFrontend/resources/views/admin/directorySyncs/',
        'referenceFrontend/resources/views/admin/documents/',
        'referenceFrontend/resources/views/admin/hooks/',
        'referenceFrontend/resources/views/admin/instructorPay/',
        'referenceFrontend/resources/views/admin/jobs/',
        'referenceFrontend/resources/views/admin/keys/',
        'referenceFrontend/resources/views/admin/limits/',
        'referenceFrontend/resources/views/admin/log/',
        'referenceFrontend/resources/views/admin/mailingLists/',
        'referenceFrontend/resources/views/admin/memberships/',
        'referenceFrontend/resources/views/admin/messages/',
        'referenceFrontend/resources/views/admin/noShows/',
        'referenceFrontend/resources/views/admin/notifications/',
        'referenceFrontend/resources/views/admin/places/',
        'referenceFrontend/resources/views/admin/pluginInterfaces/',
        'referenceFrontend/resources/views/admin/plugins/',
        'referenceFrontend/resources/views/admin/presences/',
        'referenceFrontend/resources/views/admin/profileFields/',
        'referenceFrontend/resources/views/admin/programs/',
        'referenceFrontend/resources/views/admin/referrals/',
        'referenceFrontend/resources/views/admin/reviews/',
        'referenceFrontend/resources/views/admin/sessions/',
        'referenceFrontend/resources/views/admin/shared/',
        'referenceFrontend/resources/views/admin/store/',
        'referenceFrontend/resources/views/admin/violations/',
        'referenceFrontend/resources/views/signIn/',
        'referenceFrontend/routes/web/admin.php',
        'referenceFrontend/routes/web/adminAccounting.php',
        'referenceFrontend/routes/web/adminAccounts.php',
        'referenceFrontend/routes/web/adminAffiliations.php',
        'referenceFrontend/routes/web/adminAnnouncements.php',
        'referenceFrontend/routes/web/adminApiDocumentation.php',
        'referenceFrontend/routes/web/adminAttendance.php',
        'referenceFrontend/routes/web/adminAudit.php',
        'referenceFrontend/routes/web/adminBackups.php',
        'referenceFrontend/routes/web/adminBilling.php',
        'referenceFrontend/routes/web/adminBillingSwitch.php',
        'referenceFrontend/routes/web/adminBroadcasts.php',
        'referenceFrontend/routes/web/adminCategories.php',
        'referenceFrontend/routes/web/adminCertifications.php',
        'referenceFrontend/routes/web/adminClients.php',
        'referenceFrontend/routes/web/adminClosures.php',
        'referenceFrontend/routes/web/adminDemand.php',
        'referenceFrontend/routes/web/adminDirectorySyncs.php',
        'referenceFrontend/routes/web/adminDiscountCodes.php',
        'referenceFrontend/routes/web/adminDisputes.php',
        'referenceFrontend/routes/web/adminDocuments.php',
        'referenceFrontend/routes/web/adminFeedback.php',
        'referenceFrontend/routes/web/adminHooks.php',
        'referenceFrontend/routes/web/adminInstructorPay.php',
        'referenceFrontend/routes/web/adminInvoices.php',
        'referenceFrontend/routes/web/adminJobs.php',
        'referenceFrontend/routes/web/adminKeys.php',
        'referenceFrontend/routes/web/adminLimits.php',
        'referenceFrontend/routes/web/adminListViews.php',
        'referenceFrontend/routes/web/adminLog.php',
        'referenceFrontend/routes/web/adminMailingLists.php',
        'referenceFrontend/routes/web/adminMemberships.php',
        'referenceFrontend/routes/web/adminMessages.php',
        'referenceFrontend/routes/web/adminNoShows.php',
        'referenceFrontend/routes/web/adminNotifications.php',
        'referenceFrontend/routes/web/adminOrganizationLogo.php',
        'referenceFrontend/routes/web/adminPaymentSettings.php',
        'referenceFrontend/routes/web/adminPayments.php',
        'referenceFrontend/routes/web/adminPeople.php',
        'referenceFrontend/routes/web/adminPersonAgreements.php',
        'referenceFrontend/routes/web/adminPersonIdentityChecks.php',
        'referenceFrontend/routes/web/adminPicks.php',
        'referenceFrontend/routes/web/adminPlaces.php',
        'referenceFrontend/routes/web/adminPluginInterfaces.php',
        'referenceFrontend/routes/web/adminPlugins.php',
        'referenceFrontend/routes/web/adminPresences.php',
        'referenceFrontend/routes/web/adminProfileFields.php',
        'referenceFrontend/routes/web/adminPrograms.php',
        'referenceFrontend/routes/web/adminRecovery.php',
        'referenceFrontend/routes/web/adminReferrals.php',
        'referenceFrontend/routes/web/adminReimbursements.php',
        'referenceFrontend/routes/web/adminReports.php',
        'referenceFrontend/routes/web/adminReviews.php',
        'referenceFrontend/routes/web/adminRoles.php',
        'referenceFrontend/routes/web/adminSearchEngine.php',
        'referenceFrontend/routes/web/adminSessionChangeRequests.php',
        'referenceFrontend/routes/web/adminSessionCheckInTablets.php',
        'referenceFrontend/routes/web/adminSessionInstructors.php',
        'referenceFrontend/routes/web/adminSessionRegistrations.php',
        'referenceFrontend/routes/web/adminSessionSettings.php',
        'referenceFrontend/routes/web/adminSessions.php',
        'referenceFrontend/routes/web/adminSettings.php',
        'referenceFrontend/routes/web/adminSignInSessions.php',
        'referenceFrontend/routes/web/adminSystem.php',
        'referenceFrontend/routes/web/adminTaskLists.php',
        'referenceFrontend/routes/web/adminTaxes.php',
        'referenceFrontend/routes/web/adminViolations.php',
        'referenceFrontend/routes/web/checkout.php',
        'referenceFrontend/routes/web/confirmLink.php',
        'referenceFrontend/routes/web/devBar.php',
        'referenceFrontend/routes/web/documentPdfs.php',
        'referenceFrontend/routes/web/donate.php',
        'referenceFrontend/routes/web/events.php',
        'referenceFrontend/routes/web/feedback.php',
        'referenceFrontend/routes/web/join.php',
        'referenceFrontend/routes/web/kit.php',
        'referenceFrontend/routes/web/lists.php',
        'referenceFrontend/routes/web/membershipInvitation.php',
        'referenceFrontend/routes/web/noShowAppealLinks.php',
        'referenceFrontend/routes/web/optionPayments.php',
        'referenceFrontend/routes/web/organizationLogos.php',
        'referenceFrontend/routes/web/payLink.php',
        'referenceFrontend/routes/web/photos.php',
        'referenceFrontend/routes/web/portal.php',
        'referenceFrontend/routes/web/portalAgreements.php',
        'referenceFrontend/routes/web/portalClasses.php',
        'referenceFrontend/routes/web/portalDocuments.php',
        'referenceFrontend/routes/web/portalHome.php',
        'referenceFrontend/routes/web/portalHousehold.php',
        'referenceFrontend/routes/web/portalMailingLists.php',
        'referenceFrontend/routes/web/portalMembership.php',
        'referenceFrontend/routes/web/portalNoShowAppeals.php',
        'referenceFrontend/routes/web/portalNotifications.php',
        'referenceFrontend/routes/web/portalOnboarding.php',
        'referenceFrontend/routes/web/portalPasskeys.php',
        'referenceFrontend/routes/web/portalPayments.php',
        'referenceFrontend/routes/web/portalProgramText.php',
        'referenceFrontend/routes/web/portalReferrals.php',
        'referenceFrontend/routes/web/portalRegistrations.php',
        'referenceFrontend/routes/web/portalReviews.php',
        'referenceFrontend/routes/web/portalSecondFactors.php',
        'referenceFrontend/routes/web/portalShell.php',
        'referenceFrontend/routes/web/portalSignInSecurity.php',
        'referenceFrontend/routes/web/portalTeaching.php',
        'referenceFrontend/routes/web/portalTeachingPay.php',
        'referenceFrontend/routes/web/preferences.php',
        'referenceFrontend/routes/web/public.php',
        'referenceFrontend/routes/web/publicClasses.php',
        'referenceFrontend/routes/web/publicPictures.php',
        'referenceFrontend/routes/web/publicSecurityContact.php',
        'referenceFrontend/routes/web/publicSessions.php',
        'referenceFrontend/routes/web/reauthentication.php',
        'referenceFrontend/routes/web/registrationLinks.php',
        'referenceFrontend/routes/web/registrationPass.php',
        'referenceFrontend/routes/web/search.php',
        'referenceFrontend/routes/web/searchEngines.php',
        'referenceFrontend/routes/web/sessionReviewLinks.php',
        'referenceFrontend/routes/web/signIn.php',
        'referenceFrontend/routes/web/signInLinks.php',
        'referenceFrontend/routes/web/signInSecondFactor.php',
        'referenceFrontend/routes/web/signing.php',
        'referenceFrontend/routes/web/theme.php',
        'referenceFrontend/routes/web/tours.php',
        'referenceFrontend/routes/web/waitlistLinks.php',
        'referenceFrontend/routes/web/walkIn.php',
        'referenceFrontend/tests/',
        // The three Go programs.
        'referenceReader/internal/core/unlock_test.go',
        // The containers' files and production's.
        'dev/',
        'production/',
    ];

    /**
     * Whether a file's comments are read for the words at all.
     *
     * @param  string  $relative  The file's path from the repository's root.
     */
    public static function reads(string $relative): bool
    {
        if (! str_ends_with($relative, '.php') && ! str_ends_with($relative, '.go') && str_contains(basename($relative), '.')) {
            return false;
        }
        foreach (self::NOT_READ as $entry) {
            if ($relative === $entry || (str_ends_with($entry, '/') && str_starts_with($relative, $entry))) {
                return false;
            }
        }

        return ! str_starts_with($relative, 'docs/')
            && ! str_contains($relative, '/database/migrations/')
            && ! str_ends_with($relative, '.lock') && ! str_ends_with($relative, '-lock.json')
            && ! str_starts_with(basename($relative), 'LICENSE') && ! str_contains($relative, '/public/assets/vendor/');
    }

    /**
     * The comments of a file, by the number of each line they stand on: a comment that runs over several lines
     * gives one entry a line.
     *
     * @param  string  $text  The file's contents.
     * @param  string  $relative  Its path from the repository's root, which says how its comments are written.
     * @return array<int, string> Each line's comment text, by the line's number from one.
     */
    public static function commentsIn(string $text, string $relative): array
    {
        if (str_ends_with($relative, '.blade.php')) {
            return self::spans($text, '/\{\{--.*?--\}\}|<!--.*?-->/s');
        }
        if (str_ends_with($relative, '.go')) {
            return self::goComments($text);
        }

        return self::phpComments($text);
    }

    /**
     * Whether a comment's line holds a word of what was.
     *
     * @param  string  $comment  The comment's text on one line.
     */
    public static function holdsHistory(string $comment): bool
    {
        $words = implode('|', array_map(static fn (string $word): string => preg_quote($word, '/'), self::WORDS));

        return preg_match('/(?<![\w@])(?:'.$words.')(?![\w-])/i', $comment) === 1;
    }

    /**
     * The comments PHP's tokenizer finds, by line.
     *
     * @param  string  $text  The file's contents.
     * @return array<int, string>
     */
    private static function phpComments(string $text): array
    {
        $comments = [];
        foreach (token_get_all($text) as $token) {
            if (! is_array($token) || ($token[0] !== T_COMMENT && $token[0] !== T_DOC_COMMENT)) {
                continue;
            }
            self::addLines($comments, $token[1], $token[2]);
        }

        return $comments;
    }

    /**
     * The comments of a Go file, by line: a `//` comment to the end of its line and a block comment, outside
     * an interpreted string, a raw string and a rune.
     *
     * @param  string  $text  The file's contents.
     * @return array<int, string>
     */
    private static function goComments(string $text): array
    {
        $comments = [];
        $length = strlen($text);
        $line = 1;
        for ($i = 0; $i < $length; $i++) {
            $char = $text[$i];
            if ($char === "\n") {
                $line++;

                continue;
            }
            if ($char === '"' || $char === "'" || $char === '`') {
                for ($i++; $i < $length && $text[$i] !== $char; $i++) {
                    if ($text[$i] === "\n") {
                        $line++;
                    } elseif ($text[$i] === '\\' && $char !== '`') {
                        $i++;
                    }
                }

                continue;
            }
            if ($char === '/' && $i + 1 < $length && ($text[$i + 1] === '/' || $text[$i + 1] === '*')) {
                $end = $text[$i + 1] === '/' ? strpos($text, "\n", $i) : strpos($text, '*/', $i + 2);
                $end = $end === false ? $length : ($text[$i + 1] === '/' ? $end : $end + 2);
                $comment = substr($text, $i, $end - $i);
                self::addLines($comments, $comment, $line);
                $line += substr_count($comment, "\n");
                $i = $end - 1;
            }
        }

        return $comments;
    }

    /**
     * The pieces of a text a pattern matches, by line.
     *
     * @param  string  $text  The text.
     * @param  string  $pattern  The pattern, matched across lines.
     * @return array<int, string>
     */
    private static function spans(string $text, string $pattern): array
    {
        $comments = [];
        preg_match_all($pattern, $text, $found, PREG_OFFSET_CAPTURE);
        foreach ($found[0] as [$comment, $offset]) {
            self::addLines($comments, $comment, substr_count($text, "\n", 0, $offset) + 1);
        }

        return $comments;
    }

    /**
     * Add a comment's lines to the map, from the line it begins on.
     *
     * @param  array<int, string>  $comments  The map, by line number.
     * @param  string  $comment  The comment's whole text.
     * @param  int  $line  The number of the line it begins on.
     */
    private static function addLines(array &$comments, string $comment, int $line): void
    {
        foreach (preg_split('/\R/', $comment) ?: [] as $index => $piece) {
            $comments[$line + $index] = ($comments[$line + $index] ?? '').$piece;
        }
    }
}
