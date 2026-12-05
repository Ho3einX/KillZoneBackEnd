<?php

declare(strict_types=1);

namespace App\Services\Mail;

/** In-memory mailer for tests and local development. Never use in production. */
final class ArrayMailer implements MailerInterface
{
    public static array $sent = [];
    public static bool $fail = false;

    public function send(string $to, string $subject, string $body): void
    {
        if (self::$fail) {
            throw new MailException('simulated failure');
        }
        self::$sent[] = ['to' => $to, 'subject' => $subject, 'body' => $body];
    }

    public static function reset(): void
    {
        self::$sent = [];
        self::$fail = false;
    }

    public static function last(?string $to = null): ?array
    {
        for ($i = count(self::$sent) - 1; $i >= 0; $i--) {
            if ($to === null || self::$sent[$i]['to'] === $to) {
                return self::$sent[$i];
            }
        }
        return null;
    }
}
