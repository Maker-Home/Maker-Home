<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use App\Http\Middleware\RequireIfMatch;
use App\Services\Contract\ContractFiles;
use App\Services\Contract\TagReads;
use App\Support\Api\RecordTag;
use Tests\TestCase;

/**
 * What a write answers, and which records carry a tag, as the contract gives them (API-26, API-1): a write that
 * takes a tag answers the record whose tag it took, so the next write can send the tag it was given.
 */
final class WriteAnswerContractTest extends TestCase
{
    /** Where the contract names a schema of its own. */
    private const string SCHEMAS = '#/components/schemas/';

    /**
     * The writes that take a tag and answer what no read gives, each with its reason. A census that only shrinks.
     */
    public const array ANSWERS_OF_THEIR_OWN = [
        'approveSessionReviewPicture' => 'A picture has no read of its own: its tag is drawn from the review, which lists it, and it answers the picture as the review lists it.',
        'setSignatureScan' => 'A signature has no read of its own: its tag is drawn from the agreement row that lists it, and it answers the signature as the row lists it.',
        'setTaxClass' => 'A tax class has no read of its own: its tag is drawn from the tax table, which lists it, and it answers the class as the table lists it.',
        'retireCategory' => 'A retired category is listed nowhere, and has no read: it answers the record as it now stands, with when it was retired.',
        'retireProfileField' => 'A retired profile field is listed nowhere, and has no read: it answers its key, never used again, and how many values went with it.',
    ];

    public function test_a_write_that_takes_a_tag_answers_what_the_read_of_its_tag_answers(): void
    {
        $this->assertSame([], self::taggedWriteFindings($this->contract()));
    }

    public function test_the_walk_fails_a_tagged_write_that_answers_another_record_and_passes_one_that_holds_it(): void
    {
        $contract = $this->contract();
        $contract['paths']['/api/v1/documents/{documentId}']['patch']['responses']['200']['content']['application/json']['schema'] = ['$ref' => self::SCHEMAS.'person'];
        $contract['components']['schemas']['program']['properties']['sketch'] = ['$ref' => self::SCHEMAS.'session'];
        $contract['paths']['/api/v1/sessions/{sessionId}']['patch']['responses']['200']['content']['application/json']['schema'] = ['$ref' => self::SCHEMAS.'program'];
        $contract['paths']['/api/v1/categories/{categoryId}']['patch']['responses']['200']['content']['application/json']['schema'] = ['$ref' => self::SCHEMAS.'person'];
        unset($contract['paths']['/api/v1/categories/{categoryId}']['delete']);

        $this->assertSame([
            'changeCategory: takes the tag listCategories gives, and answers person, not categoryHeading, a declared shape of it or a record holding it',
            'changeDocument: takes the tag readDocument gives, and answers person, not document, a declared shape of it or a record holding it',
            'ANSWERS_OF_THEIR_OWN names retireCategory, which is no write that takes a tag',
        ], self::taggedWriteFindings($contract), 'changeSession answers a record that holds the session at its first level.');
    }

    public function test_a_change_of_a_record_or_of_a_part_answers_what_its_read_answers(): void
    {
        $this->assertSame([], self::changeFindings($this->contract()));
    }

    public function test_the_walk_fails_a_change_or_a_part_that_answers_another_record_than_its_read(): void
    {
        $contract = $this->contract();
        $contract['paths']['/api/v1/people/{personId}/referralCode']['put']['responses']['200']['content']['application/json']['schema'] = ['$ref' => self::SCHEMAS.'program'];
        $contract['paths']['/api/v1/people/{personId}']['patch']['responses']['200']['content']['application/json']['schema'] = ['$ref' => self::SCHEMAS.'program'];
        $contract['paths']['/api/v1/people/{personId}/note']['put']['responses']['200']['content']['application/json']['schema'] = ['$ref' => self::SCHEMAS.'person'];

        $this->assertSame([
            'changePerson: changes /api/v1/people/{personId}, and answers program, not person as readPerson answers',
            'setPersonNote: changes /api/v1/people/{personId}/note, and answers person, not personNote as readPersonNote answers',
            'setReferralCode: changes /api/v1/people/{personId}/referralCode, and answers program, not person as readPerson answers',
        ], self::changeFindings($contract));
    }

    public function test_every_record_an_answer_reaches_carries_a_tag_but_a_webhooks_body(): void
    {
        $this->assertSame([], self::untaggedFindings($this->contract()));
    }

    public function test_the_walk_fails_a_record_with_an_id_and_no_tag(): void
    {
        $contract = $this->contract();
        unset($contract['components']['schemas']['document']['properties'][RecordTag::FIELD]);

        $this->assertSame(['document: has an id and no etag'], self::untaggedFindings($contract));
    }

