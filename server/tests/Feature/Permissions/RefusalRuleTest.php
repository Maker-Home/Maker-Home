<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Enums\Catalogue\Permission;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\PermissionRoute;
use App\Support\Api\OperationDeclarations;
use App\Support\Api\PathRecords;
use App\Support\PublicId;
use Illuminate\Routing\Route;
use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Permissions\Holders\HolderAsker;
use Tests\Support\Permissions\Holders\HoldersTable;
use Tests\Support\Roles\GivesPermissions;

/**
 * Not permitted is 403 whether or not the record exists, and not found is answered only to a caller who is
 * permitted (docs/design.md SEC-10, PRM-1). Every operation of the contract whose path names a record (a
 * parameter a path record resolver reads) is asked, on the records the world chooses, by a caller whose one
 * role holds nothing, and then with each such id in turn replaced by a well-formed id of no record:
 *
 * - where the caller is refused for the record (401, 403, or 404 as for an id of none), the answer for none is
 *   the same, status, code and body but for the request's id, so the two cannot be told apart;
 * - where the caller is answered for the record (a relationship or good standing reaches it), the answer for
 *   none is a refusal at the records, 403 or 404, or the very answer the record was given (a search result is
 *   judged in the operation's own code after its input, so both are refused for the input alike).
 *
 * Two refusals of the design's section 6 go only to a caller who may know the record is there, and are held to
 * be 403 for none without being compared: `audienceExcludes`, and the shared record's own words. A secret looked
 * up by its value is asked by a public operation, which is no asker here.
 *
 * Every operation declared by the preview form ({@see CheckPermission::preview()}) is permitted exactly where the
 * operation it names is: asked on the world's records by a caller holding nothing, one holding only the
 * previewed operation's permission, one holding every other permission of its area, and the system admin, the
 * two are each permitted or refused alike, a refusal by the same status and code.
 *
 * The rule is read from the declarations alone, with no list of operations kept here, so an operation added is
 * held to it. An operation the world holds no record for is not failed: the last test is skipped, naming it.
 *
 * It loads the whole sample set and asks every such operation a few times, so it is in the group slow.
 */
#[Group('slow')]
final class RefusalRuleTest extends HoldersTable
{
    use GivesPermissions;

    /** The refusals at the records given only to a caller who may know the record is there (the design's section 6). */
    private const array KEPT_FOR_A_RECORD = ['audienceExcludes'];

    /** The operations whose shared record refuses its reader with its own words (the design's section 6). */
    private const array SHARED_RECORD = ['changeSavedView', 'removeSavedView'];

    /**
     * @return list<string> Each operation not asked for want of a record, with what it lacked.
     */
    public function test_a_caller_not_permitted_is_refused_alike_for_a_record_and_for_none_and_a_preview_as_its_operation(): array
    {
        $askers = [];
        foreach ($this->world() as $asker) {
            if ($asker->type === HolderAsker::OPERATION) {
                $askers[$asker->operationId] = $asker;
            }
        }
        $nobody = $this->callers()->holding([]);
        $records = $this->app->make(PathRecords::class);
        $unasked = [];
        $wrong = [];
        $asked = 0;
        foreach ($askers as $asker) {
            $named = array_values(array_filter($asker->parameters(), $records->has(...)));
            if ($named === []) {
                continue;
            }
            $values = $this->chosen($asker);
            if ($values === null) {
                $unasked[] = $asker->operationId.': the world holds no record for its path';

                continue;
            }
            $asked++;
            $record = $this->answerAs($asker, $nobody, $values);
            $refused = preg_match('/^40[134]/', $record['answer']) === 1;
            foreach ($named as $parameter) {
                $none = $this->answerAs($asker, $nobody, [...$values, $parameter => self::noRecord($parameter)]);
                $line = $asker->operationId.' | '.$parameter.' | record '.$record['answer'].' | none '.$none['answer'];
                $alike = $record['answer'] === $none['answer'] && self::withoutRequestId($record['error']) === self::withoutRequestId($none['error']);
                if (! $refused || in_array($record['error']['code'] ?? null, self::KEPT_FOR_A_RECORD, true) || in_array($asker->operationId, self::SHARED_RECORD, true)) {
                    // Refused for the record by words given only to one who may know it is there: 403 for none.
                    // Answered for the record: refused at the records for none, 403 or 404.
                    if (! $alike && preg_match($refused ? '/^403/' : '/^40[34]/', $none['answer']) !== 1) {
                        $wrong[] = $line.' | an id of none is answered past the records';
                    }

                    continue;
                }
                if (! $alike) {
                    $wrong[] = $line.' | refused otherwise for a record than for none';
                }
            }
        }

        $this->assertGreaterThan(0, $asked, 'Some operation that names a record is asked.');
        $this->assertSame([], $wrong, 'Each id of none a caller holding nothing is answered otherwise than the record: operation | parameter | record | none | why.');
        $this->assertSame([], $this->previewsAnsweredOtherwise($askers, $nobody, $unasked), 'Each caller a preview permits or refuses otherwise than the operation it previews: preview | previewed | caller | preview\'s answer | previewed\'s answer.');

        return [...$unasked, ...$this->uncalled];
    }

