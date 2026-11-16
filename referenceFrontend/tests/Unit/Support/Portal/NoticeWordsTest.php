<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Portal;

use App\ApiClient\Channel;
use App\Support\Portal\NoticeWords;
use PHPUnit\Framework\TestCase;

final class NoticeWordsTest extends TestCase
{
    public function test_a_notice_is_named_in_words_from_its_key(): void
    {
        $this->assertSame('Security: password changed', NoticeWords::name('security.passwordChanged'));
        $this->assertSame('Waitlist place offered', NoticeWords::name('waitlistPlaceOffered'));
    }

    public function test_the_channels_chosen_read_in_the_order_they_are_tried(): void
    {
        $this->assertSame('Off', NoticeWords::chosen([]));
        $this->assertSame('Email', NoticeWords::chosen([Channel::Email]));
        $this->assertSame('Email, then text message, then chat channel', NoticeWords::chosen([Channel::Email, Channel::Text, Channel::ChatChannel]));
        $this->assertSame('Carrier pigeon', NoticeWords::chosen(['carrierPigeon']), 'A channel this frontend does not know reads from its value.');
    }

    public function test_the_sentence_that_says_a_choice_was_saved(): void
    {
        $this->assertSame('Events: reminder now goes by email, then chat direct message.', NoticeWords::saved('events.reminder', [Channel::Email, Channel::ChatDirectMessage]));
        $this->assertSame('Events: reminder is now off.', NoticeWords::saved('events.reminder', []));
    }

    public function test_a_channels_value_is_its_value_in_the_catalogue(): void
    {
        $this->assertSame('chatDirectMessage', NoticeWords::value(Channel::ChatDirectMessage));
        $this->assertSame('carrierPigeon', NoticeWords::value('carrierPigeon'));
    }
}
