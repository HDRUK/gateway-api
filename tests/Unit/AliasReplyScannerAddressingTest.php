<?php

namespace Tests\Unit;

use Tests\TestCase;
use App\Services\EmailManager;
use App\Http\Traits\EnquiriesTrait;
use App\Services\AliasReplyScannerService;

/**
 * Enquiry thread emails must come from ONE stable address so that recipients
 * (e.g. a team's shared mailbox) can safe-sender it, with the per-thread
 * alias carried in Reply-To so that replies still reach the scanner.
 */
class AliasReplyScannerAddressingTest extends TestCase
{
    private array $sent = [];

    public function setUp(): void
    {
        parent::setUp();

        config([
            'mail.from.address' => 'noreply@example.com',
            'mail.mailers.ars.imap.username' => 'reply@example.com',
            'mail.mailers.ars.from_address' => 'enquiries@example.com',
        ]);

        $this->sent = [];
        $this->mock(EmailManager::class, function ($mock) {
            $mock->shouldReceive('send')->andReturnUsing(function (...$args) {
                $this->sent[] = $args;
                return true;
            });
        });
    }

    public function test_relayed_reply_is_sent_from_fixed_address_with_alias_as_reply_to(): void
    {
        app(AliasReplyScannerService::class)->sendEmail(
            'dar.notifymessage',
            $this->threadDetail(),
            [$this->recipient()],
            1,
            'A reply',
        );

        $this->assertCount(1, $this->sent);
        [, , , $from, $replyTo] = array_pad($this->sent[0], 5, null);
        $this->assertSame('enquiries@example.com', $from);
        $this->assertSame('reply+abc12345@example.com', $replyTo);
    }

    public function test_new_enquiry_is_sent_from_fixed_address_with_alias_as_reply_to(): void
    {
        $sender = new class () {
            use EnquiriesTrait;
        };

        $sender->sendEmail('feasibilityenquiry', $this->threadDetail(), [$this->recipient()], ['id' => 1]);

        $this->assertCount(1, $this->sent);
        [, , , $from, $replyTo] = array_pad($this->sent[0], 5, null);
        $this->assertSame('enquiries@example.com', $from);
        $this->assertSame('reply+abc12345@example.com', $replyTo);
    }

    public function test_from_address_falls_back_to_global_from_when_ars_from_is_unset(): void
    {
        config(['mail.mailers.ars.from_address' => null]);

        app(AliasReplyScannerService::class)->sendEmail(
            'dar.notifymessage',
            $this->threadDetail(),
            [$this->recipient()],
            1,
            'A reply',
        );

        [, , , $from, $replyTo] = array_pad($this->sent[0], 5, null);
        $this->assertSame('noreply@example.com', $from);
        $this->assertSame('reply+abc12345@example.com', $replyTo);
    }

    private function threadDetail(): array
    {
        return [
            'thread' => [
                'user_id' => 1,
                'user_preferred_email' => 'primary',
                'team_ids' => [1],
                'project_title' => 'Example project',
                'unique_key' => 'abc12345',
                'is_feasibility_enquiry' => false,
                'is_general_enquiry' => true,
                'is_dar_dialogue' => false,
                'datasets' => [],
                'dataCustodians' => [],
            ],
            'message' => [
                'from' => 'researcher@example.com',
                'message_body' => [
                    '[[USER_FIRST_NAME]]' => 'Jane',
                    '[[USER_LAST_NAME]]' => 'Doe',
                    '[[USER_ORGANISATION]]' => 'Example Org',
                    '[[PROJECT_TITLE]]' => 'Example project',
                    '[[CURRENT_YEAR]]' => '2026',
                    '[[SENDER_NAME]]' => 'researcher@example.com',
                    '[[CONTACT_NUMBER]]' => '+44 7700 900000',
                    '[[QUERY]]' => 'Is this dataset available?',
                ],
            ],
        ];
    }

    private function recipient(): array
    {
        return [
            'user' => [
                'id' => 2,
                'name' => 'Team Inbox',
                'firstname' => '',
                'lastname' => '',
                'email' => 'team-inbox@example.com',
                'secondary_email' => '',
                'preferred_email' => 'primary',
            ],
            'team' => ['name' => 'Example Team'],
        ];
    }
}
