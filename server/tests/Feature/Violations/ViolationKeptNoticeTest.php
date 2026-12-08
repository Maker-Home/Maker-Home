<?php

declare(strict_types=1);

namespace Tests\Feature\Violations;

use App\Jobs\Violations\SendViolationNotice;
use App\Models\Notifications\Message;
use App\Models\Violations\Violation;
use App\Models\Violations\ViolationType;
use App\Services\Violations\ViolationNotices;
use App\Services\Violations\Violations;
use App\Services\Violations\ViolationTypes;
use App\Support\ActedBy;
use App\Support\Violations\ViolationPlace;
use App\Support\Violations\ViolationText;
use App\Support\Violations\ViolationTypeFields;
use Carbon\CarbonImmutable;
use Tests\Feature\Broadcasts\BroadcastsTestCase;
use Tests\Support\FakeActorContext;
use Tests\Support\TableText;

/**
 * The copy of a violation's notice kept to the person (docs/design.md VIO-6, VIO-7, MSG-8): the message that
 * went carries the type and the words for the person, and the kept subject and text hold neither, so a role that
 * reads messages and not violations learns nothing of the violation.
 */
final class ViolationKeptNoticeTest extends BroadcastsTestCase
{
    public function test_the_kept_message_holds_neither_the_type_nor_the_words(): void
    {
        [$person, $address] = $this->knownMember();
        $marker = bin2hex(random_bytes(6));
        $type = $this->actors->actingAs(FakeActorContext::person(), fn (): mixed => $this->app->make(ViolationTypes::class)->create('Harassment '.$marker, 3, 365, new ViolationTypeFields));
        $this->assertInstanceOf(ViolationType::class, $type);
        $words = 'Please stop, '.$marker.'.';
        $violation = $this->actors->actingAs(FakeActorContext::person(), fn (): Violation => $this->app->make(Violations::class)->record($person, $type, CarbonImmutable::now()->subDay(), new ViolationText('Shouted at a member.', $words), new ViolationPlace, ActedBy::system()));

        $this->actors->actingAs(FakeActorContext::job('queuedJob:notifications'), function () use ($violation): bool {
            (new SendViolationNotice($violation->public_id, SendViolationNotice::RECORDED))->handle($this->app->make(ViolationNotices::class));

            return true;
        });

        $carried = $this->outbox->to($address);
        $this->assertCount(1, $carried);
        $this->assertStringContainsString($words, $carried[0]->text, 'The message that went carries the words for the person.');
        $kept = $this->stored(Message::class)->where('notification_key', ViolationNotices::RECORDED)->where('person_id', $person->id)->sole();
        $this->assertStringContainsString('[violationType]', (string) $kept->body, 'The kept text is where the type would be.');
        $this->assertFalse(TableText::anyHolds(['messages'], $marker), 'No kept message holds the type or the words.');
    }
}
