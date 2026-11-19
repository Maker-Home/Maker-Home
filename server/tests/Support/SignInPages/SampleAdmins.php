<?php

declare(strict_types=1);

namespace Tests\Support\SignInPages;

use App\Models\People\Person;
use App\Support\SignInPages\SampleAdmin;
use Database\Fixtures\MembershipFixture;
use Database\Fixtures\SampleAdminFixture;
use Tests\TestCase;

/**
 * The two sample admins of a development machine (docs/design.md OPS-37), for a test that pins what holds
 * for both: the system admin and the second sample sign-in, who holds the Membership role alone. A test
 * takes {@see sampleAdmins()} for its data and is given each one's sign-in address, short name,
 * password and a read their role gives, and makes the person with {@see sampleAdminAt()}, as the sample
 * data makes them.
 *
 * @phpstan-require-extends TestCase
 */
trait SampleAdmins
{
    /**
     * Each sample admin: their sign-in address, the short name the form takes for it on a developer's
     * machine, their sample password, and the path of a read that their role gives and that needs the
     * role's powers live.
     *
     * @return array<string, array{string, string, string, string}>
     */
    public static function sampleAdmins(): array
    {
        return [
            'the sample admin' => [SampleAdmin::ADDRESS, SampleAdmin::SHORT_NAME, SampleAdmin::PASSWORD, '/api/v1/roles'],
            'the second sample sign-in' => [SampleAdmin::MEMBERSHIP_ADDRESS, SampleAdmin::MEMBERSHIP_SHORT_NAME, SampleAdmin::MEMBERSHIP_PASSWORD, '/api/v1/people'],
        ];
    }

    /**
     * The sample admin who signs in with a sample address, as the sample data makes them, with their
     * sample password: the second sample sign-in on a plan made for the call.
     *
     * @param  string  $address  One of the sample addresses {@see sampleAdmins()} gives.
     */
    protected function sampleAdminAt(string $address): Person
    {
        $fixture = $this->app->make(SampleAdminFixture::class);

        return $address === SampleAdmin::MEMBERSHIP_ADDRESS
            ? $fixture->sampleMembership($this->app->make(MembershipFixture::class)->plan())
            : $fixture->sampleAdmin();
    }
}
