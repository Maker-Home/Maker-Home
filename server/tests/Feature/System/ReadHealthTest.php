<?php

declare(strict_types=1);

namespace Tests\Feature\System;

/**
 * The operation readHealth (docs/design.md OPS-4): public, for monitoring, and it says whether the server
 * can do its work and nothing else.
 */
final class ReadHealthTest extends SystemTestCase
{
    public function test_it_answers_anyone_with_its_status_and_nothing_else(): void
    {
        $response = $this->callOperation('GET', '/api/v1/health');

        $response->assertStatus(200)->assertExactJson(['status' => 'ok']);
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
    }

    public function test_a_person_signed_in_is_answered_the_same(): void
    {
        [, $as] = $this->person();

        $this->callOperation('GET', '/api/v1/health', headers: $as)->assertStatus(200)->assertExactJson(['status' => 'ok']);
    }

    public function test_an_undeclared_input_field_is_refused(): void
    {
        $this->callOperation('GET', '/api/v1/health?verbose=yes')->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['verbose']]]);
    }
}
