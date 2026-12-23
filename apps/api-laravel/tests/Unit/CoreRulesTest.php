<?php

namespace Tests\Unit;

use App\Services\Allocation;
use App\Services\Capacity;
use App\Services\Mailboxes;
use App\Support\MailboxRules;
use App\Support\Smtp\SmtpClassify;
use App\Support\Smtp\SmtpProbe;
use PHPUnit\Framework\TestCase;

/** Pure rules of the core module. Port of the mailbox parts of apps/api/test/unit.test.ts. */
class CoreRulesTest extends TestCase
{
    public function test_validates_mailbox_addresses_strictly(): void
    {
        $v = MailboxRules::validateMailboxAddress('John.Smith@Example.com');
        $this->assertSame(['ok' => true, 'email' => 'john.smith@example.com', 'localPart' => 'john.smith', 'domain' => 'example.com'], $v);
        foreach (['john..smith@x.com', '.john@x.com', 'john@', '"q"@x.com', 'postmaster@x.com', 'a b@x.com', '@x.com', 'nobody'] as $bad) {
            $this->assertFalse(MailboxRules::validateMailboxAddress($bad)['ok'], $bad);
        }
        $this->assertStringContainsString('reserved role address', MailboxRules::validateMailboxAddress('abuse@x.com')['error']);
        $this->assertSame('Local part is longer than 64 characters', MailboxRules::validateMailboxAddress(str_repeat('a', 65).'@x.com')['error']);
    }

    public function test_validates_smtp_endpoint_pairing(): void
    {
        $this->assertSame([], MailboxRules::validateSmtpEndpoint('smtp.x.com', 587, 'starttls'));
        $this->assertStringContainsString('implicit TLS', implode(',', MailboxRules::validateSmtpEndpoint('smtp.x.com', 465, 'starttls')));
        $this->assertStringContainsString('Unencrypted', implode(',', MailboxRules::validateSmtpEndpoint('smtp.x.com', 587, 'none')));
        $this->assertSame(
            ['SMTP hostname is missing or invalid', 'SMTP port is missing or invalid', 'SMTP encryption must be ssl, starttls or none'],
            MailboxRules::validateSmtpEndpoint(null, null, null),
        );
        $this->assertStringContainsString('STARTTLS, not implicit SSL', implode(',', MailboxRules::validateSmtpEndpoint('smtp.x.com', 587, 'ssl')));
    }

    public function test_smtp_outcome_classification_maps_codes_to_actions(): void
    {
        $kind = fn (array $e) => SmtpClassify::classifySmtpError($e)['kind'];
        $this->assertSame('hard_bounce', $kind(['responseCode' => 550, 'response' => '550 5.1.1 <x@y>: User unknown']));
        $this->assertSame('hard_bounce', $kind(['responseCode' => 550, 'response' => '550 No such user here']));
        $this->assertSame('rejected', $kind(['responseCode' => 554, 'response' => '554 5.7.1 Message rejected as spam']));
        $this->assertSame('rejected', $kind(['responseCode' => 550, 'response' => '550 5.7.1 Recipient address rejected: user unknown in policy']));
        $this->assertSame('temporary', $kind(['responseCode' => 451, 'response' => '451 4.7.1 greylisted']));
        $this->assertSame('temporary', $kind(['code' => 'ETIMEDOUT', 'message' => 'timeout']));
        $this->assertSame('auth', $kind(['code' => 'EAUTH', 'responseCode' => 535, 'response' => '535 bad creds']));
        $this->assertSame([5, 30, 120, 360, 720, 720], array_map(fn ($a) => SmtpClassify::backoffMs($a) / 60000, [1, 2, 3, 4, 5, 9]));
        $this->assertSame('5.1.1', SmtpClassify::classifySmtpError(['responseCode' => 550, 'response' => '550 5.1.1 gone'])['enhanced']);
    }

