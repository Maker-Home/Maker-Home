<?php

declare(strict_types=1);

namespace Tests\Support\Closures;

use App\Jobs\Notifications\SendHookNotificationPage;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;
use Tests\Support\MailingLists\QueuedJobWithId;

/**
 * The pages of a notification the notifications part's listener pushed (docs/design.md NTF-1), read off the
 * queue and run as a worker runs them, for a test whose class has a person acting and makes ids.
 */
trait QueuedNotificationPages
{
    /**
     * Take each page of a notification pushed off the queue, in the order pushed.
     *
     * @return list<SendHookNotificationPage>
     */
    protected function pagesQueued(): array
    {
        $pages = [];
        foreach (DB::table('jobs')->where('payload', 'like', '%SendHookNotificationPage%')->orderBy('id')->get() as $row) {
            $command = json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR)['data']['command'] ?? '';
            $job = is_string($command) ? unserialize($command) : null;
            $this->assertInstanceOf(SendHookNotificationPage::class, $job);
            DB::table('jobs')->where('id', $row->id)->delete();
            $pages[] = $job;
        }

        return $pages;
    }

    /**
     * Run one page of a notification, as a worker would.
     *
     * @param  SendHookNotificationPage  $page  The page's job.
     */
    protected function sendPage(SendHookNotificationPage $page): void
    {
        $page->setJob(new QueuedJobWithId('job-'.bin2hex(random_bytes(8))));
        $this->actors->actingAs(FakeActorContext::job('queuedJob:sendHookNotificationPage'), function () use ($page): bool {
            $this->app->call([$page, 'handle']);

            return true;
        });
    }

    /**
     * Run each page of a notification pushed, as a worker would, and take it off the queue.
     *
     * @return int How many were run.
     */
    protected function sendPages(): int
    {
        $pages = $this->pagesQueued();
        foreach ($pages as $page) {
            $this->sendPage($page);
        }

        return count($pages);
    }
}
