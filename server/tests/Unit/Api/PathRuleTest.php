<?php

declare(strict_types=1);

namespace Tests\Unit\Api;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Standards\PathCensus;
use Tests\Support\Standards\PathFailure;
use Tests\Support\Standards\PathRoute;
use Tests\Support\Standards\PathRule;

/**
 * The path rule judges a set of routes by the address each word stands at (docs/codingStandards.md, API): each
 * wrong path fails for its own reason, a census line whose route is gone fails, and a route of each form the rule
 * allows passes.
 */
final class PathRuleTest extends TestCase
{
    public function test_a_route_of_each_form_the_rule_allows_passes(): void
    {
        $this->assertSame([], self::rule()->lines(self::passing()));
    }

    /**
     * @return array<string, array{0: PathRoute, 1: PathFailure}>
     */
    public static function wrongPaths(): array
    {
        return [
            'an undeclared verb' => [new PathRoute('POST', '/programs/{programId}/archive', 'archiveProgram'), PathFailure::UndeclaredVerb],
            'a POST that ends on a part' => [new PathRoute('POST', '/people/{personId}/photo', 'addPersonPhoto'), PathFailure::PostOnPart],
            'a verb under another method than POST' => [new PathRoute('PUT', '/sessions/{sessionId}/publish', 'setSessionPublish'), PathFailure::VerbNotPost],
            'a verb that is not the last word' => [new PathRoute('POST', '/sessions/{sessionId}/publish/notes', 'addPublishNote'), PathFailure::VerbNotLast],
            'a collection at another address only' => [new PathRoute('POST', '/refundOrders/{refundOrderId}/notes', 'addRefundOrderNote'), PathFailure::CollectionElsewhere],
            'a part that is no line of the census' => [new PathRoute('DELETE', '/people/{personId}/invoices', 'removePersonInvoices'), PathFailure::PartNotInCensus],
            'a segment that is not lowerCamelCase' => [new PathRoute('GET', '/people/{personId}/Roles', 'listPersonRoles'), PathFailure::NotASegment],
            'an id in braces not lowerCamelCase' => [new PathRoute('GET', '/people/{person_id}', 'readPersonById'), PathFailure::NotASegment],
            'an id that follows no word' => [new PathRoute('GET', '/people/{personId}/{sessionId}', 'readPersonSession'), PathFailure::IdFollowsNoWord],
            'a POST that ends on an id' => [new PathRoute('POST', '/people/{personId}', 'postPerson'), PathFailure::PostOnId],
            'a DELETE of a collection not named' => [new PathRoute('DELETE', '/people', 'removeEveryone'), PathFailure::CollectionNotNamed],
            'a PATCH of a collection' => [new PathRoute('PATCH', '/recoveryCases/{recoveryCaseId}/notes', 'changeRecoveryCaseNotes'), PathFailure::CollectionNotNamed],
        ];
    }

    #[DataProvider('wrongPaths')]
    public function test_a_wrong_path_fails_for_its_own_reason(PathRoute $wrong, PathFailure $failure): void
    {
        $this->assertSame([['route' => $wrong->label(), 'failure' => $failure]], self::rule()->judge([...self::passing(), $wrong]));
    }

    public function test_an_address_that_takes_both_a_post_and_a_put_fails(): void
    {
        $rule = new PathRule([...self::parts(), '/people/*/invoices' => ['PUT']], ...array_slice(self::census(), 1));
        $put = new PathRoute('PUT', '/people/{personId}/invoices', 'setPersonInvoices');
        $post = new PathRoute('POST', '/people/{personId}/invoices', 'raisePersonInvoice');

        $this->assertSame([], $rule->judge([...self::passing(), $put]), 'The PUT alone passes.');
        $this->assertSame([['route' => $post->label(), 'failure' => PathFailure::PostAndPut]], $rule->judge([...self::passing(), $put, $post]));
    }

    public function test_a_census_line_whose_route_is_not_in_the_set_fails(): void
    {
        $passing = array_values(array_filter(self::passing(), static fn (PathRoute $route): bool => ! in_array($route->operationId, ['setAreaHours', 'setSessionInstructors', 'startItemPurchase', 'signInWithPassword'], true)));

        $this->assertSame([
            "the census of parts' line PUT /areas/*/hours: a line of a census names a route that is not in the set",
            "the census of collections set whole's line setSessionInstructors (PUT /sessions/{sessionId}/instructors): a line of a census names a route that is not in the set",
            "the census of creates read elsewhere's line startItemPurchase (POST /items/{itemId}/purchases): a line of a census names a route that is not in the set",
            "the census of sign-in flows' line /frontendSignIns: a line of a census names a route that is not in the set",
        ], self::rule()->lines($passing));
    }

