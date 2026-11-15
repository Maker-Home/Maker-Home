<?php

declare(strict_types=1);

namespace App\Support\Events;

use App\Support\EventGround\CourseFacts;
use App\Support\EventGround\WhoCanCome;

/**
 * What an event is and who can come, as it is read at this moment (docs/design.md EVT-1, R570, P6): its
 * title, its text, its categories, who can come and whether the waiver is asked. A general event's are its
 * own; a class's are its course's, and nothing of them is kept on the class.
 */
final readonly class EventRuleSet
{
    /**
     * @param  string  $title  What it is called: a class's course's name.
     * @param  string  $description  Plain text.
     * @param  list<int>  $categoryKeys  The row keys of its categories, in the order they were named.
     * @param  WhoCanCome  $whoCanCome  Who can come.
     * @param  bool  $waiverAsked  Whether it asks the liability waiver.
     * @param  ?CourseFacts  $course  A class's course; null for a general event.
     */
    public function __construct(
        public string $title,
        public string $description,
        public array $categoryKeys,
        public WhoCanCome $whoCanCome,
        public bool $waiverAsked,
        public ?CourseFacts $course,
    ) {}
}
