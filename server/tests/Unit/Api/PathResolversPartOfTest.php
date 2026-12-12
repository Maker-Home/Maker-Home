<?php

declare(strict_types=1);

namespace Tests\Unit\Api;

use App\Contracts\PathRecordResolver;
use App\Support\Api\PathRecords;
use App\Support\PublicId;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Which path parameter is a part of the one before it (docs/design.md SEC-10): a resolver declares the
 * parameter it narrows to ({@see PathRecordResolver::parentParameter()}), and an id of a part that names
 * nothing is answered not found to whoever reached its parent, while every other parameter is judged as a first
 * record. The table below is the one statement of which parameters are parts; every parameter a route names is
 * in it, read through the resolver its part registered, so a resolver added later is held to it.
 *
 * It holds a rule over the whole contract or the whole code, so it is in the group rules, which `mh test rules`
 * runs before every change is landed.
 */
#[Group('rules')]
final class PathResolversPartOfTest extends TestCase
{
    /**
     * Every path parameter, by name, with the parameter it is a part of, or null where it is judged as a first
     * record.
     */
    private const array PARTS = [
        'accessCardId' => 'personId', 'authenticatorId' => 'personId', 'badgeEnrollmentId' => 'personId', 'roleGrantId' => 'personId',
        'passkeyId' => 'personId', 'paymentMethodId' => 'personId', 'personalTokenId' => 'personId', 'affiliationId' => 'personId', 'signInSessionId' => 'personId',
        'documentFileId' => 'documentId', 'documentVersionNumber' => 'documentId',
        'coursePictureId' => 'courseId', 'eventPictureId' => 'eventId', 'itemPictureId' => 'itemId', 'violationFileId' => 'violationId', 'receiptId' => 'reimbursementRequestId', 'planChangeId' => 'membershipId', 'taskId' => 'taskListKey',
        'agreementSignatureId' => null, 'affiliationTypeId' => null, 'violationId' => null, 'violationTypeId' => null, 'announcementId' => null, 'areaId' => null, 'blockedAddressId' => null, 'broadcastId' => null,
        'certificationHoldingId' => null, 'certificationId' => null, 'chargeId' => null, 'checkoutId' => null, 'classRequestId' => null, 'classReviewId' => null, 'classReviewPictureId' => null,
        'clientId' => null, 'closureId' => null, 'courseId' => null, 'creditPayoutOrderId' => null, 'directorySyncId' => null,
        'discountCodeClaimId' => null, 'discountCodeId' => null, 'disputeId' => null, 'documentFileName' => null, 'documentId' => null,
        'eventCategoryId' => null, 'eventChangeRequestId' => null, 'eventCheckInId' => null, 'eventId' => null, 'eventRegistrationId' => null,
        'eventWaitlistEntryId' => null, 'eventWalkInCodeId' => null, 'feedbackReportId' => null, 'freeMonthGrantId' => null, 'guardianPersonId' => null, 'hardwareId' => null,
        'hardwareReleaseId' => null, 'hardwareType' => null, 'heldPaymentId' => null, 'householdId' => null, 'importRunId' => null,
        'incomingWebhookId' => null, 'instructorApplicationId' => null, 'personEarningId' => null, 'personPaymentId' => null, 'integrationKeyId' => null,
        'invoiceId' => null, 'itemId' => null, 'itemUnitId' => null, 'itemWaitlistEntryId' => null, 'jobQueueItemId' => null,
        'legacySubscriptionId' => null, 'lineType' => null, 'mailingListId' => null, 'meetingId' => null, 'membershipId' => null,
        'membershipInvitationId' => null, 'messageId' => null, 'noShowAppealId' => null, 'notificationKey' => null, 'organizationLogoId' => null, 'paymentId' => null, 'presencePhotoId' => null,
        'permissionKey' => null, 'personId' => null, 'planId' => null, 'pluginId' => null, 'postingId' => null, 'profileFieldKey' => null,
        'publisherId' => null, 'purchaseId' => null, 'taskListKey' => null, 'reauthenticationId' => null, 'recoveryCaseId' => null, 'reimbursementRequestId' => null,
        'recurringItemId' => null, 'referralId' => null, 'refundOrderId' => null, 'registrationBlockId' => null, 'releaseVersion' => null,
        'reportKey' => null, 'reportRunId' => null, 'reportScheduleId' => null, 'resultId' => null, 'roleId' => null,
        'savedViewId' => null, 'scheduledJobId' => null, 'searchGroupKey' => null, 'securityEventId' => null, 'settingKey' => null,
        'signatureRequestId' => null, 'taxClassKey' => null, 'teachingOfferId' => null, 'toolId' => null, 'toolSessionId' => null,
        'webhookDeliveryId' => null, 'webhookSubscriptionId' => null,
    ];

