<?php

declare(strict_types=1);

namespace Tests\Feature\SignInPages;

use App\Contracts\People\SignInAddressRepository;
use App\Services\Permissions\RoleGrantReader;
use App\Services\SignInPages\Passwords;
use App\Services\SignInPages\SignInAddressUndos;
use Database\Fixtures\SignInPagesFixture;

/**
 * The sign-in pages' fixture, which the browser stage's specs build with (docs/codingStandards.md,
 * Tests): a person it makes signs in with the password given, a person made without one has none, and
 * a link it makes opens the page of its type and works once; another type is refused. A link handed back
 * where it lands on a frontend carries the same working secret at the frontend's path; a system admin it
 * makes without a second factor holds the role; a person whose own address it changed signs in with the
 * new one, and a further change of their own waits for the undo. A reauthentication's link is in the frontend
 * reauthentication's tests, beside the dialog that asks one.
 */
final class SignInPagesFixtureTest extends SignInPagesTestCase
{
    public function test_its_people_and_links_work_on_the_pages(): void
    {
        $fixture = $this->app->make(SignInPagesFixture::class);
        $withPassword = $fixture->withPassword(self::PASSWORD);
        $withoutPassword = $fixture->withoutPassword();

        $this->assertSame('/signIn/security', $this->pathOf($this->signInWithPassword($withPassword['address'])));
        $this->assertFalse($this->app->make(Passwords::class)->has($withoutPassword['person']));
        $this->cookie = null;
        $this->assertSame('/signIn/newPassword', $this->pathOf($this->browse('GET', $fixture->link($withoutPassword['address'], 'setUp'))));
        $this->assertSame('/signIn/emailedLink', $this->pathOf($this->browse('GET', $fixture->link($withoutPassword['address']))));
        $this->expectException(\InvalidArgumentException::class);
        $fixture->link($withoutPassword['address'], 'reauthentication');
    }

    public function test_a_link_handed_back_where_it_lands_on_a_frontend_carries_the_same_working_secret(): void
    {
        $fixture = $this->app->make(SignInPagesFixture::class);
        $person = $fixture->withoutPassword();

        $signIn = $fixture->link($person['address'], 'signIn', onFrontend: true);
        $reset = $fixture->link($person['address'], 'reset', onFrontend: true);

        $this->assertStringStartsWith('/sign-in/link?secret=', $signIn);
        $this->assertStringStartsWith('/sign-in/link?secret=', $reset);
        $this->assertSame('/signIn/emailedLink', $this->pathOf($this->browse('GET', str_replace('/sign-in/link?', '/signIn/links?', $signIn))));
        $this->assertSame('/signIn/newPassword', $this->pathOf($this->browse('GET', str_replace('/sign-in/link?', '/signIn/links?', $reset))));
    }

    public function test_a_system_admin_made_without_a_second_factor_holds_the_role_and_signs_in_with_the_password(): void
    {
        $made = $this->app->make(SignInPagesFixture::class)->systemAdminWithoutSecondFactor(self::PASSWORD);

        $this->assertContains($made['person']->getKey(), $this->app->make(RoleGrantReader::class)->lastingSystemAdmins());
        $this->assertTrue($this->app->make(Passwords::class)->has($made['person']));
        $this->assertNotSame('/signIn', $this->pathOf($this->signInWithPassword($made['address'])), 'The password is taken.');
    }

    public function test_a_person_whose_own_address_was_changed_signs_in_with_the_new_one_and_a_further_change_waits(): void
    {
        $made = $this->app->make(SignInPagesFixture::class)->withOwnAddressChanged(self::PASSWORD);

        $this->assertSame($made['address'], $this->app->make(SignInAddressRepository::class)->findForPerson($made['person'])?->value);
        $this->assertNotSame($made['earlierAddress'], $made['address']);
        $this->assertSame('undoPending', $this->app->make(SignInAddressUndos::class)->ownChangeRefusal($made['person'])?->code->value);
    }
}
