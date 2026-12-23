<?php

namespace Tests\Unit;

use App\Support\BounceParser;
use App\Support\Compose;
use App\Support\Mail\SymfonySmtpSender;
use App\Support\Unsubscribe;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Tests\TestCase;

/** Unsubscribe tokens, message composition and the bounce parser: ports of the cases in apps/api/test/unit.test.ts. */
class SendingLibTest extends TestCase
{
    private const SECRET = 'fixed-unsubscribe-secret-0123456789abcdef';

    protected function setUp(): void
    {
        parent::setUp();
        config(['mailinfra.unsubscribe_secret' => self::SECRET, 'mailinfra.public_base_url' => 'https://unsub.test.example/']);
    }

    public function test_tokens_are_the_same_bytes_the_node_api_writes(): void
    {
        // Expected values were produced by apps/api/src/lib/unsubscribe.ts (signUnsubscribe) with the same secret.
        $campaign = ['o' => '11111111-2222-4333-8444-555555555555', 'e' => 'ana.müller+x@rcpt.example', 'c' => 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee', 'm' => '99999999-8888-4777-8666-555555555555'];
        $fromNode = 'eyJvIjoiMTExMTExMTEtMjIyMi00MzMzLTg0NDQtNTU1NTU1NTU1NTU1IiwiZSI6ImFuYS5tw7xsbGVyK3hAcmNwdC5leGFtcGxlIiwiYyI6ImFhYWFhYWFhLWJiYmItNGNjYy04ZGRkLWVlZWVlZWVlZWVlZSIsIm0iOiI5OTk5OTk5OS04ODg4LTQ3NzctODY2Ni01NTU1NTU1NTU1NTUifQ.2HeHY12lvTvjbDTKsq6XBQjq5sQMmVaTkXNi4uSD4H4';
        $this->assertSame($fromNode, Unsubscribe::signUnsubscribe($campaign));
        $this->assertSame($campaign, Unsubscribe::verifyUnsubscribe($fromNode));

        $seed = ['o' => '11111111-2222-4333-8444-555555555555', 'e' => 'seed@rcpt.example', 'c' => null, 'm' => '99999999-8888-4777-8666-555555555555'];
        $seedFromNode = 'eyJvIjoiMTExMTExMTEtMjIyMi00MzMzLTg0NDQtNTU1NTU1NTU1NTU1IiwiZSI6InNlZWRAcmNwdC5leGFtcGxlIiwiYyI6bnVsbCwibSI6Ijk5OTk5OTk5LTg4ODgtNDc3Ny04NjY2LTU1NTU1NTU1NTU1NSJ9.ozEVN2TvsjM9DxcI8i7JMUow7SO-2T3DnY7x03fPMUQ';
        $this->assertSame($seedFromNode, Unsubscribe::signUnsubscribe($seed));
        $this->assertSame($seed, Unsubscribe::verifyUnsubscribe($seedFromNode));

        $this->assertSame("https://unsub.test.example/u/$fromNode", Unsubscribe::unsubscribeUrl($fromNode));
    }

    public function test_signs_and_rejects_tampered_tokens(): void
    {
        $t = Unsubscribe::signUnsubscribe(['o' => 'org', 'e' => 'a@b.example', 'c' => 'c1', 'm' => 'm1']);
        $this->assertSame(['o' => 'org', 'e' => 'a@b.example', 'c' => 'c1', 'm' => 'm1'], Unsubscribe::verifyUnsubscribe($t));
        [$body, $sig] = explode('.', $t);
        $forged = rtrim(strtr(base64_encode(json_encode(['o' => 'org', 'e' => 'victim@b.example'])), '+/', '-_'), '=');
        $this->assertNull(Unsubscribe::verifyUnsubscribe("$forged.$sig"));
        $this->assertNull(Unsubscribe::verifyUnsubscribe("$body.x".substr($sig, 1)));
        $this->assertNull(Unsubscribe::verifyUnsubscribe($body));
        $this->assertNull(Unsubscribe::verifyUnsubscribe(''));
    }

    public function test_refuses_to_sign_without_a_real_secret(): void
    {
        config(['mailinfra.unsubscribe_secret' => 'short']);
        $this->expectException(RuntimeException::class);
        Unsubscribe::signUnsubscribe(['o' => 'org', 'e' => 'a@b.example']);
    }

    public function test_escapes_variables_in_html_and_adds_the_footer(): void
    {
        $m = Compose::composeMessage([
            'messageId' => 'id-1', 'from' => ['name' => 'Acme', 'address' => 's@acme.example'], 'to' => ['address' => 'r@x.example'], 'subject' => "Hi {{name}}\r\nBcc: evil",
            'text' => "Hi {{first_name}}  \n\n", 'html' => '<p>Hi {{ First_Name }}</p>', 'vars' => ['first_name' => '<script>x</script>'],
            'unsubscribeUrl' => 'https://u.example/u/t', 'physicalAddress' => '1 Road, City',
        ]);
        $this->assertSame('<p>Hi &lt;script&gt;x&lt;/script&gt;</p><hr style="border:none;border-top:1px solid #ddd;margin:24px 0 8px"><p style="font-size:12px;color:#666">Acme · 1 Road, City<br><a href="https://u.example/u/t">Unsubscribe</a></p>', $m['html']);
        $this->assertSame('Hi  Bcc: evil', $m['subject']);
        $this->assertSame("Hi <script>x</script>\n\n--\nAcme · 1 Road, City\nUnsubscribe: https://u.example/u/t\n", $m['text']);
        $this->assertSame(['X-MI-Message-Id' => 'id-1', 'List-Unsubscribe' => '<https://u.example/u/t>', 'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click'], $m['headers']);
        $this->assertSame('<id-1@acme.example>', $m['messageId']);
        $this->assertSame(['name' => 'Acme', 'address' => 's@acme.example'], $m['from']);
        $this->assertSame(['address' => 'r@x.example'], $m['to']);
    }

    public function test_a_test_message_has_no_unsubscribe_header_or_footer_and_built_in_variables_work(): void
    {
        $m = Compose::composeMessage([
            'messageId' => 'id-2', 'from' => ['name' => 'Sam', 'address' => 's@acme.example'], 'to' => ['name' => 'Cy', 'address' => 'cy@x.example'],
            'subject' => 'For {{name}}', 'text' => 'To {{email}} {{missing}}.', 'vars' => [], 'extraHeaders' => ['X-MI-Seed-Token' => 'tok'],
        ]);
        $this->assertSame('For Cy', $m['subject']);
        $this->assertSame('To cy@x.example .', $m['text']);
        $this->assertNull($m['html']);
        $this->assertSame(['X-MI-Seed-Token' => 'tok', 'X-MI-Message-Id' => 'id-2'], $m['headers']);
        $this->assertSame(['name' => 'Cy', 'address' => 'cy@x.example'], $m['to']);
    }

    public function test_the_message_put_on_the_wire_carries_the_composed_headers(): void
    {
        $mail = Compose::composeMessage([
            'messageId' => '0b0e6d0c-58a1-4c0c-9a53-3d3c6f2c1a11', 'from' => ['name' => 'Acme Updates', 'address' => 'sender0@send-one.example'],
            'to' => ['name' => 'Cy', 'address' => 'cy@rcpt.example'], 'replyTo' => 'replies@send-one.example', 'subject' => 'Hello {{first_name}}',
            'text' => 'Hi', 'html' => '<p>Hi</p>', 'vars' => ['first_name' => 'Ana'], 'unsubscribeUrl' => 'https://unsub.test.example/u/abc.def', 'physicalAddress' => '12 Example Street',
        ]);
        $wire = preg_replace('/\r?\n[ \t]+/', ' ', SymfonySmtpSender::toEmail($mail)->toString());
        $this->assertMatchesRegularExpression('/^From: Acme Updates <sender0@send-one\.example>\r$/m', $wire);
        $this->assertMatchesRegularExpression('/^To: Cy <cy@rcpt\.example>\r$/m', $wire);
        $this->assertMatchesRegularExpression('/^Reply-To: replies@send-one\.example\r$/m', $wire);
        $this->assertMatchesRegularExpression('/^Subject: Hello Ana\r$/m', $wire);
        $this->assertMatchesRegularExpression('/^Message-ID: <0b0e6d0c-58a1-4c0c-9a53-3d3c6f2c1a11@send-one\.example>\r$/m', $wire);
        $this->assertMatchesRegularExpression('/^X-MI-Message-Id: 0b0e6d0c-58a1-4c0c-9a53-3d3c6f2c1a11\r$/m', $wire);
        $this->assertMatchesRegularExpression('/^List-Unsubscribe: <https:\/\/unsub\.test\.example\/u\/abc\.def>\r$/m', $wire);
        $this->assertMatchesRegularExpression('/^List-Unsubscribe-Post: List-Unsubscribe=One-Click\r$/m', $wire);
        $this->assertSame(1, preg_match_all('/^Message-ID:/mi', $wire));
        $this->assertStringContainsString('multipart/alternative', $wire);
    }

    public function test_transport_errors_become_what_the_classifier_reads(): void
    {
        $rcpt = SymfonySmtpSender::toError(new UnexpectedResponseException('Expected response code "250/251/252" but got code "550", with message "550 5.1.1 <a@b.example>: Recipient address rejected: User unknown".', 550));
        $this->assertSame(['code' => null, 'responseCode' => 550, 'response' => '550 5.1.1 <a@b.example>: Recipient address rejected: User unknown'], array_slice($rcpt->toClassifierInput(), 0, 3));

        $auth = SymfonySmtpSender::toError(new TransportException('Failed to authenticate on SMTP server with username "s@x.example" using the following authenticators: "LOGIN". Authenticator "LOGIN" returned "Expected response code "235" but got code "535", with message "535 5.7.8 Authentication credentials invalid".".', 535));
        $this->assertSame(['code' => 'EAUTH', 'responseCode' => 535, 'response' => '535 5.7.8 Authentication credentials invalid'], array_slice($auth->toClassifierInput(), 0, 3));

        $net = SymfonySmtpSender::toError(new TransportException('Connection could not be established with host "127.0.0.1:1": Connection refused'));
        $this->assertSame(['code' => 'ECONNECTION', 'responseCode' => null, 'response' => null], array_slice($net->toClassifierInput(), 0, 3));

        $this->assertSame('250 2.0.0 Ok: queued as 4F2A', SymfonySmtpSender::lastReply("> DATA\r\n< 354 End data with <CR><LF>.<CR><LF>\r\n> .\r\n< 250 2.0.0 Ok: queued as 4F2A\r\n"));
        $this->assertSame('250 OK: message queued', SymfonySmtpSender::lastReply("[2026-12-23T09:44:02.100000+00:00] > DATA\n[2026-12-23T09:44:02.200000+00:00] < 354 End data\r\n[2026-12-23T09:44:02.300000+00:00] < 250 OK: message queued\r\n"));
        $this->assertNull(SymfonySmtpSender::lastReply(''));
    }

    public function test_parses_an_exim_style_plain_text_failure_notice(): void
    {
        $raw = "From: Mail Delivery System <Mailer-Daemon@mx.example>\nSubject: Mail delivery failed: returning message to sender\n\nThis message was created automatically.\nA message that you sent could not be delivered. The following address(es) failed:\n\n  nobody@rcpt.example\n    host mx.rcpt.example said: 550 5.1.1 User unknown\n";
        $this->assertSame([
            'kind' => 'dsn',
            'recipients' => [['recipient' => 'nobody@rcpt.example', 'action' => 'failed', 'status' => '5.1.1', 'diagnostic' => 'host mx.rcpt.example said: 550 5.1.1 User unknown', 'severity' => 'hard']],
            'messageRefs' => [], 'reportingMta' => null, 'fallback' => true,
        ], BounceParser::parseReport($raw));
    }

    public function test_ignores_ordinary_replies(): void
    {
        $this->assertSame('unrecognised', BounceParser::parseReport("From: a@b.c\nSubject: Re: hello\n\nThanks!")['kind']);
    }

    public function test_parses_a_delivery_status_report_with_folded_fields_and_several_recipients(): void
    {
        $id = '0b0e6d0c-58a1-4c0c-9a53-3d3c6f2c1a11';
        $raw = implode("\r\n", [
            'From: MAILER-DAEMON@mx.rcpt.example', 'Subject: Undelivered Mail Returned to Sender',
            'Content-Type: multipart/report; report-type=delivery-status;', "\tboundary=\"B\"", '',
            '--B', 'Content-Type: message/delivery-status', '', 'Reporting-MTA: dns; mx.rcpt.example', '',
            'Final-Recipient: rfc822; <Gone@Rcpt.example>', 'Action: Failed', 'Status: 5.1.1', 'Diagnostic-Code: smtp; 550 5.1.1 User', ' unknown', '',
            'Final-Recipient: rfc822; slow@rcpt.example', 'Action: delayed', 'Status: 4.4.7', '',
            'Final-Recipient: rfc822; ok@rcpt.example', 'Action: delivered', 'Status: 2.0.0', '',
            'Final-Recipient: rfc822; gone@rcpt.example', 'Action: failed', 'Status: 5.1.1', '',
            '--B', 'Content-Type: text/rfc822-headers', '', "Message-ID: <$id@send-one.example>", "X-MI-Message-Id: $id", '', '--B--', '',
        ]);
        $p = BounceParser::parseReport($raw);
        $this->assertSame('dsn', $p['kind']);
        $this->assertFalse($p['fallback']);
        $this->assertSame('dns; mx.rcpt.example', $p['reportingMta']);
        $this->assertSame([$id], $p['messageRefs']);
        $this->assertSame([
            ['recipient' => 'gone@rcpt.example', 'action' => 'failed', 'status' => '5.1.1', 'diagnostic' => 'smtp; 550 5.1.1 User unknown', 'severity' => 'hard'],
            ['recipient' => 'slow@rcpt.example', 'action' => 'delayed', 'status' => '4.4.7', 'diagnostic' => null, 'severity' => 'soft'],
            ['recipient' => 'ok@rcpt.example', 'action' => 'delivered', 'status' => '2.0.0', 'diagnostic' => null, 'severity' => 'success'],
        ], $p['recipients']);
    }

    public function test_parses_a_complaint_report_and_finds_the_recipient_in_the_embedded_message(): void
    {
        $id = '0b0e6d0c-58a1-4c0c-9a53-3d3c6f2c1a11';
        $raw = implode("\r\n", [
            'From: fbl@isp.example', 'To: abuse@send-one.example', 'Subject: complaint', 'Content-Type: multipart/report; report-type=feedback-report; boundary="F"', '',
            '--F', 'Content-Type: message/feedback-report', '', 'Feedback-Type: Abuse', 'Source-IP: 192.0.2.1', '',
            '--F', 'Content-Type: message/rfc822', '', 'From: sender0@send-one.example', 'To: Later <later@rcpt.example>', "Message-ID: <$id@send-one.example>", '', 'body', '--F--',
        ]);
        $this->assertSame(
            ['kind' => 'arf', 'feedbackType' => 'abuse', 'recipient' => 'later@rcpt.example', 'messageRefs' => [$id], 'sourceIp' => '192.0.2.1'],
            BounceParser::parseReport($raw),
        );
        $withRcpt = str_replace('Source-IP: 192.0.2.1', "Source-IP: 192.0.2.1\r\nOriginal-Rcpt-To: <first@rcpt.example>", $raw);
        $this->assertSame('first@rcpt.example', BounceParser::parseReport($withRcpt)['recipient']);
    }
}
