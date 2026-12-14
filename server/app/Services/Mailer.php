<?php
declare(strict_types=1);

namespace App\Services;

use RuntimeException;

/**
 * Client SMTP minimal : SSL/TLS implicite (port 465), certificat vérifié, AUTH PLAIN ou LOGIN.
 * Les messages d'erreur ne contiennent jamais d'identifiants : uniquement un libellé et un code de réponse.
 */
final class Mailer
{
    public static function send(string $to, string $subject, string $body): void
    {
        $host = (string) cfg('MAIL_HOST', '');
        $port = (int) cfg('MAIL_PORT', 465);
        $user = (string) cfg('MAIL_USER', '');
        $pass = (string) cfg('MAIL_PASS', '');
        $from = (string) cfg('MAIL_FROM', '');
        $name = (string) cfg('MAIL_FROM_NAME', 'VOID STATION');

        if ($host === '' || $user === '' || $pass === '' || $from === '') {
            throw new RuntimeException('mail_config_missing');
        }
        foreach ([$to, $from] as $address) {
            if (filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
                throw new RuntimeException('mail_address_invalid');
            }
        }
        $subject = str_replace(["\r", "\n"], ' ', $subject);
        $domain = substr((string) strrchr($from, '@'), 1) ?: 'localhost';
        $helo = (string) (parse_url((string) cfg('APP_URL', ''), PHP_URL_HOST) ?: 'localhost');

        $headers = [
            'From: =?UTF-8?B?' . base64_encode($name) . '?= <' . $from . '>',
            'To: <' . $to . '>',
            'Subject: =?UTF-8?B?' . base64_encode($subject) . '?=',
            'Date: ' . gmdate('D, d M Y H:i:s') . ' +0000',
            'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . $domain . '>',
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: base64',
            'Auto-Submitted: auto-generated',
            'X-Auto-Response-Suppress: All',
        ];
        $text = str_replace(["\r\n", "\r"], "\n", $body);
        $message = implode("\r\n", $headers) . "\r\n\r\n" . chunk_split(base64_encode($text), 76, "\r\n");
        $message = (string) preg_replace('/^\./m', '..', $message);

        $context = stream_context_create(['ssl' => [
            'verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $host,
            'allow_self_signed' => false, 'SNI_enabled' => true,
        ]]);
        $fp = @stream_socket_client('ssl://' . $host . ':' . $port, $errno, $errstr, 15, STREAM_CLIENT_CONNECT, $context);
        if ($fp === false) {
            throw new RuntimeException('smtp_connect_' . $errno);
        }
        stream_set_timeout($fp, 15);

        try {
            [$code] = self::read($fp);
            if ($code !== 220) {
                throw new RuntimeException('smtp_banner_' . $code);
            }
            $ehlo = self::cmd($fp, 'EHLO ' . $helo, [250], 'smtp_ehlo');
            if (stripos($ehlo, 'PLAIN') !== false) {
                self::cmd($fp, 'AUTH PLAIN ' . base64_encode("\0" . $user . "\0" . $pass), [235], 'smtp_auth');
            } elseif (stripos($ehlo, 'LOGIN') !== false) {
                self::cmd($fp, 'AUTH LOGIN', [334], 'smtp_auth');
                self::cmd($fp, base64_encode($user), [334], 'smtp_auth');
                self::cmd($fp, base64_encode($pass), [235], 'smtp_auth');
            } else {
                throw new RuntimeException('smtp_no_auth_method');
            }
            self::cmd($fp, 'MAIL FROM:<' . $from . '>', [250], 'smtp_from');
            self::cmd($fp, 'RCPT TO:<' . $to . '>', [250, 251], 'smtp_rcpt');
            self::cmd($fp, 'DATA', [354], 'smtp_data');
            if (fwrite($fp, $message . "\r\n.\r\n") === false) {
                throw new RuntimeException('smtp_write');
            }
            [$code] = self::read($fp);
            if ($code !== 250) {
                throw new RuntimeException('smtp_body_' . $code);
            }
            @fwrite($fp, "QUIT\r\n");
        } finally {
            fclose($fp);
        }
    }

    /** Lit une réponse (éventuellement sur plusieurs lignes). */
    private static function read($fp): array
    {
        $text = '';
        for ($i = 0; $i < 50; $i++) {
            $line = fgets($fp, 1024);
            if ($line === false) {
                throw new RuntimeException('smtp_timeout');
            }
            $text .= $line;
            if (preg_match('/^(\d{3})(?: |\r?\n$)/', $line, $m) === 1) {
                return [(int) $m[1], $text];
            }
        }
        throw new RuntimeException('smtp_reply_too_long');
    }

    private static function cmd($fp, string $line, array $ok, string $label): string
    {
        if (fwrite($fp, $line . "\r\n") === false) {
            throw new RuntimeException($label . '_write');
        }
        [$code, $text] = self::read($fp);
        if (!in_array($code, $ok, true)) {
            throw new RuntimeException($label . '_' . $code);
        }
        return $text;
    }
}
