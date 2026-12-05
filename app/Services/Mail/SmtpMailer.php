<?php

declare(strict_types=1);

namespace App\Services\Mail;

use App\Services\SettingsService;

/**
 * Dependency-free SMTP client (SSL/TLS or STARTTLS, AUTH LOGIN), suitable for
 * shared hosting. Message bodies are UTF-8 plain text, base64 encoded.
 * Never logs message bodies (they can contain OTPs / temporary passwords).
 */
final class SmtpMailer implements MailerInterface
{
    /** @var resource|null */
    private $sock = null;

    public function __construct(private readonly SettingsService $settings)
    {
    }

    public function send(string $to, string $subject, string $body): void
    {
        $c = $this->settings->group('smtp', false);
        $host = (string) ($c['host'] ?? '');
        $port = (int) ($c['port'] ?? 587);
        $enc = strtolower((string) ($c['encryption'] ?? 'tls'));
        $from = (string) ($c['from_email'] ?? '');
        if ($host === '' || $from === '') {
            throw new MailException('SMTP is not configured');
        }
        $remote = ($enc === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
        $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true]]);
        $this->sock = @stream_socket_client($remote, $errno, $errstr, 15, STREAM_CLIENT_CONNECT, $ctx);
        if (!$this->sock) {
            throw new MailException('SMTP connect failed');
        }
        stream_set_timeout($this->sock, 15);
        try {
            $this->expect(220);
            $ehloHost = gethostname() ?: 'localhost';
            $this->cmd("EHLO $ehloHost", 250);
            if ($enc === 'tls') {
                $this->cmd('STARTTLS', 220);
                if (!stream_socket_enable_crypto($this->sock, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT)) {
                    throw new MailException('STARTTLS failed');
                }
                $this->cmd("EHLO $ehloHost", 250);
            }
            if (!empty($c['username'])) {
                $this->cmd('AUTH LOGIN', 334);
                $this->cmd(base64_encode((string) $c['username']), 334);
                $this->cmd(base64_encode((string) $c['password']), 235);
            }
            $this->cmd('MAIL FROM:<' . $this->clean($from) . '>', 250);
            $this->cmd('RCPT TO:<' . $this->clean($to) . '>', [250, 251]);
            $this->cmd('DATA', 354);
            $fromName = (string) ($c['from_name'] ?? 'KILLZONE');
            $headers = [
                'From: =?UTF-8?B?' . base64_encode($fromName) . '?= <' . $this->clean($from) . '>',
                'To: <' . $this->clean($to) . '>',
                'Subject: =?UTF-8?B?' . base64_encode($subject) . '?=',
                'Date: ' . gmdate('D, d M Y H:i:s') . ' +0000',
                'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . $this->clean(explode('@', $from)[1] ?? 'localhost') . '>',
                'MIME-Version: 1.0',
                'Content-Type: text/plain; charset=UTF-8',
                'Content-Transfer-Encoding: base64',
            ];
            $data = implode("\r\n", $headers) . "\r\n\r\n" . chunk_split(base64_encode($body), 76, "\r\n") . "\r\n.";
            $this->cmd($data, 250);
            $this->cmd('QUIT', 221);
        } finally {
            if (is_resource($this->sock)) {
                fclose($this->sock);
            }
            $this->sock = null;
        }
    }

    private function clean(string $s): string
    {
        return preg_replace('/[\r\n<>]/', '', $s) ?? '';
    }

    private function cmd(string $line, int|array $expect): void
    {
        fwrite($this->sock, $line . "\r\n");
        $this->expect($expect);
    }

    private function expect(int|array $codes): void
    {
        $codes = (array) $codes;
        $resp = '';
        while (($l = fgets($this->sock, 515)) !== false) {
            $resp .= $l;
            if (strlen($l) >= 4 && $l[3] === ' ') {
                break;
            }
        }
        $code = (int) substr($resp, 0, 3);
        if (!in_array($code, $codes, true)) {
            throw new MailException('SMTP unexpected response ' . $code);
        }
    }
}
