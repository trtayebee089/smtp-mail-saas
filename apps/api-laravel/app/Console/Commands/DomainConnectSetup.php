<?php

namespace App\Console\Commands;

use App\Support\DomainConnect;
use Illuminate\Console\Command;

/**
 * Port of apps/api/src/cli/domainconnect-setup.ts. Prepares Domain Connect for this panel. Writes nothing to DNS and
 * calls no API.
 *
 *   php artisan domainconnect:setup --provider-id=mailinfra.example.com --key-domain=mailinfra.example.com --panel=panel.example.com [--out=.domainconnect]
 *
 * Produces in --out:
 *   private-key.pem               keep secret; set DOMAIN_CONNECT_PRIVATE_KEY_FILE to it (or paste into DOMAIN_CONNECT_PRIVATE_KEY)
 *   <providerId>.<serviceId>.json the template to submit to github.com/Domain-Connect/Templates
 *   public-key-records.txt        TXT records to publish (by you) at <keyHost>.<keyDomain>
 * An existing private key in --out is reused, never overwritten.
 */
class DomainConnectSetup extends Command
{
    protected $signature = 'domainconnect:setup {--provider-id= : Your domain, used as the Domain Connect provider id} {--key-domain= : Domain that publishes the public key}
        {--panel= : Panel hostname (redirect domain)} {--service-id=mailbox-auth} {--key-host=_dck1} {--provider-name=MailInfra} {--out=.domainconnect : Output directory}';

    protected $description = 'Create the Domain Connect signing key, template file and public-key TXT records (writes nothing to DNS)';

    public function handle(): int
    {
        [$providerId, $keyDomain, $panel] = [(string) $this->option('provider-id'), (string) $this->option('key-domain'), (string) $this->option('panel')];
        [$serviceId, $keyHost, $providerName] = [(string) $this->option('service-id'), (string) $this->option('key-host'), (string) $this->option('provider-name')];
        if ($providerId === '' || $keyDomain === '' || $panel === '') {
            $this->error('Usage: --provider-id <your-domain> --key-domain <domain for the public key> --panel <panel hostname> [--service-id mailbox-auth] [--key-host _dck1] [--out dir]');

            return 2;
        }
        $out = (string) $this->option('out');
        $out = rtrim(preg_match('#^([a-zA-Z]:)?[/\\\\]#', $out) ? $out : getcwd().'/'.$out, '/\\');
        if (! is_dir($out)) {
            mkdir($out, 0755, true);
        }
        $keyFile = "$out/private-key.pem";
        if (file_exists($keyFile)) {
            $publicKeyPem = DomainConnect::publicPemOf((string) file_get_contents($keyFile));
            $this->line("Reusing existing key $keyFile");
        } else {
            $k = DomainConnect::generateSigningKey();
            touch($keyFile);
            chmod($keyFile, 0600);
            file_put_contents($keyFile, $k['privateKeyPem']);
            $publicKeyPem = $k['publicKeyPem'];
            $this->line("Created $keyFile (keep it secret; it is gitignored via .domainconnect/)");
        }
        $template = DomainConnect::buildTemplate(['providerId' => $providerId, 'providerName' => $providerName, 'serviceId' => $serviceId,
            'keyDomain' => $keyDomain, 'keyHost' => $keyHost, 'redirectDomain' => $panel]);
        $tplFile = "$out/$providerId.$serviceId.json";
        // Two-space indent and a final newline, like JSON.stringify(template, null, 2) + "\n".
        $json = preg_replace_callback('/^( +)/m', fn ($m) => str_repeat(' ', intdiv(strlen($m[1]), 2)), json_encode($template, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        file_put_contents($tplFile, $json."\n");
        $recs = DomainConnect::publicKeyRecords($publicKeyPem);
        file_put_contents("$out/public-key-records.txt", implode("\n", array_map(fn ($r) => "$keyHost.$keyDomain  TXT  \"$r\"", $recs))."\n");
        $this->line("Template: $tplFile");
        $this->line("Publish these TXT records at $keyHost.$keyDomain yourself (nothing was written to DNS):");
        foreach ($recs as $r) {
            $this->line("  \"$r\"");
        }
        $this->line("\nThen set in the panel environment:");
        $this->line("  DOMAIN_CONNECT_PROVIDER_ID=$providerId\n  DOMAIN_CONNECT_SERVICE_ID=$serviceId\n  DOMAIN_CONNECT_KEY_DOMAIN=$keyDomain\n  DOMAIN_CONNECT_KEY_HOST=$keyHost\n  DOMAIN_CONNECT_PRIVATE_KEY_FILE=$keyFile");

        return self::SUCCESS;
    }
}