    /**
     * @param  list<string>  $unasked  Each operation not asked, with what it lacked.
     */
    #[Depends('test_a_caller_not_permitted_is_refused_alike_for_a_record_and_for_none_and_a_preview_as_its_operation')]
    public function test_every_operation_that_names_a_record_had_one_to_be_asked_about(array $unasked): void
    {
        if ($unasked !== []) {
            $this->markTestSkipped(count($unasked)." operations or records were not asked, so the rule is not proven for them:\n".implode("\n", $unasked));
        }
        $this->assertSame([], $unasked);
    }

    /**
     * Each caller a preview permits or refuses otherwise than the operation it names, as `preview | previewed |
     * caller | preview's answer | previewed's answer`.
     *
     * @param  array<string, HolderAsker>  $askers  The operations, by id.
     * @param  string  $nobody  The token of a caller holding nothing.
     * @param  list<string>  $unasked  Each operation not asked; a preview or its operation the world holds no record for is added.
     * @return list<string>
     *
     * @param-out list<string> $unasked
     */
    private function previewsAnsweredOtherwise(array $askers, string $nobody, array &$unasked): array
    {
        $differ = [];
        $previews = $this->previews();
        $this->assertNotSame([], $previews, 'Some operation is declared by the preview form.');
        foreach ($previews as $preview => $previewed) {
            $key = Permission::tryFrom((string) ($this->operationOf($previewed)['x-permission'] ?? ''));
            $callers = ['nothing' => $nobody, 'systemAdmin' => $this->callers()->tokenOf('systemAdmin')];
            if ($key !== null) {
                $callers[$key->value.' alone'] = $this->callers()->holding([$key->value]);
                $callers['every other of '.$key->area()->value] = $this->callers()->holding(array_map(static fn (Permission $one): string => $one->value, self::everyPermissionOf([$key->area()], [$key])));
            }
            foreach ($callers as $caller => $token) {
                $previewAnswer = $this->askAs($askers[$preview] ?? throw new \LogicException("The preview {$preview} is no asker."), $token)['answer'];
                $previewedAnswer = $this->askAs($askers[$previewed] ?? throw new \LogicException("The operation {$previewed} is no asker."), $token)['answer'];
                if ($previewAnswer === '-' || $previewedAnswer === '-') {
                    $unasked[] = $preview.' and '.$previewed.': the world holds no record for both paths';

                    break;
                }
                if (self::permittedOrRefused($previewAnswer) !== self::permittedOrRefused($previewedAnswer)) {
                    $differ[] = $preview.' | '.$previewed.' | '.$caller.' | '.$previewAnswer.' | '.$previewedAnswer;
                }
            }
        }

        return $differ;
    }

    /**
     * Each operation declared by the preview form, by its id, with the id of the operation it previews, read
     * from its route's declaration.
     *
     * @return array<string, string>
     */
    private function previews(): array
    {
        $declarations = $this->app->make(OperationDeclarations::class);
        $found = [];
        foreach ($this->app->make('router')->getRoutes()->getRoutes() as $route) {
            /** @var Route $route */
            if (! $declarations->isOperation($route)) {
                continue;
            }
            foreach ($route->middleware() as $middleware) {
                $middleware = (string) $middleware;
                if (! str_starts_with($middleware, CheckPermission::class.':')) {
                    continue;
                }
                $form = explode(',', substr($middleware, strlen(CheckPermission::class) + 1));
                if ($form[0] === PermissionRoute::PREVIEW) {
                    $found[$declarations->read($route)->operationId] = PermissionRoute::parse($form)->part(PermissionRoute::OPERATION)[0];
                }
            }
        }

        return $found;
    }

    /**
     * An operation's entry in the contract.
     *
     * @param  string  $operationId  The operation.
     * @return array<string, mixed>
     *
     * @throws \LogicException When the contract has no such operation.
     */
    private function operationOf(string $operationId): array
    {
        foreach ((array) $this->contract()['paths'] as $item) {
            foreach ((array) $item as $operation) {
                if (is_array($operation) && ($operation['operationId'] ?? null) === $operationId) {
                    return $operation;
                }
            }
        }

        throw new \LogicException("The contract has no operation {$operationId}.");
    }

    /**
     * A well-formed id of no record for a parameter, by what it names: a number, a version, a public id, or a key.
     *
     * @param  string  $parameter  The parameter.
     */
    private static function noRecord(string $parameter): string
    {
        return match (true) {
            str_ends_with($parameter, 'Number') => '987654',
            str_ends_with($parameter, 'Version') => '98.76.54',
            str_ends_with($parameter, 'Id') => PublicId::fromBits(str_repeat("\x5A", 16))->value,
            default => 'noSuchKey',
        };
    }

    /**
     * An answer as the previews' rule reads it: a refusal before the body (401 or 403) by its status and code, and
     * anything else, a success or what the body made of the call, as permitted.
     *
     * @param  string  $answer  The answer.
     */
    private static function permittedOrRefused(string $answer): string
    {
        return preg_match('/^40[13]/', $answer) === 1 ? $answer : 'permitted';
    }

    /**
     * A refusal without its request's id, at any depth.
     *
     * @param  array<mixed>  $refusal  The refusal, decoded.
     * @return array<mixed>
     */
    private static function withoutRequestId(array $refusal): array
    {
        unset($refusal['requestId']);
        foreach ($refusal as $field => $value) {
            if (is_array($value)) {
                $refusal[$field] = self::withoutRequestId($value);
            }
        }

        return $refusal;
    }
}
