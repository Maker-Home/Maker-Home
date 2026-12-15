<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

/**
 * Which class each person of the sample set took, and which they missed, chosen from the events the
 * load plans that are over by the real now and neither canceled nor a draft: a person with no membership
 * takes a class open to everyone that charges a nonmember, a member a class that charges a member, each
 * after they joined; a young person takes their guardian's class; a member who missed classes missed free
 * classes for members, as many as the roster gives them. Nothing is written.
 */
final readonly class SampleSessions
{
    /** How long before a class its seat is invoiced. */
    private const string INVOICED_AHEAD = '-3 days';

    /**
     * Choose the classes, and fill the load's missed classes.
     *
     * @param  SampleContext  $context  The load.
     * @return array<int, string> The class each person took, by roster number: `row:step`.
     */
    public function assign(SampleContext $context): array
    {
        $forEveryone = [];
        $forMembers = [];
        $free = [];
        foreach ($context->planned as $row => $sessions) {
            $details = SampleSetWords::SESSIONS[$row];
            $program = is_string($details['program'] ?? null) ? SampleSetWords::PROGRAMS[$details['program']] : null;
            if ($program === null) {
                continue;
            }
            foreach ($sessions as $session) {
                $state = SessionPlan::stateOf($details, $session->step);
                if ($session->end() >= $context->now || ($state !== null && in_array($state[0], ['canceled', 'draft'], true)) || self::invoicedAt($context, $row.':'.$session->step) < $context->walkStart) {
                    continue;
                }
                $key = $row.':'.$session->step;
                $audience = $details['audience'] ?? 'everyone';
                if ($audience === 'everyone' && is_int($program[3]) && $program[3] > 0) {
                    $forEveryone[$key] = $session->start();
                }
                if ($program[2] > 0) {
                    $forMembers[$key] = $session->start();
                } elseif ($audience === 'members') {
                    $free[$key] = $session->start();
                }
            }
        }
        foreach ([&$forEveryone, &$forMembers, &$free] as &$list) {
            asort($list);
        }
        unset($list);
        $classes = [];
        $nonmember = 0;
        $member = 0;
        foreach (SampleRoster::of($context->size) as $sample) {
            if (! isset($context->newPeople[$sample->number])) {
                continue;
            }
            if ($sample->guardian !== null && isset($classes[$sample->guardian])) {
                $classes[$sample->number] = $classes[$sample->guardian];

                continue;
            }
            $joined = $context->at($sample->joins);
            if ($sample->takesSession && ! $sample->isCovered() && $forEveryone !== []) {
                $keys = array_keys($forEveryone);
                $classes[$sample->number] = $keys[$nonmember++ % count($keys)];
            } elseif ($sample->takesSession) {
                $after = array_keys(array_filter($forMembers, static fn (\DateTimeImmutable $start): bool => $start->modify(self::INVOICED_AHEAD) > $joined));
                if ($after !== []) {
                    $classes[$sample->number] = $after[$member++ % count($after)];
                }
            }
            if ($sample->noShows > 0) {
                $after = array_keys(array_filter($free, static fn (\DateTimeImmutable $start): bool => $start > $joined));
                $context->noShows[$sample->number] = array_slice($after, 0, $sample->noShows);
            }
        }

        return $classes;
    }

    /**
     * When the seat of a class is invoiced: three days before it starts.
     *
     * @param  SampleContext  $context  The load.
     * @param  string  $key  The class: `row:step`.
     *
     * @throws \LogicException When the load plans no such session.
     */
    public static function invoicedAt(SampleContext $context, string $key): \DateTimeImmutable
    {
        [$row, $step] = explode(':', $key);
        foreach ($context->planned[$row] ?? [] as $session) {
            if ($session->step === (int) $step) {
                return $session->start()->modify(self::INVOICED_AHEAD);
            }
        }
        throw new \LogicException("The load plans no sample event {$key}.");
    }
}
