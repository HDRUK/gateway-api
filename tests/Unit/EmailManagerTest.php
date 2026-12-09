<?php

namespace Tests\Unit;

use App\Jobs\SendEmailJob;
use App\Mail\Email;
use App\Models\EmailTemplate;
use App\Services\EmailManager;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class EmailManagerTest extends TestCase
{
    private function to(): array
    {
        return [
            'to' => [
                'email' => 'user@example.com',
                'name' => 'Jane Doe',
            ],
        ];
    }

    public function test_send_dispatches_job_when_template_is_enabled(): void
    {
        $template = EmailTemplate::where('identifier', '=', 'example_template')->first();
        $this->assertNotNull($template, 'Expected seeded example_template to exist');
        $this->assertTrue($template->enabled);

        $sent = app(EmailManager::class)->send('example_template', $this->to(), []);

        $this->assertTrue($sent);
        Queue::assertPushed(SendEmailJob::class, 1);
    }

    public function test_send_passes_from_and_reply_to_through_to_the_mailable(): void
    {
        $sent = app(EmailManager::class)->send(
            'example_template',
            $this->to(),
            [],
            'enquiries@example.com',
            'reply+abc12345@example.com',
        );

        $this->assertTrue($sent);

        $job = null;
        Queue::assertPushed(SendEmailJob::class, function (SendEmailJob $pushed) use (&$job) {
            $job = $pushed;
            return true;
        });

        Mail::fake();
        $job->handle();

        Mail::assertSent(Email::class, function (Email $mail) {
            return $mail->hasFrom('enquiries@example.com')
                && $mail->hasReplyTo('reply+abc12345@example.com');
        });
    }

    public function test_mailable_without_reply_to_is_unchanged(): void
    {
        $template = EmailTemplate::where('identifier', '=', 'example_template')->first();

        $mail = new Email($template, []);

        $this->assertTrue($mail->hasFrom(config('mail.from.address')));
        $this->assertEmpty($mail->envelope()->replyTo);
        $this->assertArrayNotHasKey('X-Auto-Response-Suppress', $mail->headers()->text);
    }

    public function test_mailable_with_reply_to_asks_recipients_not_to_auto_respond(): void
    {
        $template = EmailTemplate::where('identifier', '=', 'example_template')->first();

        $mail = new Email($template, [], 'enquiries@example.com', 'reply+abc12345@example.com');

        $this->assertSame('All', $mail->headers()->text['X-Auto-Response-Suppress'] ?? null);
    }

    public function test_send_returns_false_and_logs_when_template_is_disabled(): void
    {
        Log::spy();

        EmailTemplate::create([
            'identifier' => 'test.email_manager.disabled',
            'enabled' => false,
            'subject' => 'Disabled template',
            'body' => '<p>Disabled</p>',
        ]);

        $sent = app(EmailManager::class)->send('test.email_manager.disabled', $this->to(), []);

        $this->assertFalse($sent);
        Queue::assertNothingPushed();
        Log::shouldHaveReceived('warning')
            ->once()
            ->withArgs(fn ($message) => str_contains($message, 'disabled'));
    }

    public function test_send_returns_false_and_logs_when_template_is_missing(): void
    {
        Log::spy();

        $sent = app(EmailManager::class)->send('test.email_manager.does_not_exist', $this->to(), []);

        $this->assertFalse($sent);
        Queue::assertNothingPushed();
        Log::shouldHaveReceived('warning')
            ->once()
            ->withArgs(fn ($message) => str_contains($message, 'not found'));
    }
}
