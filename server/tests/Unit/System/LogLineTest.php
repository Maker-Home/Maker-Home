<?php

declare(strict_types=1);

namespace Tests\Unit\System;

use App\Enums\LogContextKey;
use App\Enums\System\LogLevel;
use App\Support\System\LogLine;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\TestCase;

/**
 * A stored line is made from a log record with the Context's facts (docs/design.md LOG-2, LOG-3): its
 * request id, the person acting, its named context made plain, and a failure as its description alone.
 */
final class LogLineTest extends TestCase
{
    public function test_the_request_and_the_person_come_from_the_contexts_facts(): void
    {
        $line = LogLine::fromRecord($this->record(Level::Notice, ['membershipId' => 'Kq7mZx2NvR9tLb4WpY8sHd'], [
            LogContextKey::RequestId->value => 'R3questId0000000000001',
            LogContextKey::Actor->value => 'person:P3rsonActing000000000a',
            LogContextKey::ConnectionAddress->value => '203.0.113.9',
        ]));

        $this->assertSame(LogLevel::Info, $line->level);
        $this->assertSame('R3questId0000000000001', $line->requestId);
        $this->assertSame('P3rsonActing000000000a', $line->personId);
        $this->assertSame(['actor' => 'person:P3rsonActing000000000a', 'connectionAddress' => '203.0.113.9', 'membershipId' => 'Kq7mZx2NvR9tLb4WpY8sHd'], $line->context);
    }

    public function test_a_key_acting_names_no_person_and_a_request_id_that_is_not_one_is_dropped(): void
    {
        $line = LogLine::fromRecord($this->record(Level::Info, [], [
            LogContextKey::RequestId->value => 'not an id',
            LogContextKey::Actor->value => 'integrationKey:K3yActing0000000000000a',
        ]));

        $this->assertNull($line->requestId);
        $this->assertNull($line->personId);
    }

    public function test_a_failure_is_its_class_and_description_and_other_objects_their_class(): void
    {
        $when = new \DateTimeImmutable('now', new \DateTimeZone('+02:00'));
        $line = LogLine::fromRecord($this->record(Level::Error, [
            'failure' => new \RuntimeException('The provider timed out.'),
            'when' => $when,
            'level' => LogLevel::Warning,
            'object' => new \stdClass,
            'deep' => ['a' => ['b' => ['c' => ['d' => ['e' => 'too deep']]]]],
        ]));

        $failure = $line->context['failure'];
        $this->assertIsArray($failure);
        $this->assertSame(\RuntimeException::class, $failure['failure']);
        $this->assertSame('The provider timed out.', $failure['message']);
        $this->assertSame([], $failure['previous']);
        $this->assertSame($when->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z'), $line->context['when']);
        $this->assertSame('warning', $line->context['level']);
        $this->assertSame('(stdClass)', $line->context['object']);
        $this->assertSame(['a' => ['b' => ['c' => ['d' => '(nested too deep)']]]], $line->context['deep']);
    }

    public function test_a_failure_keeps_where_it_was_thrown_its_frames_without_arguments_and_the_failures_before_it(): void
    {
        $cause = new \LogicException('The cause.');
        $thrown = __LINE__ + 1;
        $failure = self::thrownWith('argument-value-kept-out', $cause);

        $line = LogLine::fromRecord($this->record(Level::Error, ['exception' => $failure]));

        $kept = $line->context['exception'];
        $this->assertIsArray($kept);
        $this->assertSame(__FILE__.':'.$failure->getLine(), $kept['at']);
        $this->assertIsArray($kept['trace']);
        $this->assertNotEmpty($kept['trace']);
        $this->assertStringContainsString(__FILE__.':'.$thrown.' '.self::class.'::thrownWith', (string) $kept['trace'][0]);
        $this->assertStringNotContainsString('argument-value-kept-out', (string) json_encode($kept, JSON_THROW_ON_ERROR));
        $this->assertSame([['failure' => \LogicException::class, 'message' => 'The cause.', 'at' => $cause->getFile().':'.$cause->getLine()]], $kept['previous']);
    }

    public function test_control_characters_but_tab_and_newline_are_taken_out_of_text(): void
    {
        $record = new LogRecord(new \DateTimeImmutable('now'), 'testing', Level::Error, "Quoted input \0 here\x07\r", ['given' => "a\tb\nc\0d\x1b"]);

        $line = LogLine::fromRecord($record);

        $this->assertSame('Quoted input  here', $line->message);
        $this->assertSame("a\tb\ncd", $line->context['given']);
    }

    /**
     * A failure made in a function of its own, so its first frame is known.
     *
     * @param  string  $argument  A value the frames must not keep.
     * @param  \Throwable  $previous  The failure before it.
     */
    private static function thrownWith(string $argument, \Throwable $previous): \RuntimeException
    {
        return new \RuntimeException('Failed with '.strlen($argument).' characters.', 0, $previous);
    }

    /**
     * A record as the logger hands it to a destination.
     *
     * @param  Level  $level  Its level.
     * @param  array<string, mixed>  $context  The call's own context.
     * @param  array<string, mixed>  $extra  The Context's facts.
     */
    private function record(Level $level, array $context, array $extra = []): LogRecord
    {
        return new LogRecord(new \DateTimeImmutable('now'), 'testing', $level, 'A line', $context, $extra);
    }
}
