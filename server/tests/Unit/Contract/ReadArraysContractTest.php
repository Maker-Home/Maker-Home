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

    /** The reason of an invoice's lists: a row of a list of invoices draws them, and a row carries no include. */
    private const string IN_INVOICE_ROWS = 'A row of a list of invoices carries it, one shape with the read, and pages draw it from the rows: the portal\'s payments page says when and how each invoice was paid, and paying one with a new card asks whether its lines pay a membership\'s term. A row carries no include, so it leaves the record only with a design of what a row shows in its place.';

    /**
     * The list properties of reads that state no cap, as `operationId.property`, each with its reason. A census
     * that only shrinks.
     */
    public const array UNCAPPED = [
        'readDispute.events' => 'A row of the list of disputes carries it, one shape with the read, and the list draws the amount its newest report named on each row. A row carries no include, so it leaves the record only with a design of what a row shows in its place.',
        'readInvoice.lines' => self::IN_INVOICE_ROWS,
        'readInvoice.payments' => self::IN_INVOICE_ROWS,
        'readNotification.roleIds' => 'A notification is named by its key in the catalogue, which is no public id, and the reader of includes is given the public id of the record it reads; it leaves the record once that reader takes another id, a change to every read.',
        'readPerson.contactPoints' => 'One for each chat account the person has, one a transport, and a transport stays on record when its folder goes, so the plugins installed do not bound it.',
        'readPerson.unlinkedChatAccounts' => 'One for each chat account untied by hand, and a transport can be untied from several accounts in turn, so no write bounds it.',
        'readProgramReviewSummary.figures' => 'One figure for each question met across the program\'s reviews, and each review keeps the questions it was asked: a change of the questions adds keys, so no rule keeps it to SessionReviewSettings::MOST_QUESTIONS.',
        'readRegistration.linked' => 'A row of a person\'s list of registrations carries it, one shape with the read, and the portal\'s list of registrations says on each row what a cancel of it cancels with it. A row carries no include, so it leaves the record only with a design of what a row shows in its place.',
        'readRegistration.toSign' => 'Given by the list of a person\'s registrations alone, a row field the portal\'s documents page and list of registrations draw on each row, and a check-in tablet from a check-in\'s answer; a row carries no include, so it leaves the record only with a design of what a row shows in its place.',
        'readTool.requirements' => 'Unbounded only for a tool in no area, which asks what every top area lists. Its list cannot stand at GET /tools/{toolId}/requirements: the PUT there sets the tool\'s certifications, not these agreements and ID checks, so a GET there would answer another thing than its setter takes. The list waits for a name of its own.',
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
        $contract['components']['schemas']['person']['properties']['contactPoints']['maxItems'] = 3;
        unset($contract['components']['schemas']['registrationMatchList']['properties']['items']['maxItems']);

        $this->assertSame([
            'listSessionRegistrationMatches: a lookup a protection caps states its cap on items (maxItems)',
            'readPerson.contactPoints: states its cap, so UNCAPPED names it no longer',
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
