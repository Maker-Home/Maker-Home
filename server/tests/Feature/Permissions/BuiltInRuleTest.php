<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Enums\SignIn\SinglePurposeLinkType;
use App\Services\Contract\PermissionCatalogue;
use Illuminate\Database\ConnectionInterface;
use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Permissions\Holders\HolderAsker;
use Tests\Support\Permissions\Holders\HolderLinks;
use Tests\Support\Permissions\Holders\HolderWorld;
use Tests\Support\Permissions\Holders\HolderWorldTestCase;

/**
 * An operation built in for someone is permitted to whoever it names, with no permission of a role, and refused to
 * a caller who stands in none of it (docs/design.md PRM-1, PRM-15, API-10). Read from the contract alone, every
 * operation that declares `x-builtIn` (but one only a first-party frontend may call) is asked:
 *
 * - for each holder of `for`, by a caller who stands in it to the path's records and holds no role and no
 *   certification that carries a permission: a person in the relationship to every record of the path it can
 *   reach ({@see HolderWorld::filterOf()}); the member in good standing for `goodStanding` and `audience`; the
 *   holder of a role every task list is given for `taskListRole`; and a token of a link issued for a record on the path,
 *   of each type whose scope the operation declares, for `scopeSubject`. That caller is permitted;
 * - on the same records, by a fresh person who holds nothing and stands in nothing to them, who is refused. An
 *   operation for the caller's own records (`x-ownRecords`) answers anyone about their own, and is not asked this;
 * - for an operation built in for fewer of its mine key's people ({@see PermissionCatalogue::FEWER_FOR}), by a
 *   caller who stands in each of the key's relationships it leaves out, who is refused;
 * - for `forEach`, the relationships that count only together, by a caller who stands in each to its own record of
 *   the path, who is permitted, and by the same caller standing in each one alone, the other record being one they
 *   stand in nothing to, who is refused.
 *
 * Each call carries no body and no tag, so the steps that judge the caller (the scope, the permission, the path's
 * records) decide it and nothing a body would ask besides: permitted is anything but 401, 403 or `404:notFound`,
 * and a refusal naming a key the operation's own code asks a second time (`x-alsoAsks`) is past those steps. Where
 * the operation asks a key a role is given, a record the system admin is not let past either (a file not kept, a
 * record the operation does not serve) is no record to ask the rule on.
 *
 * The rule is read from the declarations, with no list of operations kept here but the generator's one, so an operation added is held to
 * it. A holder the world cannot put in its relationship to a record of an operation's path is not failed: the
 * last test is skipped, naming it.
 *
 * It loads the whole sample set and asks every such operation a few times, so it is in the group slow.
 *
 * It holds a rule over the whole contract or the whole code, so it is in the group rules, which `mh test rules`
 * runs before every change is landed.
 */
#[Group('rules')]
#[Group('slow')]
final class BuiltInRuleTest extends HolderWorldTestCase
{
    /** The relationships whose caller the world finds by the records they stand in them to. */
    private const array BY_RECORD = ['own', 'payer', 'householdAdult', 'householdUnder18', 'guardian', 'child', 'registrar', 'instructor', 'programInstructor', 'student', 'agreementManager', 'certificationSteward'];

    /**
     * The holders a caller stands in by who they are, to every record of the type an operation names, by the
     * relationship whose callers the world names them among: good standing and a page's audience, the member in good
     * standing; a task list's role, the holder of the role every task list is given.
     */
    private const array BY_WHO = ['goodStanding' => 'audience', 'audience' => 'audience', 'taskListRole' => 'taskListRole'];

    private ?HolderLinks $links = null;

    /** The token of a fresh person who holds nothing and stands in nothing, made once. */
    private string $nobody = '';

    /** @var array<string, array{answer: string, error: array<string, mixed>}> The answer each operation gave the caller who holds nothing, by operation and the path's values. */
    private array $nobodyAnswers = [];

    /** @var array<string, array{answer: string, error: array<string, mixed>}> The answer each operation gave the system admin, by operation and the path's values. */
    private array $adminAnswers = [];

    /** @var array<string, mixed> The contract's entry of the operation being asked. */
    private array $operation = [];

