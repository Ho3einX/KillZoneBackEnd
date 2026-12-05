<?php

declare(strict_types=1);

namespace App\Services\Mail;

interface MailerInterface
{
    /** @throws MailException when delivery fails */
    public function send(string $to, string $subject, string $body): void;
}
