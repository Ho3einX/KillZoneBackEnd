<?php

declare(strict_types=1);

namespace App\Services\Mail;

use App\Core\Logger;

/** Development mailer: records that a mail was sent, never its body (bodies contain secrets). */
final class LogMailer implements MailerInterface
{
    public function __construct(private readonly Logger $logger)
    {
    }

    public function send(string $to, string $subject, string $body): void
    {
        $this->logger->info('mail.sent (log driver, body suppressed)', ['to_domain' => explode('@', $to)[1] ?? '', 'subject' => $subject]);
    }
}
