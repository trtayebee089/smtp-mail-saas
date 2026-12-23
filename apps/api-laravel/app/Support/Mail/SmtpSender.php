<?php

namespace App\Support\Mail;

/**
 * Submits one composed message through one mailbox's own SMTP account.
 * Bound as 'sending.smtp' in tests so nothing leaves the machine (see App\Services\Sending::sender()).
 */
interface SmtpSender
{
    /**
     * @param  array{smtp_host: string, smtp_port: int, smtp_security: string, username: string, connect_timeout_ms: int, auth_timeout_ms: int, allow_invalid_certs: bool}  $server
     * @param  array<string, mixed>  $mail  the result of App\Support\Compose::composeMessage()
     * @return string the server's reply to the message (e.g. "250 2.0.0 Ok: queued as 4F2A")
     *
     * @throws SmtpSendError when the server refuses, the sign-in fails or the connection breaks
     */
    public function send(array $server, #[\SensitiveParameter] string $password, array $mail): string;
}