    /**
     * The resolvers that read the record before them only to join their own to it, so an id of their type resolves
     * under any parent and is judged as a first record, by the parameter each is registered for.
     */
    private const array JOIN_ONLY = ['classReviewPictureId', 'clientId', 'documentFileName', 'hardwareId', 'mailingListId', 'notificationKey'];

    public function test_every_path_parameter_is_in_the_table_and_its_resolver_declares_what_the_table_says(): void
    {
        $resolvers = $this->app->make(PathRecords::class);
        $named = $this->parameterNames();
        $wrong = [];
        foreach ($named as $parameter) {
            if (! array_key_exists($parameter, self::PARTS)) {
                $wrong[] = "{$parameter} is named by a route and is not in the table";

                continue;
            }
            $declared = $resolvers->resolverFor($parameter)->parentParameter();
            if ($declared !== self::PARTS[$parameter]) {
                $wrong[] = "{$parameter} declares ".var_export($declared, true).', the table '.var_export(self::PARTS[$parameter], true);
            }
        }
        foreach (array_diff(array_keys(self::PARTS), $named) as $gone) {
            $wrong[] = "{$gone} is in the table and no route names it";
        }

        $this->assertSame([], $wrong);
        $this->assertCount(18, array_filter(self::PARTS, static fn (?string $parent): bool => $parent !== null));
    }

    public function test_a_part_reads_its_parent_before_it_and_answers_none_without_it(): void
    {
        $resolvers = $this->app->make(PathRecords::class);
        $id = PublicId::fromBits(random_bytes(16))->value;
        $wrong = [];
        foreach (array_filter(self::PARTS, static fn (?string $parent): bool => $parent !== null) as $parameter => $parent) {
            $resolver = $resolvers->resolverFor($parameter);
            if (! str_contains($this->sourceOf($resolver), "\$resolvedBefore['{$parent}']")) {
                $wrong[] = "{$parameter} does not read {$parent} before it";
            }
            if ($resolver->resolve($id, []) !== null || $resolver->resolve('1', []) !== null) {
                $wrong[] = "{$parameter} answers a record with no {$parent} before it";
            }
        }

        $this->assertSame([], $wrong);
    }

    public function test_a_resolver_judged_as_a_first_record_reads_nothing_before_it_unless_it_only_joins_to_it(): void
    {
        $resolvers = $this->app->make(PathRecords::class);
        $wrong = [];
        foreach (array_filter(self::PARTS, static fn (?string $parent): bool => $parent === null) as $parameter => $parent) {
            $reads = str_contains($this->sourceOf($resolvers->resolverFor($parameter)), '$resolvedBefore[');
            if ($reads !== in_array($parameter, self::JOIN_ONLY, true)) {
                $wrong[] = $reads ? "{$parameter} reads the records before it and declares no parent" : "{$parameter} is listed as joining to the record before it and reads none";
            }
        }

        $this->assertSame([], $wrong);
    }

    public function test_every_route_names_a_parts_parent_earlier_in_its_path(): void
    {
        $resolvers = $this->app->make(PathRecords::class);
        $wrong = [];
        foreach ($this->apiRoutes() as $route) {
            $names = $route->parameterNames();
            foreach ($names as $index => $parameter) {
                $parent = $resolvers->resolverFor($parameter)->parentParameter();
                if ($parent !== null && ! in_array($parent, array_slice($names, 0, $index), true)) {
                    $wrong[] = $route->methods()[0].' '.$route->uri()." names {$parameter} without {$parent} before it";
                }
            }
        }

        $this->assertSame([], $wrong);
    }

    /**
     * Every parameter an operation's path names, each once, in order of name.
     *
     * @return list<string>
     */
    private function parameterNames(): array
    {
        $names = [];
        foreach ($this->apiRoutes() as $route) {
            array_push($names, ...$route->parameterNames());
        }
        $names = array_values(array_unique($names));
        sort($names);

        return $names;
    }

    /**
     * The operations' routes, under `/api/v1`.
     *
     * @return list<Route>
     */
    private function apiRoutes(): array
    {
        $routes = [];
        foreach ($this->app->make(Router::class)->getRoutes()->getRoutes() as $route) {
            if (str_starts_with($route->uri(), 'api/v1/')) {
                $routes[] = $route;
            }
        }

        return $routes;
    }

    /**
     * The source of the class a resolver is.
     *
     * @param  object  $resolver  The resolver.
     */
    private function sourceOf(object $resolver): string
    {
        $file = (new \ReflectionClass($resolver))->getFileName();

        return $file === false ? '' : (string) file_get_contents($file);
    }
}
