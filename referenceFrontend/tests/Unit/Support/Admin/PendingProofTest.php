<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Admin;

use App\Support\Admin\PendingProof;
use App\Support\Admin\ProofType;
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
        $pending = new PendingProof('createRole', 'POST', '/admin/roles', $input, 'ProofProofProofProof01');

        $this->assertSame($input, PendingProof::fromStored($pending->toArray())?->input);
    }

    public function test_one_kept_is_read_back_as_it_was(): void
    {
        $pending = new PendingProof('changeRole', 'PATCH', '/admin/roles/abc', ['name' => 'Helpers'], 'ProofProofProofProof01', 1, '/admin/roles/abc?tab=holders', ['roleId' => 'abc'], 'PersonPersonPerson0001', ProofType::FreshProof, [ProofType::SecondFactor]);

        $this->assertEquals($pending, PendingProof::fromStored($pending->toArray()));
    }

    public function test_one_that_waits_for_the_second_factor_has_no_proof_and_is_read_back(): void
    {
        $pending = new PendingProof('readPage', 'GET', '/admin/roles', ['cursor' => 'next'], null, 1, null, [], 'PersonPersonPerson0001', ProofType::SecondFactor);

        $this->assertEquals($pending, PendingProof::fromStored($pending->toArray()));
        $this->assertTrue($pending->isPage());
        $this->assertSame('/admin/roles?cursor=next', $pending->pageAddress());
    }

    public function test_one_that_would_send_the_browser_to_another_site_is_not_read_back(): void
    {
        foreach (['//other.example/admin', 'https://other.example/admin', 'admin/roles', '/\\other.example'] as $path) {
            $this->assertNull(PendingProof::fromStored(['operationId' => 'createRole', 'method' => 'POST', 'path' => $path, 'input' => [], 'proofId' => 'p']), $path);
        }
        $this->assertNull(PendingProof::fromStored(['operationId' => 'createRole', 'method' => 'POST', 'path' => '/admin/roles', 'input' => [], 'proofId' => 7]));
        $this->assertNull(PendingProof::fromStored(['operationId' => 'createRole', 'method' => 'POST', 'path' => '/admin/roles', 'input' => [], 'from' => '//other.example/admin']));
    }

    public function test_the_dialogs_it_went_through_count_its_own_once(): void
    {
        $this->assertSame([ProofType::SecondFactor, ProofType::FreshProof], (new PendingProof('a', 'POST', '/a', [], 'p', null, null, [], null, ProofType::FreshProof, [ProofType::SecondFactor]))->tripsMade());
        $this->assertSame([ProofType::FreshProof], (new PendingProof('a', 'POST', '/a', [], 'p', null, null, [], null, ProofType::FreshProof, [ProofType::FreshProof]))->tripsMade());
    }

    public function test_it_is_sent_only_for_the_person_who_sent_it_and_waits_until_its_end(): void
    {
        $pending = new PendingProof('a', 'POST', '/a', [], 'p', 100, null, [], 'PersonPersonPerson0001');

        $this->assertTrue($pending->belongsTo('PersonPersonPerson0001'));
        $this->assertFalse($pending->belongsTo('SomeoneElseEntirely001'));
        $this->assertFalse($pending->belongsTo(null));
        $this->assertFalse((new PendingProof('a', 'POST', '/a', []))->belongsTo(null));
        $this->assertFalse($pending->hasRunOut(99));
        $this->assertTrue($pending->hasRunOut(100));
    }
}
