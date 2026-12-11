<?php

namespace App\Console\Commands;

use App\Support\Passwords;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Port of apps/api/src/cli/create-admin.ts. Creates the organization (if none) and an owner account, or, for an
 * existing email, resets the password and makes it an enabled owner. This is also how old scrypt passwords from
 * the Node API are replaced at cutover (migration plan decision D6).
 * The password is read from ADMIN_PASSWORD (automation) or asked for interactively, never passed as an argument.
 */
class AdminCreate extends Command
{
    protected $signature = 'admin:create {--email= : Owner email} {--name=Owner : Display name} {--org=Internal : Organization name if none exists}';

    protected $description = 'Create an owner account, or reset an existing account\'s password and make it owner';

    public function handle(): int
    {
        $email = strtolower(trim((string) $this->option('email')));
        if ($email === '') {
            $this->error('--email is required');

            return self::FAILURE;
        }
        $password = (string) (getenv('ADMIN_PASSWORD') ?: $this->secret('Password (min 12 chars)'));
        if (strlen($password) < 12) {
            $this->error('Password must be at least 12 characters');

            return self::FAILURE;
        }
        $hash = Passwords::hash($password);

        DB::transaction(function () use ($email, $hash) {
            $orgId = DB::table('organizations')->orderBy('created_at')->value('id');
            if (! $orgId) {
                DB::table('organizations')->insert(['name' => (string) $this->option('org')]);
                $orgId = DB::table('organizations')->orderBy('created_at')->value('id');
            }
            $existing = DB::table('users')->where('email', $email)->first(['id']);
            if ($existing) {
                DB::table('users')->where('id', $existing->id)->update(['password_hash' => $hash, 'role' => 'owner', 'disabled_at' => null]);
                DB::table('sessions')->where('user_id', $existing->id)->delete();
                $this->info("Updated existing user $email (owner).");
            } else {
                DB::table('users')->insert(['org_id' => $orgId, 'email' => $email, 'name' => (string) $this->option('name'), 'role' => 'owner', 'password_hash' => $hash]);
                $this->info("Created owner $email.");
            }
        });

        return self::SUCCESS;
    }
}
