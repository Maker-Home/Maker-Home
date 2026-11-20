<?php

declare(strict_types=1);

namespace Tests\Support\Api;

use Illuminate\Testing\AssertableJsonString;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;

/**
 * An answer a test of an operation reads (docs/design.md API-26): Laravel's test response, whose assertions
 * of a whole answer or of a part of one compare it through {@see ApiTestCase::withoutTags()} where what the
 * test expects names no `etag`, since a record's version tag is made from all of the record. Where it
 * names one, the answer is compared as it came.
 *
 * @template TResponse of Response
 *
 * @extends TestResponse<TResponse>
 */
final class AnswerTestResponse extends TestResponse
{
    /**
     * Assert that the answer at a path is what the test expects, its tags aside where it expects none.
     *
     * @param  string  $path  The path, as Laravel's `json()` takes it; its parent declares no type.
     * @param  array<mixed>|scalar|\BackedEnum|\Closure|null  $expect  What it holds, or a closure that judges it.
     * @return $this
     */
    #[\Override]
    public function assertJsonPath(mixed $path, mixed $expect): static
    {
        $this->body($expect)->assertPath($path, $expect);

        return $this;
    }

    /**
     * Assert that the answer at a path holds what the test expects in any order, its tags aside where it
     * expects none.
     *
     * @param  string  $path  The path; its parent declares no type.
     * @param  array<mixed>  $expect  What it holds.
     * @return $this
     */
    #[\Override]
    public function assertJsonPathCanonicalizing(mixed $path, array $expect): static
    {
        $this->body($expect)->assertPathCanonicalizing($path, $expect);

        return $this;
    }

    /**
     * Assert that the answer is exactly what the test expects, its tags aside where it expects none.
     *
     * @param  array<mixed>  $data  The answer expected.
     * @return $this
     */
    #[\Override]
    public function assertExactJson(array $data): static
    {
        $this->body($data)->assertExact($data);

        return $this;
    }

    /**
     * The answer's body to compare with what a test expects: without tags, unless the test expects one.
     *
     * @param  array<mixed>|scalar|\BackedEnum|\Closure|null  $expect  What the test expects.
     */
    private function body(mixed $expect): AssertableJsonString
    {
        $decoded = $this->decodeResponseJson();
        if (str_contains((string) json_encode($expect), '"etag"')) {
            return $decoded;
        }
        $without = ApiTestCase::withoutTags($decoded->json());

        return new AssertableJsonString(is_array($without) ? $without : []);
    }
}
