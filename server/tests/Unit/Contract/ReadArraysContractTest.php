<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use App\Services\Contract\ContractFiles;
use Tests\Support\Api\RouteWalk;
use Tests\TestCase;

/**
 * Arrays in a read state their cap (API-5): each list property at the first level of a read's answer
 * declares `maxItems`, from the rule that keeps it short, or it is a line of the census below, counted, whose
 * count is only lowered. A lookup that a protection caps states its cap on `items`. An array inside a row of a
 * list is outside the rule.
 */
final class ReadArraysContractTest extends TestCase
{
    /** Where the contract names a schema of its own. */
    private const string SCHEMAS = '#/components/schemas/';

    /** The reason of most lines: the arrays the rule reached past the reads it settled first (X11). */
    private const string NOT_YET = 'Not yet settled: no cap is stated, and the part is no list of its own yet.';

    /** The reason of the parts a cursor-paged list of their own is to take, which waits on the project lead. */
    private const string A_LIST_OF_ITS_OWN = 'No rule keeps it short, and it is to become a cursor-paged list of its own.';

    /**
     * The list properties of reads that state no cap, as `operationId.property`, each with its reason. A census
     * that only shrinks.
     */
    public const array UNCAPPED = [
        'readAccount.legacySubscriptions' => self::NOT_YET,
        'readAccount.things' => self::NOT_YET,
        'readAddressSubscriptions.lists' => self::A_LIST_OF_ITS_OWN,
        'readBroadcast.lists' => self::NOT_YET,
        'readCertification.instructorPrograms' => self::NOT_YET,
        'readCharge.lines' => self::NOT_YET,
        'readDiscountCode.claims' => self::NOT_YET,
        'readDispute.events' => self::NOT_YET,
        'readDispute.notes' => self::NOT_YET,
        'readDocument.certifications' => self::NOT_YET,
        'readDocument.programs' => self::NOT_YET,
        'readImportRun.comparison' => self::NOT_YET,
        'readInvoice.lines' => self::NOT_YET,
        'readInvoice.payments' => self::NOT_YET,
        'readItem.prices' => self::NOT_YET,
        'readMembership.invitations' => self::NOT_YET,
        'readNotification.roleIds' => self::NOT_YET,
        'readPayment.openRefundOrders' => self::NOT_YET,
        'readPayment.paidLines' => self::NOT_YET,
        'readPayment.refunds' => self::NOT_YET,
        'readPerson.contactPoints' => 'One for each chat account the person has, one a transport, and a transport stays on record when its folder goes, so the plugins installed do not bound it.',
        'readPerson.unlinkedChatAccounts' => 'One for each chat account untied by hand, and a transport can be untied from several accounts in turn, so no write bounds it.',
        'readPersonImportRefresh.comparison' => self::NOT_YET,
        'readPersonInstructorPay.due' => 'One sum for each currency, and no rule says how many currencies the ledger holds: the organization\'s currency is a setting, and lines keep the one they were made in.',
        'readPersonInstructorPay.paidInYear' => 'One sum for each currency, and no rule says how many currencies the ledger holds: the organization\'s currency is a setting, and lines keep the one they were made in.',
        'readPersonInstructorPay.reimbursedInYear' => 'One sum for each currency, and no rule says how many currencies the ledger holds: the organization\'s currency is a setting, and lines keep the one they were made in.',
        'readPersonInstructorPay.waiting' => 'One sum for each currency, and no rule says how many currencies the ledger holds: the organization\'s currency is a setting, and lines keep the one they were made in.',
        'readPersonMailingListSubscriptions.lists' => self::A_LIST_OF_ITS_OWN,
        'readPersonPayment.earnings' => self::NOT_YET,
        'readPersonRequirements.certifications' => 'The onboarding tool opened for no program reads every certification an area with none above it requires to enter, and no rule caps those areas, so the ten a caller may name and the most a program grants do not keep it short.',
        'readPersonRequirements.requirements' => 'Each certification holds at most Requirements::MOST, and no rule caps the certifications that entering requires.',
        'readProgram.pricingLevels' => self::NOT_YET,
        'readProgram.taxClasses' => self::NOT_YET,
        'readProgramReviewSummary.figures' => 'One figure for each question met across the program\'s reviews, and each review keeps the questions it was asked: a change of the questions adds keys, so no rule keeps it to SessionReviewSettings::MOST_QUESTIONS.',
        'readProgramReviewSummary.sessions' => self::NOT_YET,
        'readRecoveryCase.charges' => self::NOT_YET,
        'readRecoveryCase.lines' => self::NOT_YET,
        'readRefundOrder.lines' => self::NOT_YET,
        'readRegistration.linked' => self::NOT_YET,
        'readRegistration.toSign' => self::NOT_YET,
        'readSession.agreements' => self::NOT_YET,
        'readSession.pricingLevels' => self::NOT_YET,
        'readSessionScheduling.areas' => self::A_LIST_OF_ITS_OWN,
        'readSessionScheduling.programs' => self::A_LIST_OF_ITS_OWN,
        'readTaxTable.classes' => self::A_LIST_OF_ITS_OWN,
        'readTool.requirements' => self::NOT_YET,
    ];