    public function test_a_step_under_a_sign_in_address_passes_only_where_it_is_first_party(): void
    {
        $step = new PathRoute('POST', '/frontendSignIns/codes', 'issueSignInCode');

        $this->assertSame([['route' => $step->label(), 'failure' => PathFailure::UndeclaredVerb]], self::rule()->judge([...self::passing(), $step]));
        $this->assertSame([], self::rule()->judge([...self::passing(), new PathRoute('POST', '/frontendSignIns/codes', 'issueSignInCode', firstParty: true)]));
    }

    public function test_the_censuses_hold_the_lines_the_design_writes(): void
    {
        // The website directory's line is switched off with its routes (DIR-1 to DIR-5): 50 with it.
        $this->assertCount(47, PathCensus::PARTS);
        $this->assertSame(['endAllSignInSessions', 'setSessionInstructors'], array_keys(PathCensus::WHOLE_COLLECTIONS));
        $this->assertCount(25, PathCensus::CREATES_READ_ELSEWHERE);
        $this->assertCount(6, PathCensus::SIGN_IN_FLOWS);
        $this->assertCount(24, array_merge([], ...array_column(PathCensus::SIGN_IN_FLOWS, 'operations')));
        $this->assertCount(19, PathCensus::PART_OF);
    }

    /**
     * A route of each form the rule allows, and one for each line of the tests' census.
     *
     * @return list<PathRoute>
     */
    private static function passing(): array
    {
        return [
            new PathRoute('GET', '/people', 'listPeople', respondsWithPage: true),
            new PathRoute('POST', '/people', 'createPerson'),
            new PathRoute('GET', '/people/{personId}', 'readPerson'),
            new PathRoute('PATCH', '/people/{personId}', 'changePerson'),
            new PathRoute('DELETE', '/people/{personId}', 'retirePerson'),
            new PathRoute('GET', '/people/current', 'readCurrentPerson'),
            new PathRoute('GET', '/people/{personId}/photo', 'readPersonPhoto'),
            new PathRoute('PUT', '/people/{personId}/photo', 'setPersonPhoto'),
            new PathRoute('DELETE', '/people/{personId}/photo', 'clearPersonPhoto'),
            new PathRoute('GET', '/people/{personId}/invoices', 'listPersonInvoices', respondsWithPage: true),
            new PathRoute('PUT', '/areas/{areaId}/hours', 'setAreaHours'),
            new PathRoute('POST', '/sessions/{sessionId}/repeat', 'repeatSession'),
            new PathRoute('GET', '/sessions/{sessionId}/instructors/{personId}/photo', 'readSessionInstructorPhoto'),
            new PathRoute('PUT', '/sessions/{sessionId}/instructors', 'setSessionInstructors'),
            new PathRoute('POST', '/items/{itemId}/purchases', 'startItemPurchase'),
            new PathRoute('POST', '/frontendSignIns/passwords', 'signInWithPassword', firstParty: true),
            new PathRoute('GET', '/recoveryCases/{recoveryCaseId}/notes/{noteId}', 'readRecoveryCaseNote'),
            new PathRoute('POST', '/recoveryCases/{recoveryCaseId}/notes', 'addRecoveryCaseNote'),
            new PathRoute('POST', '/quotePrice', 'quotePrice'),
        ];
    }

    /**
     * The tests' census of parts.
     *
     * @return array<string, list<string>>
     */
    private static function parts(): array
    {
        return ['/people/*/photo' => ['PUT', 'DELETE'], '/areas/*/hours' => ['PUT']];
    }

    /**
     * The tests' censuses, in the order the rule takes them.
     *
     * @return array{0: array<string, list<string>>, 1: array<string, array{method: string, path: string, reason: string}>, 2: array<string, array{path: string, reason: string}>, 3: array<string, array{operations: list<string>, reason: string}>}
     */
    private static function census(): array
    {
        return [
            self::parts(),
            ['setSessionInstructors' => ['method' => 'PUT', 'path' => '/sessions/{sessionId}/instructors', 'reason' => 'Sets who teaches an event, the list whole.']],
            ['startItemPurchase' => ['path' => '/items/{itemId}/purchases', 'reason' => 'It makes a purchase, read at /purchases.']],
            ['/frontendSignIns' => ['operations' => ['signInWithPassword', 'issueSignInCode'], 'reason' => 'A browser\'s sign-in on a first-party frontend.']],
        ];
    }

    /**
     * The rule with the tests' census.
     */
    private static function rule(): PathRule
    {
        return new PathRule(...self::census());
    }
}
