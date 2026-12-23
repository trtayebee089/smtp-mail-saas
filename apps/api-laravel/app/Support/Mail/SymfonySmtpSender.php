<?php

namespace App\Support\Mail;

use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Throwable;

/**
 * The real sender: Symfony Mailer's SMTP transport, one connection per message, built from the mailbox row
 * (the Node API used nodemailer the same way). TLS is always required: "ssl" = implicit TLS, "starttls" =
 * STARTTLS must succeed before the sign-in. Certificates are verified unless the dev-only setting allows
 * invalid ones (never in production).
 */
final class SymfonySmtpSender implements SmtpSender
{
    public function send(array $server, #[\SensitiveParameter] string $password, array $mail): string
    {
        $transport = new EsmtpTransport((string) $server['smtp_host'], (int) $server['smtp_port'], $server['smtp_security'] === 'ssl');
        $transport->setRequireTls($server['smtp_security'] !== 'ssl');
        $transport->setUsername((string) $server['username']);
        $transport->setPassword($password);
        $transport->setLocalDomain((string) config('mailinfra.smtp_probe.ehlo_name'));
        $stream = $transport->getStream();
        if ($stream instanceof SocketStream) {
            $allowInvalid = (bool) ($server['allow_invalid_certs'] ?? false);
            // One timeout covers connecting and each reply here (nodemailer had separate ones).
            $stream->setTimeout(max((int) $server['connect_timeout_ms'], (int) $server['auth_timeout_ms'], 30000) / 1000);
            $stream->setStreamOptions(['ssl' => ['verify_peer' => ! $allowInvalid, 'verify_peer_name' => ! $allowInvalid, 'allow_self_signed' => $allowInvalid]]);
        }
        try {
            $sent = $transport->send(self::toEmail($mail));

            return self::lastReply($sent?->getDebug() ?? '') ?? '250 OK';
        } catch (TransportExceptionInterface $e) {
            throw self::toError($e);
        } catch (Throwable $e) {
            // Anything else (an address the transport cannot encode, ...) is not an answer from the server.
            throw new SmtpSendError($e->getMessage(), 'ECONNECTION');
        } finally {
            try {
                $transport->stop();
            } catch (Throwable) {
                // the connection is already gone
            }
        }
    }

    /** @param array<string, mixed> $mail the result of App\Support\Compose::composeMessage() */
    public static function toEmail(array $mail): Email
    {
        $email = (new Email)
            ->from(new Address($mail['from']['address'], (string) ($mail['from']['name'] ?? '')))
            ->to(new Address($mail['to']['address'], (string) ($mail['to']['name'] ?? '')))
            ->subject((string) $mail['subject'])
            ->text((string) $mail['text']);
        if (! empty($mail['replyTo'])) {
            $email->replyTo(new Address($mail['replyTo']));
        }
        if (! empty($mail['html'])) {
            $email->html($mail['html']);
        }
        $headers = $email->getHeaders();
        $headers->addIdHeader('Message-ID', trim((string) $mail['messageId'], '<>'));
        foreach ($mail['headers'] ?? [] as $name => $value) {
            $headers->addTextHeader($name, (string) $value);
        }

        return $email;
    }

    /** The last line the server sent in the session log: its answer to the message data. */
    public static function lastReply(string $debug): ?string
    {
        // Symfony writes each line as "[2026-12-23T09:44:02.123456+00:00] < 250 OK".
        return preg_match_all('/^(?:\[[^\]]*\] )?< (\d{3}[ -].*)$/m', $debug, $m) ? trim(end($m[1])) : null;
    }

    public static function toError(TransportExceptionInterface $e): SmtpSendError
    {
        $message = $e->getMessage();
        $code = (int) $e->getCode();
        $auth = str_starts_with($message, 'Failed to authenticate on SMTP server') || str_starts_with($message, 'Failed to find an authenticator');
        $response = preg_match('/with message "(.*?)"\.(?=$|")/s', $message, $m) ? trim($m[1]) : null;

        return new SmtpSendError(
            $message,
            $auth ? 'EAUTH' : ($code >= 200 && $code < 600 ? null : 'ECONNECTION'),
            $code >= 200 && $code < 600 ? $code : null,
            $response,
        );
    }
}