    /**
     * The committed contract, decoded.
     *
     * @return array<string, mixed>
     */
    private function contract(): array
    {
        return ContractFiles::read($this->app->make(ContractFiles::class)->contractPath());
    }

    /**
     * What is wrong with the answers of a contract's writes that take a tag: each answers 204, or what the read of
     * its tag answers (the row, for a list), or a shape `x-ifMatch` declares, or a record that holds one of them as
     * a field at its first level; but for {@see self::ANSWERS_OF_THEIR_OWN}, each line of which must be such a
     * write.
     *
     * @param  array<string, mixed>  $contract  The contract, decoded.
     * @return list<string>
     */
    private static function taggedWriteFindings(array $contract): array
    {
        $gets = self::gets($contract);
        $findings = [];
        $seen = [];
        foreach (self::operations($contract) as $operation) {
            $read = $operation['x-ifMatch'][TagReads::READ] ?? null;
            if (! is_string($operation['x-ifMatch'][RequireIfMatch::OF] ?? null) || ! is_string($read) || ! isset($gets[$read])) {
                continue;
            }
            $id = (string) $operation['operationId'];
            if (array_key_exists($id, self::ANSWERS_OF_THEIR_OWN)) {
                $seen[$id] = true;

                continue;
            }
            [$status, $answer] = self::answer($operation);
            if ($status === '204') {
                continue;
            }
            $record = self::readRecord($contract, $gets[$read]);
            $shapes = array_values(array_filter((array) ($operation['x-ifMatch'][RequireIfMatch::SHAPES] ?? []), 'is_string'));
            $taken = [...($record === null ? [] : [$record]), ...$shapes];
            if ($answer !== null && (in_array($answer, $taken, true) || array_intersect($taken, self::firstLevel($contract, $answer)) !== [])) {
                continue;
            }
            $findings[] = "{$id}: takes the tag {$read} gives, and answers ".($answer ?? 'no schema of its own').', not '.($record ?? 'a record').', a declared shape of it or a record holding it';
        }
        sort($findings);
        foreach (array_keys(self::ANSWERS_OF_THEIR_OWN) as $id) {
            if (! isset($seen[$id])) {
                $findings[] = "ANSWERS_OF_THEIR_OWN names {$id}, which is no write that takes a tag";
            }
        }

        return $findings;
    }

    /**
     * What is wrong with the answers of a contract's changes: a PATCH, and a PUT or a DELETE of a part (a path that
     * ends on a word after an id), answers 204, or what the read of its path answers, or of the record the part is
     * of where the part has no read, or a shape `x-ifMatch` declares, or a record that holds one of them at its first
     * level. A change with no read on either path is the walk of tagged writes'.
     *
     * @param  array<string, mixed>  $contract  The contract, decoded.
     * @return list<string>
     */
    private static function changeFindings(array $contract): array
    {
        $findings = [];
        foreach ((array) $contract['paths'] as $path => $item) {
            $path = (string) $path;
            $segments = explode('/', $path);
            $last = (string) end($segments);
            $parent = implode('/', array_slice($segments, 0, -1));
            $partOfRecord = ! str_starts_with($last, '{') && str_ends_with($parent, '}');
            foreach ((array) $item as $method => $operation) {
                if (! is_array($operation) || ! ($method === 'patch' || ($partOfRecord && in_array($method, ['put', 'delete'], true)))) {
                    continue;
                }
                $get = $item['get'] ?? (is_array($contract['paths'][$parent]['get'] ?? null) ? $contract['paths'][$parent]['get'] : null);
                if (! is_array($get)) {
                    continue;
                }
                [$status, $answer] = self::answer($operation);
                $record = self::readRecord($contract, $get);
                if ($status === '204' || $record === null) {
                    continue;
                }
                $taken = [$record, ...array_values(array_filter((array) ($operation['x-ifMatch'][RequireIfMatch::SHAPES] ?? []), 'is_string'))];
                if ($answer !== null && (in_array($answer, $taken, true) || array_intersect($taken, self::firstLevel($contract, $answer)) !== [])) {
                    continue;
                }
                $findings[] = "{$operation['operationId']}: changes {$path}, and answers ".($answer ?? 'no schema of its own').", not {$record} as {$get['operationId']} answers";
            }
        }
        sort($findings);

        return $findings;
    }

