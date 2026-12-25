<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Admin;

use App\Support\Admin\PendingReauthentication;
use App\Support\Admin\ReauthenticationType;
use PHPUnit\Framework\TestCase;

/**
 * A pending reauthentication keeps the form's fields as sent, is read back as it was unless it would send the browser
 * to another site, counts the dialogs it went through once, and is sent only for the person who sent it (SEC-59).
 */
final class PendingReauthenticationTest extends TestCase
{
    public function test_nested_fields_are_kept_as_the_form_sent_them(): void
    {
        $input = [
            'name' => 'Helpers',
            'permissions' => ['a.b.c', 'd.e.f'],
        ];
        $pending = new PendingReauthentication('createRole', 'POST', '/admin/roles', $input, 'ZqZqZq01');

        $this->assertSame($input, PendingReauthentication::fromStored($pending->toArray())?->input);
    }

    public function test_one_kept_is_read_back_as_it_was(): void
    {
        $pending = new PendingReauthentication('changeRole', 'PATCH', '/admin/roles/abc', ['name' => 'Helpers'], 'ZqZqZq01', 1, '/admin/roles/abc?tab=holders', ['roleId' => 'abc'], 'PersonPe', ReauthenticationType::Reauthentication, [ReauthenticationType::SecondFactor]);

        $this->assertEquals($pending, PendingReauthentication::fromStored($pending->toArray()));
    }

    public function test_one_that_waits_for_the_second_factor_has_no_reauthentication_and_is_read_back(): void
    {
        $pending = new PendingReauthentication('readPage', 'GET', '/admin/roles', ['cursor' => 'next'], null, 1, null, [], 'PersonPe', ReauthenticationType::SecondFactor);

        $this->assertEquals($pending, PendingReauthentication::fromStored($pending->toArray()));
        $this->assertTrue($pending->isPage());
        $this->assertSame('/admin/roles?cursor=next', $pending->pageUrl());
    }

    public function test_one_that_would_send_the_browser_to_another_site_is_not_read_back(): void
    {
        foreach (['//other.example/admin', 'https://other.example/admin', 'admin/roles', '/\\other.example'] as $path) {
            $this->assertNull(PendingReauthentication::fromStored(['operationId' => 'createRole', 'method' => 'POST', 'path' => $path, 'input' => [], 'reauthenticationId' => 'p']), $path);
        }
        $this->assertNull(PendingReauthentication::fromStored(['operationId' => 'createRole', 'method' => 'POST', 'path' => '/admin/roles', 'input' => [], 'reauthenticationId' => 7]));
        $this->assertNull(PendingReauthentication::fromStored(['operationId' => 'createRole', 'method' => 'POST', 'path' => '/admin/roles', 'input' => [], 'from' => '//other.example/admin']));
    }

    public function test_the_dialogs_it_went_through_count_its_own_once(): void
    {
        $this->assertSame([ReauthenticationType::SecondFactor, ReauthenticationType::Reauthentication], (new PendingReauthentication('a', 'POST', '/a', [], 'p', null, null, [], null, ReauthenticationType::Reauthentication, [ReauthenticationType::SecondFactor]))->tripsMade());
        $this->assertSame([ReauthenticationType::Reauthentication], (new PendingReauthentication('a', 'POST', '/a', [], 'p', null, null, [], null, ReauthenticationType::Reauthentication, [ReauthenticationType::Reauthentication]))->tripsMade());
    }

    public function test_it_is_sent_only_for_the_person_who_sent_it_and_waits_until_its_end(): void
    {
        $pending = new PendingReauthentication('a', 'POST', '/a', [], 'p', 100, null, [], 'PersonPe');

        $this->assertTrue($pending->belongsTo('PersonPe'));
        $this->assertFalse($pending->belongsTo('SomeoneE'));
        $this->assertFalse($pending->belongsTo(null));
        $this->assertFalse((new PendingReauthentication('a', 'POST', '/a', []))->belongsTo(null));
        $this->assertFalse($pending->hasRunOut(99));
        $this->assertTrue($pending->hasRunOut(100));
    }
}
