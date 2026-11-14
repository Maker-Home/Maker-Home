<?php

declare(strict_types=1);

namespace Tests\Unit\IntegrationKeys;

use App\Support\IntegrationKeys\StatedClient;
use PHPUnit\Framework\TestCase;

/**
 * What a caller says of itself (docs/design.md INT-14, API-22): the first product of its `User-Agent`, a
 * name with a version or a name alone, of the characters a token may hold and no longer than its bounds;
 * anything else states nothing, and nothing is ever cut short.
 */
final class StatedClientTest extends TestCase
{
    public function test_a_name_with_a_version_is_read_and_what_follows_it_is_left(): void
    {
        $stated = StatedClient::of('makerhome-reader/1.4.0');
        $first = StatedClient::of("Sample-Program/2.0b (a comment) other/1\tmore");
        $tabbed = StatedClient::of("tabbed/3\tafter");

        $this->assertSame(['makerhome-reader', '1.4.0'], [$stated?->name, $stated?->version]);
        $this->assertSame(['Sample-Program', '2.0b'], [$first?->name, $first?->version]);
        $this->assertSame(['tabbed', '3'], [$tabbed?->name, $tabbed?->version]);
    }

    public function test_a_name_alone_is_read_with_no_version(): void
    {
        $alone = StatedClient::of('sampleProgram');
        $spaced = StatedClient::of('sampleProgram (comment)');

        $this->assertSame(['sampleProgram', null], [$alone?->name, $alone?->version]);
        $this->assertSame(['sampleProgram', null], [$spaced?->name, $spaced?->version]);
    }

    public function test_every_mark_a_token_may_hold_is_taken_in_both_parts(): void
    {
        $marks = "!#$%&'*+-.^_`|~";

        $stated = StatedClient::of('a'.$marks.'Z9/'.$marks.'0');

        $this->assertSame(['a'.$marks.'Z9', $marks.'0'], [$stated?->name, $stated?->version]);
    }

    public function test_the_longest_name_and_version_are_taken_whole(): void
    {
        $name = str_repeat('n', StatedClient::NAME_LENGTH);
        $version = str_repeat('9', StatedClient::VERSION_LENGTH);

        $stated = StatedClient::of($name.'/'.$version);

        $this->assertSame([$name, $version], [$stated?->name, $stated?->version]);
    }

    public function test_a_header_that_does_not_fit_states_nothing_and_is_never_cut_short(): void
    {
        foreach ([
            'missing' => null,
            'empty' => '',
            'a space first' => ' sample/1.0',
            'a name too long' => str_repeat('n', StatedClient::NAME_LENGTH + 1).'/1.0',
            'a name alone too long' => str_repeat('n', StatedClient::NAME_LENGTH + 1),
            'a version too long' => 'sample/'.str_repeat('9', StatedClient::VERSION_LENGTH + 1),
            'a slash with no version' => 'sample/',
            'a second slash' => 'sample/1.0/2',
            'a mark a token may not hold' => 'sam(ple/1.0',
            'a mark in the version' => 'sample/1,0',
            'a letter outside plain ones' => 'samplé/1.0',
            'a line break' => "sample/1.0\r\nX-Other: yes",
            'a comment first' => '(sample) other/1.0',
        ] as $case => $header) {
            $this->assertNull(StatedClient::of($header), $case);
        }
    }
}
