<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use App\Services\Contract\SchemaValidator;
use PHPUnit\Framework\TestCase;

/**
 * Each schema form the generator writes is checked, and a value that keeps it passes.
 */
final class SchemaValidatorTest extends TestCase
{
    public function test_each_form_the_generator_writes_is_checked(): void
    {
        $schema = ['type' => 'object', 'additionalProperties' => false, 'required' => ['code', 'tags'], 'properties' => [
            'code' => ['type' => 'string', 'pattern' => '^[A-Z]{3}$', 'minLength' => 3, 'maxLength' => 3],
            'tags' => ['type' => 'array', 'uniqueItems' => true, 'minItems' => 1, 'maxItems' => 2, 'items' => ['type' => 'string']],
            'counts' => ['type' => 'object', 'additionalProperties' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 9]],
            'level' => ['type' => 'string', 'const' => 'high'],
            'link' => ['type' => ['string', 'null'], 'format' => 'uri'],
            'ratio' => ['type' => 'number'],
            'owner' => ['oneOf' => [['$ref' => '#/components/schemas/owner'], ['type' => 'null']]],
        ]];
        $schemas = ['owner' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['email'], 'properties' => ['email' => ['type' => 'string', 'format' => 'email']]]];
        $validator = new SchemaValidator;

        $this->assertSame([], $validator->problems(json_decode('{"code":"ABC","tags":["a"],"counts":{"x":1},"level":"high","link":null,"ratio":1,"owner":{"email":"person@example.org"}}', false), $schema, $schemas));
        $this->assertSame([
            'body.code: is shorter than 3',
            'body.code: does not keep the pattern ^[A-Z]{3}$',
            'body.tags: has more than 2 items',
            'body.tags: has an item twice',
            'body.counts.x: is more than 9',
            'body.level: is not "high"',
            'body.link: is not a uri',
            'body.owner: matches 0 of the alternatives, where it matches one',
        ], $validator->problems(json_decode('{"code":"ab","tags":["a","a","a"],"counts":{"x":10},"level":"low","link":"nowhere","ratio":0.5,"owner":{}}', false), $schema, $schemas));
        $this->assertSame(['body: has no code', 'body: has no tags'], $validator->problems(new \stdClass, $schema, $schemas));
        $this->assertSame(['body: is array, where it is object'], $validator->problems([], $schema, $schemas), 'An empty list is not an object.');
        $this->assertSame(['body: the schema missing is not defined'], $validator->problems('x', ['$ref' => '#/components/schemas/missing'], $schemas));
    }
}
