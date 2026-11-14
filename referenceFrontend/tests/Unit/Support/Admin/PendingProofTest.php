<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Admin;

use App\Support\Admin\PendingProof;
use PHPUnit\Framework\TestCase;

final class PendingProofTest extends TestCase
{
    public function test_nested_fields_are_kept_as_the_form_sent_them(): void
    {
        $input = [
            'name' => 'Helpers',
            'levels' => ['members' => 'view', 'money' => 'none'],
            'permissionsApart' => ['a.b.c', 'd.e.f'],
        ];
        $pending = new PendingProof('createRole', 'POST', '/admin/roles', $input, 'https://server.example/signIn/freshProof/x');

        $this->assertSame($input, PendingProof::fromStored($pending->toArray())?->input);
    }

    public function test_one_kept_is_read_back_as_it_was(): void
    {
        $pending = new PendingProof('changeRole', 'PATCH', '/admin/roles/abc', ['name' => 'Helpers'], 'https://server.example/signIn/freshProof/x', 1, '/admin/roles/abc?tab=holders');

        $this->assertEquals($pending, PendingProof::fromStored($pending->toArray()));
    }

    public function test_one_that_would_send_the_browser_to_another_site_is_not_read_back(): void
    {
        foreach (['//other.example/admin', 'https://other.example/admin', 'admin/roles'] as $path) {
            $this->assertNull(PendingProof::fromStored(['operationId' => 'createRole', 'method' => 'POST', 'path' => $path, 'input' => [], 'proofAddress' => 'https://server.example/p']), $path);
        }
        $this->assertNull(PendingProof::fromStored(['operationId' => 'createRole', 'method' => 'POST', 'path' => '/admin/roles', 'input' => []]));
        $this->assertNull(PendingProof::fromStored(['operationId' => 'createRole', 'method' => 'POST', 'path' => '/admin/roles', 'input' => [], 'proofAddress' => 'https://server.example/p', 'from' => '//other.example/admin']));
    }
}