    public function test_address_formats_build_the_local_part_and_a_written_address_wins(): void
    {
        $id = ['firstName' => 'Anna', 'lastName' => 'Lee'];
        $this->assertSame('anna.lee', Allocation::localPartFor($id, 'first.last'));
        $this->assertSame('alee', Allocation::localPartFor($id, 'flast'));
        $this->assertSame('annalee', Allocation::localPartFor($id, 'firstlast'));
        $this->assertSame('a.lee', Allocation::localPartFor($id, 'f.last'));
        $this->assertSame('annal', Allocation::localPartFor($id, 'firstl'));
        $this->assertSame('anna', Allocation::localPartFor($id, 'first'));
        $this->assertSame('anna.sales', Allocation::localPartFor([...$id, 'localPart' => 'Anna.Sales'], 'flast'));
        $this->assertSame('anna', Allocation::localPartFor(['firstName' => 'Anna'], 'flast'));
        $this->assertSame('zoe.oconnor', Allocation::localPartFor(['firstName' => 'Zoë', 'lastName' => "O'Connor"], 'first.last'));
        $this->assertNull(Allocation::localPartFor(['lastName' => 'Lee'], 'first.last'));
    }

    public function test_csv_columns_are_mapped_and_both_maildoso_layouts_are_recognised(): void
    {
        $instantly = ['Email', 'First Name', 'Last Name', 'IMAP Username', 'IMAP Password', 'IMAP Host', 'IMAP Port', 'SMTP Username', 'SMTP Password',
            'SMTP Host', 'SMTP Port', 'Daily Limit', 'Warmup Enabled', 'Warmup Limit', 'Warmup Increment'];
        $m = Mailboxes::csvColumnMapping($instantly);
        $this->assertSame('instantly', $m['layout']);
        $this->assertSame([], $m['missingRequired']);
        $this->assertSame('smtp_password', $m['mapped']['smtpPassword']);
        $this->assertArrayNotHasKey('dailyLimit', $m['mapped']);                   // the tool's own setting is ignored
        $this->assertContains('daily_limit', $m['ignored']);
        $this->assertContains('warmup_enabled', $m['ignored']);

        $smartlead = Mailboxes::csvColumnMapping(['from_name', 'from_email', 'user_name', 'password', 'smtp_host', 'smtp_port', 'imap_host', 'imap_port', 'max_email_per_day']);
        $this->assertSame('smartlead', $smartlead['layout']);
        $this->assertSame(['email' => 'from_email', 'smtpPassword' => 'password', 'smtpHost' => 'smtp_host', 'smtpPort' => 'smtp_port',
            'smtpUsername' => 'user_name', 'imapHost' => 'imap_host', 'imapPort' => 'imap_port', 'fullName' => 'from_name'], $smartlead['mapped']);

        $plain = Mailboxes::csvColumnMapping(['E-Mail Address', 'something']);
        $this->assertNull($plain['layout']);
        $this->assertSame(['email', 'smtpPassword'], $plain['missingRequired']);
        $this->assertSame(['e_mail_address', 'something'], $plain['ignored']);
        $this->assertSame('{}', json_encode($plain['mapped']));
    }

    public function test_smtp_reply_helpers(): void
    {
        $this->assertSame(['PLAIN', 'LOGIN'], SmtpProbe::parseAuthMechs("250-mail.example\n250-AUTH plain login\n250 OK"));
        $this->assertSame(['LOGIN'], SmtpProbe::parseAuthMechs("250-mail.example\n250 AUTH=LOGIN"));
        $this->assertSame([], SmtpProbe::parseAuthMechs("250-mail.example\n250 STARTTLS"));
        $this->assertSame("hello\r\n..leading dot\r\n..", SmtpProbe::dotStuff("hello\n.leading dot\r\n."));
    }

    public function test_sizes_read_like_before(): void
    {
        $this->assertSame('8192 bytes', Capacity::prettySize(8192));
        $this->assertSame('10 kB', Capacity::prettySize(10240));
        $this->assertSame('12 MB', Capacity::prettySize(12 * 1024 * 1024));
    }
}
