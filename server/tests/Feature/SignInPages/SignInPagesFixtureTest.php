<?php

declare(strict_types=1);

namespace Tests\Feature\SignInPages;

use App\Services\SignInPages\Passwords;
use Database\Fixtures\SignInPagesFixture;

/**
 * The sign-in pages' fixture, which the browser stage's specs build with (docs/codingStandards.md,
 * Tests): a person it makes signs in with the password given, a person made without one has none, and
 * a link it makes opens the page of its kind and works once; another kind is refused.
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
        $fixture->link($withoutPassword['address'], 'freshProof');
    }
}
