<?php

namespace Tests\Unit;

use Mockery;
use Tests\TestCase;
use Webklex\PHPIMAP\Header;
use Webklex\PHPIMAP\Message;
use App\Services\AliasReplyScannerService;
use Webklex\PHPIMAP\Support\MessageCollection;

/**
 * The scanner relays every reply it reads to everyone on the thread. Anything
 * machine-generated (out-of-office, helpdesk acknowledgements, bulk mail) must
 * be dropped, or a team's helpdesk alias and the scanner reply to each other
 * in a loop.
 */
class AliasReplyScannerFilteringTest extends TestCase
{
    public function test_genuine_reply_is_kept(): void
    {
        $this->assertTrue($this->isKept("From: researcher@example.com\r\n", 'Re: Feasibility enquiry'));
    }

    public function test_genuine_outlook_reply_with_auto_response_suppress_is_kept(): void
    {
        // Outlook/Exchange add this to ordinary user-sent mail; it is not a sign of automation.
        $this->assertTrue($this->isKept("X-Auto-Response-Suppress: All\r\n", 'Re: Feasibility enquiry'));
    }

    public function test_auto_submitted_message_is_dropped(): void
    {
        $this->assertFalse($this->isKept("Auto-Submitted: auto-replied\r\n", 'Re: Feasibility enquiry'));
    }

    public function test_out_of_office_subject_is_dropped(): void
    {
        $this->assertFalse($this->isKept('', 'Automatic reply: Feasibility enquiry'));
    }

    public function test_precedence_bulk_is_dropped(): void
    {
        $this->assertFalse($this->isKept("Precedence: bulk\r\n", 'Your request has been received'));
    }

    public function test_precedence_junk_is_dropped(): void
    {
        $this->assertFalse($this->isKept("Precedence: junk\r\n", 'Your request has been received'));
    }

    public function test_precedence_auto_reply_is_dropped(): void
    {
        $this->assertFalse($this->isKept("Precedence: auto_reply\r\n", 'Ticket #123 created'));
    }

    private function isKept(string $rawHeaders, string $subject): bool
    {
        $message = Mockery::mock(Message::class);
        $header = Mockery::mock(Header::class);
        $header->raw = $rawHeaders;
        $message->shouldReceive('getHeader')->andReturn($header);
        $message->shouldReceive('getSubject')->andReturn($subject);

        $folder = Mockery::mock();
        $folder->shouldReceive('messages->all->get')->andReturn(new MessageCollection([$message]));

        $client = Mockery::mock();
        $client->shouldReceive('getFolder')->andReturn($folder);

        $service = Mockery::mock(AliasReplyScannerService::class)->makePartial();
        $service->shouldReceive('getImapClient')->andReturn($client);

        return $service->getNewMessages()->count() === 1;
    }
}