    public function test_every_list_property_of_a_read_states_its_cap_or_is_a_census_line(): void
    {
        $this->assertSame([], self::findings(ContractFiles::read($this->app->make(ContractFiles::class)->contractPath())));
    }

    public function test_the_walk_fails_a_list_with_no_cap_a_census_line_that_states_one_and_a_lookup_with_none(): void
    {
        $contract = ContractFiles::read($this->app->make(ContractFiles::class)->contractPath());
        $contract['components']['schemas']['taxTable']['properties']['sketches'] = ['type' => ['array', 'null'], 'items' => ['type' => 'string']];
        unset($contract['components']['schemas']['taxTable']['properties']['lineTypes']['maxItems']);
        $contract['components']['schemas']['personInstructorPay']['properties']['due']['maxItems'] = 3;
        unset($contract['components']['schemas']['registrationMatchList']['properties']['items']['maxItems']);

        $this->assertSame([
            'listSessionRegistrationMatches: a lookup a protection caps states its cap on items (maxItems)',
            'readPersonInstructorPay.due: states its cap, so UNCAPPED names it no longer',
            'readTaxTable.lineTypes: a list of a read\'s answer states no cap (maxItems)',
            'readTaxTable.sketches: a list of a read\'s answer states no cap (maxItems)',
        ], self::findings($contract));
    }

    /**
     * What is wrong with the arrays of a contract's reads: each first-level list property of a GET whose id
     * begins `read` carries `maxItems`, but for the lines of {@see self::UNCAPPED}, each of which must be such
     * a property with none; and each lookup of {@see RouteWalk::CAPPED_LOOKUPS} carries `maxItems` on `items`.
     *
     * @param  array<string, mixed>  $contract  The contract, decoded.
     * @return list<string>
     */
    private static function findings(array $contract): array
    {
        $findings = [];
        $lines = [];
        foreach ((array) $contract['paths'] as $item) {
            $operation = ((array) $item)['get'] ?? null;
            if (! is_array($operation) || ! is_string($operation['operationId'] ?? null)) {
                continue;
            }
            $id = $operation['operationId'];
            $properties = self::answerProperties($contract, $operation);
            if (isset(RouteWalk::CAPPED_LOOKUPS[$id]) && ! isset(self::schema($contract, (array) ($properties['items'] ?? []))['maxItems'])) {
                $findings[] = "{$id}: a lookup a protection caps states its cap on items (maxItems)";
            }
            if (! str_starts_with($id, 'read')) {
                continue;
            }
            foreach ($properties as $name => $property) {
                $schema = self::schema($contract, (array) $property);
                $type = (array) ($schema['type'] ?? []);
                if (! in_array('array', $type, true)) {
                    continue;
                }
                $line = "{$id}.{$name}";
                $capped = isset($schema['maxItems']);
                $lines[$line] = $capped;
                if (! $capped && ! isset(self::UNCAPPED[$line])) {
                    $findings[] = "{$line}: a list of a read's answer states no cap (maxItems)";
                } elseif ($capped && isset(self::UNCAPPED[$line])) {
                    $findings[] = "{$line}: states its cap, so UNCAPPED names it no longer";
                }
            }
        }
        foreach (array_keys(self::UNCAPPED) as $line) {
            if (! isset($lines[$line])) {
                $findings[] = "UNCAPPED names {$line}, which is no list of a read's answer";
            }
        }
        sort($findings, SORT_STRING);

        return $findings;
    }

    /**
     * The first-level properties of the JSON a GET answers with 200; none where it answers no JSON record.
     *
     * @param  array<string, mixed>  $contract  The contract, decoded.
     * @param  array<string, mixed>  $operation  The operation as written.
     * @return array<string, mixed>
     */
    private static function answerProperties(array $contract, array $operation): array
    {
        $schema = self::schema($contract, (array) ($operation['responses']['200']['content']['application/json']['schema'] ?? []));

        return (array) ($schema['properties'] ?? []);
    }

    /**
     * A schema, its named schema followed where it is a reference.
     *
     * @param  array<string, mixed>  $contract  The contract, decoded.
     * @param  array<array-key, mixed>  $schema  The schema as written.
     * @return array<array-key, mixed>
     */
    private static function schema(array $contract, array $schema): array
    {
        $reference = $schema['$ref'] ?? null;
        if (is_string($reference) && str_starts_with($reference, self::SCHEMAS)) {
            return (array) ($contract['components']['schemas'][substr($reference, strlen(self::SCHEMAS))] ?? []);
        }

        return $schema;
    }
}
