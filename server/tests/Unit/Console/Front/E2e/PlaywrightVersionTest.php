<?php

declare(strict_types=1);

namespace Tests\Unit\Console\Front\E2e;

use PHPUnit\Framework\TestCase;

/**
 * The Playwright package is the release of the image the compose file pins, and the browser tests hold the two
 * packages and nothing else.
 */
final class PlaywrightVersionTest extends TestCase
{
    public function test_the_playwright_package_is_the_release_of_the_image_the_compose_file_pins(): void
    {
        $repository = dirname(__DIR__, 6);
        $compose = (string) file_get_contents($repository.'/compose.yml');
        if (preg_match('#image: mcr\.microsoft\.com/playwright:v(\d+\.\d+\.\d+)-#', $compose, $image) !== 1) {
            $this->fail('compose.yml pins no Playwright image.');
        }

        /** @var array{dependencies: array<string, string>} $package */
        $package = json_decode((string) file_get_contents($repository.'/tests/e2e/package.json'), true, flags: JSON_THROW_ON_ERROR);
        /** @var array{packages: array<string, array{version: string}>} $lock */
        $lock = json_decode((string) file_get_contents($repository.'/tests/e2e/package-lock.json'), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame($image[1], $package['dependencies']['@playwright/test']);
        $this->assertSame($image[1], $lock['packages']['node_modules/@playwright/test']['version']);
        $this->assertSame($image[1], $lock['packages']['node_modules/playwright-core']['version']);
    }

    public function test_the_browser_tests_hold_the_two_packages_and_nothing_else(): void
    {
        /** @var array<string, mixed> $package */
        $package = json_decode((string) file_get_contents(dirname(__DIR__, 6).'/tests/e2e/package.json'), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(['@axe-core/playwright', '@playwright/test'], array_keys((array) $package['dependencies']));
        $this->assertArrayNotHasKey('devDependencies', $package);
    }
}