    /**
     * The records an answer reaches that have an `id` and no `etag`: every schema an operation's success reaches,
     * but those the contract's webhooks send, a webhook's body being no record of the API.
     *
     * @param  array<string, mixed>  $contract  The contract, decoded.
     * @return list<string>
     */
    private static function untaggedFindings(array $contract): array
    {
        $bodies = [];
        self::reach($contract, $contract['webhooks'] ?? [], $bodies);
        $reached = [];
        foreach (self::operations($contract) as $operation) {
            foreach ((array) ($operation['responses'] ?? []) as $status => $response) {
                if (str_starts_with((string) $status, '2')) {
                    self::reach($contract, $response, $reached);
                }
            }
        }
        $findings = [];
        foreach (array_keys(array_diff_key($reached, $bodies)) as $name) {
            $properties = (array) ($contract['components']['schemas'][$name]['properties'] ?? []);
            if (array_key_exists('id', $properties) && ! array_key_exists(RecordTag::FIELD, $properties)) {
                $findings[] = "{$name}: has an id and no etag";
            }
        }
        sort($findings);

        return $findings;
    }

    /**
     * Every operation of a contract.
     *
     * @param  array<string, mixed>  $contract  The contract, decoded.
     * @return list<array<string, mixed>>
     */
    private static function operations(array $contract): array
    {
        $operations = [];
        foreach ((array) $contract['paths'] as $item) {
            foreach ((array) $item as $operation) {
                if (is_array($operation) && is_string($operation['operationId'] ?? null)) {
                    $operations[] = $operation;
                }
            }
        }

        return $operations;
    }

    /**
     * The GETs of a contract, by id.
     *
     * @param  array<string, mixed>  $contract  The contract, decoded.
     * @return array<string, array<string, mixed>>
     */
    private static function gets(array $contract): array
    {
        $gets = [];
        foreach ((array) $contract['paths'] as $item) {
            if (is_array($item) && is_array($item['get'] ?? null) && is_string($item['get']['operationId'] ?? null)) {
                $gets[$item['get']['operationId']] = $item['get'];
            }
        }

        return $gets;
    }

    /**
     * An operation's success status, and the named schema its JSON answer is, null for none.
     *
     * @param  array<string, mixed>  $operation  The operation as written.
     * @return array{0: ?string, 1: ?string}
     */
    private static function answer(array $operation): array
    {
        foreach ((array) ($operation['responses'] ?? []) as $status => $response) {
            if (str_starts_with((string) $status, '2')) {
                return [(string) $status, self::named($response['content']['application/json']['schema'] ?? null)];
            }
        }

        return [null, null];
    }

    /**
     * The record a read gives: its answer, or the row of the page it answers.
     *
     * @param  array<string, mixed>  $contract  The contract, decoded.
     * @param  array<string, mixed>  $get  The read as written.
     */
    private static function readRecord(array $contract, array $get): ?string
    {
        [, $answer] = self::answer($get);
        $properties = $answer === null ? [] : (array) ($contract['components']['schemas'][$answer]['properties'] ?? []);
        if (array_key_exists('nextCursor', $properties) && is_array($properties['items'] ?? null)) {
            return self::named($properties['items']['items'] ?? null);
        }

        return $answer;
    }

    /**
     * The named schemas a schema holds as a field at its first level, itself or as null beside it.
     *
     * @param  array<string, mixed>  $contract  The contract, decoded.
     * @param  string  $name  The schema's name.
     * @return list<string>
     */
    private static function firstLevel(array $contract, string $name): array
    {
        $held = [];
        foreach ((array) ($contract['components']['schemas'][$name]['properties'] ?? []) as $property) {
            $property = (array) $property;
            foreach ([$property, ...(array) ($property['oneOf'] ?? [])] as $form) {
                $named = self::named($form);
                if ($named !== null) {
                    $held[] = $named;
                }
            }
        }

        return $held;
    }

    /**
     * The named schemas a part of a contract reaches, at every depth.
     *
     * @param  array<string, mixed>  $contract  The contract, decoded.
     * @param  array<mixed>|scalar|null  $part  The part: a schema, a list of them, or a value within one.
     * @param  array<string, true>  $reached  The schemas reached so far, added to.
     */
    private static function reach(array $contract, mixed $part, array &$reached): void
    {
        if (! is_array($part)) {
            return;
        }
        $named = self::named($part);
        if ($named !== null && ! isset($reached[$named]) && is_array($contract['components']['schemas'][$named] ?? null)) {
            $reached[$named] = true;
            self::reach($contract, $contract['components']['schemas'][$named], $reached);
        }
        foreach ($part as $value) {
            self::reach($contract, $value, $reached);
        }
    }

    /**
     * The name of the schema a reference names; null for anything else.
     *
     * @param  array<mixed>|scalar|null  $schema  The schema as written; anything but an array is no reference.
     */
    private static function named(mixed $schema): ?string
    {
        $reference = is_array($schema) ? ($schema['$ref'] ?? null) : null;

        return is_string($reference) && str_starts_with($reference, self::SCHEMAS) ? substr($reference, strlen(self::SCHEMAS)) : null;
    }
}