    /**
     * @return list<string> Each holder not asked, with why.
     */
    public function test_each_built_in_holder_is_permitted_and_a_caller_in_none_is_refused(): array
    {
        $askers = [];
        foreach ($this->world() as $asker) {
            if ($asker->type === HolderAsker::OPERATION) {
                $askers[$asker->operationId] = $asker;
            }
        }
        $this->links = new HolderLinks($this->app, $this->app->make(ConnectionInterface::class));
        $this->nobody = $this->callers()->holding([]);
        $unasked = [];
        $wrong = [];
        $asked = 0;
        foreach ($this->contractOperations() as $operationId => $operation) {
            $builtIn = $operation['x-builtIn'] ?? null;
            if (! is_array($builtIn) || ($operation['x-firstParty'] ?? false) === true) {
                continue;
            }
            $asker = $askers[$operationId] ?? null;
            if ($asker === null) {
                // Every operation is an asker, unless `MH_HOLDERS_ONLY` names some alone.
                $this->assertNotFalse(getenv('MH_HOLDERS_ONLY'), "The operation {$operationId} is no asker.");

                continue;
            }
            $asked++;
            $this->operation = $operation;
            // A person's own sign-in carries the scope everything: an operation that takes no such token is reached by
            // its holders through a link alone.
            $signedIn = in_array('everything', (array) ($operation['x-scopes'] ?? []), true);
            foreach ((array) ($builtIn['for'] ?? []) as $holder) {
                $holder = (string) $holder;
                $cases = match (true) {
                    $holder === 'scopeSubject' => $this->asLinks($asker, (array) ($operation['x-scopes'] ?? [])),
                    ! $signedIn => [$holder => 'its scopes include no token a person signs in with'],
                    isset(self::BY_WHO[$holder]) => [$holder => $this->asWhoTheyAre($asker, self::BY_WHO[$holder])],
                    in_array($holder, self::BY_RECORD, true) => [$holder => $this->asRelationship($asker, $holder)],
                    default => [$holder => 'the test makes no caller who stands in it'],
                };
                foreach ($cases as $case => $found) {
                    if (is_string($found)) {
                        $unasked[] = $operationId.' for '.$case.': '.$found;

                        continue;
                    }
                    [$values, $answer] = $found;
                    if (! $this->permitted($answer)) {
                        $wrong[] = $operationId.' | '.$case.' | '.$answer['answer'].' naming '.self::named($answer).' | permitted | '.json_encode($values);
                    }
                    // An operation for the caller's own records answers anyone about their own.
                    $none = ($operation['x-ownRecords'] ?? false) === true ? null : $this->nobodyAnswer($asker, $values);
                    if ($none !== null && $this->permitted($none)) {
                        $wrong[] = $operationId.' | nobody, on '.$case.'\'s records | '.$none['answer'].' | refused | '.json_encode($values);
                    }
                }
            }
            // One of the few operations built in for fewer of its key's people: each of the key's people it leaves out is refused.
            foreach (isset(PermissionCatalogue::FEWER_FOR[$operationId]) && $signedIn ? $this->leftOut($operation) : [] as $holder) {
                $found = in_array($holder, self::BY_RECORD, true) ? $this->asRelationship($asker, $holder) : 'the test makes no caller who stands in it';
                if (is_string($found)) {
                    $unasked[] = $operationId.' not for '.$holder.': '.$found;

                    continue;
                }
                [$values, $answer] = $found;
                if ($this->permitted($answer)) {
                    $wrong[] = $operationId.' | '.$holder.', whom it leaves out | '.$answer['answer'].' | refused | '.json_encode($values);
                }
            }
            $each = array_map('strval', (array) ($builtIn['forEach'] ?? []));
            if ($each !== []) {
                $found = $this->asEach($asker, $each);
                if (is_string($found)) {
                    $unasked[] = $operationId.' for each of '.json_encode($each).': '.$found;
                } else {
                    foreach ($found as $case => $answer) {
                        if (is_string($answer)) {
                            $unasked[] = $operationId.' for '.$case.': '.$answer;

                            continue;
                        }
                        $together = $case === 'together';
                        if ($this->permitted($answer) !== $together) {
                            $wrong[] = $operationId.' | '.$case.' | '.$answer['answer'].' naming '.self::named($answer).' | '.($together ? 'permitted' : 'refused');
                        }
                    }
                }
            }
        }

        $this->assertGreaterThan(150, $asked, 'The operations built in for someone were found.');
        $this->assertSame([], $wrong, 'Each caller answered otherwise than the operation\'s built-in holders say: operation | caller | answer | expected | the path\'s values.');

        return [...$unasked, ...$this->uncalled];
    }

