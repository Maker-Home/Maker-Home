<?php

declare(strict_types=1);

namespace App\Console\Front;

/**
 * How long each test of the server's integration suite took when it last ran, from the JUnit logs its runs
 * write (docs/codingStandards.md, How tests are run). The record is itself a JUnit log: one suite of
 * `<testcase>` entries, each with its name, its class and its time. A later run's logs are laid over it, so
 * a test keeps the time of the last run that ran it, and a test no run has run since keeps its old one.
 */
final readonly class TestTimings
{
    /**
     * @param  array<string, array{class: string, name: string, time: float}>  $cases  Each test case by its class
     *                                                                                 and name, the data set
     *                                                                                 included.
     */
    private function __construct(private array $cases) {}

    /**
     * No timings at all.
     */
    public static function none(): self
    {
        return new self([]);
    }

    /**
     * The test cases a JUnit log holds, at any depth of its suites; none where the text is not a JUnit log.
     *
     * @param  string  $junit  The log's text.
     */
    public static function fromJunit(string $junit): self
    {
        $document = new \DOMDocument;
        if (trim($junit) === '' || ! @$document->loadXML($junit, LIBXML_NONET)) {
            return self::none();
        }
        $cases = [];
        foreach ($document->getElementsByTagName('testcase') as $case) {
            $class = $case->getAttribute('class');
            $name = $case->getAttribute('name');
            if ($class === '' || $name === '') {
                continue;
            }
            $cases[$class.'::'.$name] = ['class' => $class, 'name' => $name, 'time' => max(0.0, (float) $case->getAttribute('time'))];
        }

        return new self($cases);
    }

    /**
     * These timings with another's laid over them: a test both hold takes the other's time.
     *
     * @param  self  $later  The timings of a later run.
     */
    public function merge(self $later): self
    {
        return new self([...$this->cases, ...$later->cases]);
    }

    /**
     * Whether no test has a time.
     */
    public function isEmpty(): bool
    {
        return $this->cases === [];
    }

    /**
     * The seconds of each test method, `Class::method`, its data sets added together.
     *
     * @return array<string, float>
     */
    public function byMethod(): array
    {
        $seconds = [];
        foreach ($this->cases as $case) {
            $method = $case['class'].'::'.explode(' with data set ', $case['name'], 2)[0];
            $seconds[$method] = ($seconds[$method] ?? 0.0) + $case['time'];
        }

        return $seconds;
    }

    /**
     * The timings as a JUnit log, one suite of every test case, in order by class and name.
     */
    public function toJunit(): string
    {
        $cases = $this->cases;
        ksort($cases);
        $document = new \DOMDocument('1.0', 'UTF-8');
        $document->formatOutput = true;
        $suites = $document->createElement('testsuites');
        $document->appendChild($suites);
        $suite = $document->createElement('testsuite');
        $suites->appendChild($suite);
        $suite->setAttribute('name', 'Feature');
        $suite->setAttribute('tests', (string) count($cases));
        $suite->setAttribute('time', sprintf('%.6F', array_sum(array_column($cases, 'time'))));
        foreach ($cases as $case) {
            $element = $document->createElement('testcase');
            $suite->appendChild($element);
            $element->setAttribute('name', $case['name']);
            $element->setAttribute('class', $case['class']);
            $element->setAttribute('classname', str_replace('\\', '.', $case['class']));
            $element->setAttribute('time', sprintf('%.6F', $case['time']));
        }

        return (string) $document->saveXML();
    }
}
