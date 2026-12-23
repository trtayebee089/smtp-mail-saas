<?php

namespace App\Support\Mail;

use RuntimeException;

/**
 * A failed SMTP submission, in the shape App\Support\Smtp\SmtpClassify::classifySmtpError() reads
 * (what nodemailer's error object carried in the Node API). Never holds the password.
 */
class SmtpSendError extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly ?string $errorCode = null,             // EAUTH | ECONFIG | ECONNECTION | null
        public readonly ?int $responseCode = null,             // the SMTP reply code, when the server answered
        public readonly ?string $response = null,              // the SMTP reply text, when the server answered
    ) {
        parent::__construct($message);
    }

    /** @return array{code: ?string, responseCode: ?int, response: ?string, message: string} */
    public function toClassifierInput(): array
    {
        return ['code' => $this->errorCode, 'responseCode' => $this->responseCode, 'response' => $this->response, 'message' => $this->getMessage()];
    }
}