    /**
     * @param  list<string>  $unasked  Each holder not asked, with why.
     */
    #[Depends('test_each_built_in_holder_is_permitted_and_a_caller_in_none_is_refused')]
    public function test_every_built_in_holder_had_a_caller_to_be_asked(array $unasked): void
    {
        if ($unasked !== []) {
            $this->markTestSkipped(count($unasked)." built-in holders were not asked, so the rule is not proven for them:\n".implode("\n", $unasked));
        }
        $this->assertSame([], $unasked);
    }

    /**
     * The people an operation built in for fewer of its mine key's people leaves out: those the key's catalogue
     * row names that the operation does not.
     *
     * @param  array<string, mixed>  $operation  The contract's entry of the operation.
     * @return list<string>
     */
    private function leftOut(array $operation): array
    {
        $parts = explode('.', (string) ($operation['x-permission'] ?? ''));
        $twin = implode('.', [$parts[0], $parts[1] ?? '', 'mine', ...array_slice($parts, 2)]);
        $catalogue = (array) ($this->contract()['x-catalogues']['permissions'][$twin]['builtInFor'] ?? []);

        return array_values(array_diff(array_filter($catalogue, 'is_string'), array_map('strval', (array) ($operation['x-builtIn']['for'] ?? []))));
    }

    /**
     * Ask as a caller who stands in a relationship to every record of the path it can reach: the path's values and
     * the answer, or why no such caller was asked.
     *
     * @param  HolderAsker  $asker  The operation.
     * @param  string  $relationship  The relationship.
     * @return array{0: array<string, string>, 1: array{answer: string, error: array<string, mixed>}}|string
     */
    private function asRelationship(HolderAsker $asker, string $relationship): array|string
    {
        $world = $this->holderWorld();
        $parameters = $asker->parameters();
        $why = 'the world holds nobody who stands in it to a record of its path';
        foreach ($world->callersOf($relationship) as $caller) {
            // The subject is everyone's person: standing in another relationship too, they would be asked as both.
            if ($relationship !== 'own' && $caller === $world->subject) {
                continue;
            }
            $filter = $world->filterOf($relationship, $caller);
            $reached = array_values(array_filter($parameters, static fn (string $parameter): bool => $world->reaches($parameter, $filter)));
            if ($parameters !== [] && $reached === []) {
                $why = 'the relationship reaches no record of its path the world chooses by';

                continue;
            }
            $filtered = [];
            $values = $this->chosenUnder($asker, array_fill_keys($reached, $filter), $filtered);
            if ($values === null || array_diff($reached, $filtered) !== []) {
                continue;
            }
            $answer = $this->askServed($asker, $this->callers()->personToken($caller), $values);
            if (is_string($answer)) {
                $why = $answer;

                continue;
            }

            return [$values, $answer];
        }

        return $why;
    }

    /**
     * Ask as a caller who stands in a holder by who they are, on their own records where the path names a type of
     * them, and the world's choice otherwise.
     *
     * @param  HolderAsker  $asker  The operation.
     * @param  string  $relationship  The relationship whose callers the world names the caller among.
     * @return array{0: array<string, string>, 1: array{answer: string, error: array<string, mixed>}}|string
     */
    private function asWhoTheyAre(HolderAsker $asker, string $relationship): array|string
    {
        $world = $this->holderWorld();
        $caller = $world->callersOf($relationship)[0] ?? null;
        if ($caller === null) {
            return 'the world names nobody who stands in it';
        }
        $filter = $world->filterOf('own', $caller);
        $values = $this->chosenUnder($asker, array_fill_keys(array_values(array_filter($asker->parameters(), static fn (string $parameter): bool => $world->reaches($parameter, $filter))), $filter));
        if ($values === null) {
            return 'the world holds no record for its path';
        }
        $answer = $this->askServed($asker, $this->callers()->personToken($caller), $values);

        return is_string($answer) ? $answer : [$values, $answer];
    }

