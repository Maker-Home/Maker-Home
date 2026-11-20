<?php

declare(strict_types=1);

namespace App\Services\InstructorPay;

use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Asks the database whether the pay arrangements' tables are there yet (docs/design.md INS-3), and keeps
 * the answer once it is yes: a migration is never taken back, so the tables stay. The three are made by
 * one migration, so the last of them made answers for all. Until it has run, a course and a class are
 * read as before, with no arrangement set and equal shares, so a server whose code is newer than its
 * database still answers them. The two tables of what a class keeps when its attendance is submitted are
 * asked about apart, as a later migration makes them: until it has run, a submission keeps nothing and a
 * class submitted is read as one submitted before it. The two tables of what each instructor earned are
 * asked about apart too, as a third migration makes them: until it has run, attendance is submitted and
 * nothing is worked out, and nothing is worked out again. The three tables of the payments to instructors
 * are asked about apart too, as a fourth migration makes them: until it has run, nothing is paid, and no
 * payment is recorded or voided. The table of the instructors' questions on their lines is asked about
 * apart too, as a fifth migration makes it: until it has run, no line is questioned, a question is refused
 * as unavailable, and an answer finds none to answer.
 */
final class PayArrangementTables
{
    /** Whether the tables were found. */
    private bool $found = false;

    /** Whether the tables of what a class keeps at its submission were found. */
    private bool $keptFound = false;

    /** Whether the tables of what each instructor earned were found. */
    private bool $earningsFound = false;

    /** Whether the tables of the payments to instructors were found. */
    private bool $paymentsFound = false;

    /** Whether the table of the questions on lines of earnings was found. */
    private bool $questionsFound = false;

    /**
     * @param  ConnectionResolverInterface  $connections  The database asked. Its default connection is asked at each call.
     */
    public function __construct(private readonly ConnectionResolverInterface $connections) {}

    /**
     * Whether the tables are there, asked until they are found.
     *
     * @throws \LogicException When the connection is not one of Laravel's.
     */
    public function areThere(): bool
    {
        if (! $this->found) {
            if (! $this->connections->connection() instanceof Connection) {
                throw new \LogicException('The tables are asked about through one of Laravel\'s connections.');
            }
            $this->found = $this->connections->connection()->getSchemaBuilder()->hasTable('event_pay_shares');
        }

        return $this->found;
    }

    /**
     * Whether the tables of what a class keeps when its attendance is submitted are there, asked until they
     * are found. The two are made by one migration, so the last of them made answers for both.
     *
     * @throws \LogicException When the connection is not one of Laravel's.
     */
    public function keptAreThere(): bool
    {
        if (! $this->keptFound) {
            if (! $this->connections->connection() instanceof Connection) {
                throw new \LogicException('The tables are asked about through one of Laravel\'s connections.');
            }
            $this->keptFound = $this->connections->connection()->getSchemaBuilder()->hasTable('event_submitted_pay_shares');
        }

        return $this->keptFound;
    }

    /**
     * Whether the tables of what each instructor earned, and of the approvals, are there, asked until they
     * are found. The two are made by one migration, so the last of them made answers for both.
     *
     * @throws \LogicException When the connection is not one of Laravel's.
     */
    public function earningsAreThere(): bool
    {
        if (! $this->earningsFound) {
            if (! $this->connections->connection() instanceof Connection) {
                throw new \LogicException('The tables are asked about through one of Laravel\'s connections.');
            }
            $this->earningsFound = $this->connections->connection()->getSchemaBuilder()->hasTable('instructor_earning_approvals');
        }

        return $this->earningsFound;
    }

    /**
     * Whether the tables of the payments to instructors, their lines and their voids are there, asked until
     * they are found. The three are made by one migration, so the last of them made answers for all.
     *
     * @throws \LogicException When the connection is not one of Laravel's.
     */
    public function paymentsAreThere(): bool
    {
        if (! $this->paymentsFound) {
            if (! $this->connections->connection() instanceof Connection) {
                throw new \LogicException('The tables are asked about through one of Laravel\'s connections.');
            }
            $this->paymentsFound = $this->connections->connection()->getSchemaBuilder()->hasTable('instructor_payment_voids');
        }

        return $this->paymentsFound;
    }

    /**
     * Whether the table of the instructors' questions on their lines of earnings is there, asked until it
     * is found.
     *
     * @throws \LogicException When the connection is not one of Laravel's.
     */
    public function questionsAreThere(): bool
    {
        if (! $this->questionsFound) {
            if (! $this->connections->connection() instanceof Connection) {
                throw new \LogicException('The tables are asked about through one of Laravel\'s connections.');
            }
            $this->questionsFound = $this->connections->connection()->getSchemaBuilder()->hasTable('instructor_earning_questions');
        }

        return $this->questionsFound;
    }
}
