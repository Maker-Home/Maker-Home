<?php

declare(strict_types=1);

namespace Tests\Unit\Console\Front;

use App\Console\Front\RunConfiguration;
use PHPUnit\Framework\TestCase;

/**
 * A test run's configuration is the server's with one suite of its files and its paths led back.
 */
final class RunConfigurationTest extends TestCase
{
    public function test_a_runs_configuration_is_the_servers_with_one_suite_of_its_files_and_its_paths_led_back(): void
    {
        $server = (string) file_get_contents(dirname(__DIR__, 4).'/phpunit.xml');

        $written = RunConfiguration::write($server, ['tests/Feature/ATest.php', 'tests/Feature/Items/BTest.php'], '../../');

        $document = new \DOMDocument;
        $this->assertTrue($document->loadXML($written));
        $xpath = new \DOMXPath($document);
        $root = $document->documentElement;
        $this->assertNotNull($root);
        $this->assertSame('../../tests/bootstrap.php', $root->getAttribute('bootstrap'));
        $this->assertSame('true', $root->getAttribute('failOnWarning'));
        $this->assertSame(['Feature'], $this->texts($xpath, '//testsuites/testsuite/@name'));
        $this->assertSame(['../../tests/Feature/ATest.php', '../../tests/Feature/Items/BTest.php'], $this->texts($xpath, '//testsuites/testsuite/file'));
        $this->assertSame([], $this->texts($xpath, '//testsuites/testsuite/directory'));
        $this->assertSame(['../../app', '../../plugins'], $this->texts($xpath, '//source/include/directory'));
        $this->assertContains('slow', $this->texts($xpath, '//groups/exclude/group'));
        $this->assertSame(['array'], $this->texts($xpath, '//php/env[@name="MH_CACHE_STORE"]/@value'));
    }

    /**
     * The text of each node an expression finds.
     *
     * @return list<string>
     */
    private function texts(\DOMXPath $xpath, string $expression): array
    {
        $found = $xpath->query($expression);
        $texts = [];
        foreach ($found === false ? [] : $found as $node) {
            $texts[] = $node instanceof \DOMNode ? trim($node->textContent) : '';
        }

        return $texts;
    }
}