    /**
     * Ask as a token of a link issued for a record on the path, for each type of link whose scope the operation
     * declares: by the type, the path's values and the answer, or why none of the type was asked.
     *
     * @param  HolderAsker  $asker  The operation.
     * @param  array<mixed>  $scopes  The scopes it declares.
     * @return array<string, array{0: array<string, string>, 1: array{answer: string, error: array<string, mixed>}}|string>
     */
    private function asLinks(HolderAsker $asker, array $scopes): array
    {
        $world = $this->holderWorld();
        $links = $this->links ?? throw new \LogicException('The links are made first.');
        $parameters = $asker->parameters();
        $found = [];
        foreach (SinglePurposeLinkType::cases() as $type) {
            if (! in_array($type->scope()->value, $scopes, true)) {
                continue;
            }
            $case = 'scopeSubject by a link to '.$type->value;
            $found[$case] = 'the world holds no record such a link stands for on its path';
            foreach ($links->subjects($type) as [$recordId, $filter]) {
                $reached = array_values(array_filter($parameters, static fn (string $parameter): bool => $world->reaches($parameter, $filter)));
                $filtered = [];
                $values = $parameters !== [] && $reached === [] ? null : $this->chosenUnder($asker, array_fill_keys($reached, $filter), $filtered);
                if ($values === null || array_diff($reached, $filtered) !== []) {
                    continue;
                }
                $answer = $this->askServed($asker, $this->nobody, $values, static fn (): string => $links->token($type, $recordId));
                if (is_string($answer)) {
                    $found[$case] = $answer;

                    continue;
                }
                $found[$case] = [$values, $answer];

                break;
            }
        }

        return $found === [] ? ['scopeSubject' => 'it declares no scope of a link, so a hand-over\'s token stands in it, which the test does not make'] : $found;
    }

    /**
     * Ask the relationships that count only together: a caller who stands in each to its own record of the path,
     * then the same caller standing in each alone, every other record being one of another person who stands in its
     * relationship and that the caller stands in nothing to. By case, the answer or why the case was not asked; or
     * why no caller was asked.
     *
     * @param  HolderAsker  $asker  The operation.
     * @param  array<string, string>  $each  The relationship to each parameter's record, by the parameter.
     * @return array<string, array{answer: string, error: array<string, mixed>}|string>|string
     */
    private function asEach(HolderAsker $asker, array $each): array|string
    {
        $world = $this->holderWorld();
        $callers = [];
        foreach (array_unique(array_values($each)) as $relationship) {
            if (! in_array($relationship, self::BY_RECORD, true)) {
                return 'the test makes no caller who stands in '.$relationship.' by a record';
            }
            $callers = [...$callers, ...$world->callersOf($relationship)];
        }
        $why = 'the world holds nobody who stands in each to a record of its path';
        $best = null;
        foreach (array_values(array_unique($callers)) as $caller) {
            if ($caller === $world->subject) {
                continue;
            }
            $filters = array_map(static fn (string $relationship): array => $world->filterOf($relationship, $caller), $each);
            $filtered = [];
            $values = $this->chosenUnder($asker, $filters, $filtered);
            if ($values === null || array_diff(array_keys($each), $filtered) !== []) {
                continue;
            }
            $token = $this->callers()->personToken($caller);
            $together = $this->askServed($asker, $token, $values);
            if (is_string($together)) {
                $why = $together;

                continue;
            }
            $answers = ['together' => $together];
            foreach ($each as $standing => $relationship) {
                $alone = $this->aloneIn($asker, $each, $standing, $caller);
                $answers[$relationship.' alone, to '.$standing] = $alone === null ? 'the world holds no record of its path where the caller stands in it alone' : $this->askServed($asker, $token, $alone);
            }
            if (array_filter($answers, 'is_string') === []) {
                return $answers;
            }
            // A caller who could not be asked each case alone is kept, unless a later one can.
            $best ??= $answers;
        }

        return $best ?? $why;
    }

    /**
     * The path's values where a caller stands in one relationship of several to its record, and every other record
     * is one of another person who stands in its relationship and the caller stands in nothing to; null where the
     * world holds none.
     *
     * @param  HolderAsker  $asker  The operation.
     * @param  array<string, string>  $each  The relationship to each parameter's record, by the parameter.
     * @param  string  $standing  The parameter whose record the caller stands in its relationship to.
     * @param  int  $caller  The caller's person, by key.
     * @return ?array<string, string>
     */
    private function aloneIn(HolderAsker $asker, array $each, string $standing, int $caller): ?array
    {
        $world = $this->holderWorld();
        $choices = [[$standing => $world->filterOf($each[$standing], $caller)]];
        foreach ($each as $parameter => $relationship) {
            if ($parameter === $standing) {
                continue;
            }
            $others = [];
            foreach ($choices as $chosen) {
                foreach ($world->callersOf($relationship) as $other) {
                    if ($other !== $caller) {
                        $others[] = [...$chosen, $parameter => $world->filterOf($relationship, $other)];
                    }
                }
            }
            $choices = $others;
        }
        foreach ($choices as $filters) {
            $filtered = [];
            $values = $this->chosenUnder($asker, $filters, $filtered);
            if ($values === null || array_diff(array_keys($each), $filtered) !== []) {
                continue;
            }
            foreach ($each as $parameter => $relationship) {
                if ($parameter !== $standing && $world->isUnder($parameter, $values[$parameter], $world->filterOf($relationship, $caller))) {
                    continue 2;
                }
            }

            return $values;
        }

        return null;
    }

    /**
     * Ask a caller on the path's values, where the system admin is let past the steps that judge the caller there:
     * the answer, or, where the admin is not, why the records do not serve the ask (a file not kept, a record of
     * another type), so that no caller's answer there says what the rule says.
     *
     * @param  HolderAsker  $asker  The operation.
     * @param  string  $token  The caller's token.
     * @param  array<string, string>  $values  The path's values.
     * @param  ?\Closure(): string  $swap  Gives, inside the call's transaction, the token the call is made with instead.
     * @return array{answer: string, error: array<string, mixed>}|string
     */
    private function askServed(HolderAsker $asker, string $token, array $values, ?\Closure $swap = null): array|string
    {
        // The admin holds every key a role is given, so asks only an operation that asks one (not one built in
        // alone, which the admin is no holder of) and takes a token a person signs in with.
        $admin = isset($this->operation['x-permission']) && in_array('everything', (array) ($this->operation['x-scopes'] ?? []), true)
            ? ($this->adminAnswers[$asker->operationId.' '.json_encode($values)] ??= $this->bareAs($asker, $this->callers()->tokenOf('systemAdmin'), $values))
            : null;
        if ($admin !== null && ! $this->permitted($admin)) {
            return 'the world\'s record for its path is answered '.$admin['answer'].' to All permissions too';
        }
        $answer = $this->bareAs($asker, $token, $values, $swap);
        if (str_starts_with($answer['answer'], 'thrown:')) {
            return 'the caller could not be made: '.(string) ($answer['error']['message'] ?? '');
        }

        return $answer;
    }

    /**
     * The answer the caller who holds nothing is given on the path's values, asked once for each.
     *
     * @param  HolderAsker  $asker  The operation.
     * @param  array<string, string>  $values  The path's values.
     * @return array{answer: string, error: array<string, mixed>}
     */
    private function nobodyAnswer(HolderAsker $asker, array $values): array
    {
        return $this->nobodyAnswers[$asker->operationId.' '.json_encode($values)] ??= $this->bareAs($asker, $this->nobody, $values);
    }

    /**
     * Whether an answer lets the caller past the steps that judge who calls: anything but a refusal of 401, 403 or
     * `404:notFound`, and a call that threw; a refusal naming a key the operation's own code asks a second time
     * (`x-alsoAsks`) is past them, unless that key is the operation's own or its mine twin, which the steps ask.
     *
     * @param  array{answer: string, error: array<string, mixed>}  $answer  The answer.
     */
    private function permitted(array $answer): bool
    {
        $own = is_string($this->operation['x-permission'] ?? null) ? (string) $this->operation['x-permission'] : '';
        $steps = $own === '' ? [] : [$own, (string) preg_replace('/^([^.]+\.[^.]+)\.(?!mine\.)/', '$1.mine.', $own)];
        $second = array_values(array_diff(array_map('strval', (array) ($this->operation['x-alsoAsks'] ?? [])), $steps));
        if ($answer['answer'] === '403:permissionMissing' && in_array($answer['error']['permission'] ?? null, $second, true)) {
            return true;
        }

        return preg_match('/^(40[13]|404:notFound|thrown:)/', $answer['answer']) !== 1;
    }

    /**
     * The permission a refusal names, or `nothing`.
     *
     * @param  array{answer: string, error: array<string, mixed>}  $answer  The answer.
     */
    private static function named(array $answer): string
    {
        return is_string($answer['error']['permission'] ?? null) ? $answer['error']['permission'] : 'nothing';
    }
}
