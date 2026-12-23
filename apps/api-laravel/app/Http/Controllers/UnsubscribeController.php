<?php

namespace App\Http\Controllers;

use App\Services\Audit;
use App\Support\Actor;
use App\Support\Unsubscribe;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * Public unsubscribe pages (RFC 8058 one-click + a confirmation page for people). Port of the /u/:token routes
 * in apps/api/src/routes/sending.ts. No sign-in and no CSRF token: the signed token is the credential.
 */
class UnsubscribeController extends Controller
{
    private static function page(string $title, string $body, int $status = 200): Response
    {
        $html = '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>'.$title.'</title>
<style>body{font:16px/1.5 system-ui,sans-serif;background:#f5f6fa;color:#151826;display:grid;place-items:center;min-height:100vh;margin:0;padding:16px}
main{background:#fff;border:1px solid #e3e6ee;border-radius:12px;padding:28px;max-width:440px;width:100%}h1{font-size:20px;margin:0 0 8px}
button{background:#4f5ff0;color:#fff;border:0;border-radius:8px;padding:10px 16px;font-size:15px;cursor:pointer}p{color:#3d4459}</style></head><body><main>'.$body.'</main></body></html>';

        return response($html, $status, ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'no-store']);
    }

    private static function plain(string $email): string
    {
        return str_replace(['<', '>', '&', '"'], '', $email);
    }

    /** Never unsubscribes by itself (link scanners pre-fetch URLs); the button POSTs. */
    public function show(string $token): Response
    {
        $p = Unsubscribe::verifyUnsubscribe($token);
        if (! $p) {
            return self::page('Invalid link', '<h1>This unsubscribe link is invalid</h1><p>Please reply to the email and ask to be removed; we will honour it.</p>', 400);
        }

        return self::page('Unsubscribe', '<h1>Unsubscribe</h1><p>Stop all further emails to <b>'.self::plain($p['e']).'</b>?</p>'
            .'<form method="post"><input type="hidden" name="List-Unsubscribe" value="One-Click"><button type="submit">Unsubscribe</button></form>');
    }

    public function unsubscribe(Request $request, string $token): Response
    {
        $p = Unsubscribe::verifyUnsubscribe($token);
        if (! $p) {
            return self::page('Invalid link', '<h1>This unsubscribe link is invalid</h1>', 400);
        }
        $email = strtolower($p['e']);
        $campaign = $p['c'] ?? null;
        $messageId = $p['m'] ?? null;
        DB::transaction(function () use ($p, $email, $campaign, $messageId, $request) {
            $new = DB::table('suppressions')->insertOrIgnore([
                'org_id' => $p['o'], 'email' => $email, 'reason' => 'unsubscribe', 'source' => $campaign ? "campaign:$campaign" : 'unsubscribe_link',
            ]);
            if ($new) {
                $msg = $messageId ? DB::table('messages')->where('id', $messageId)->where('org_id', $p['o'])->first(['mailbox_id', 'domain_id']) : null;
                DB::table('email_events')->insert([
                    'org_id' => $p['o'], 'mailbox_id' => $msg?->mailbox_id, 'domain_id' => $msg?->domain_id, 'message_ref' => $msg ? $messageId : null,
                    'campaign_id' => $campaign, 'recipient' => $email, 'type' => 'unsubscribe', 'source' => 'unsubscribe_endpoint',
                ]);
            }
            // Anything still waiting for this recipient is stopped immediately.
            DB::table('messages')->where('org_id', $p['o'])->where('recipient', $email)->whereIn('status', ['queued', 'deferred'])
                ->update(['status' => 'suppressed', 'hold_reason' => 'Recipient unsubscribed', 'updated_at' => DB::raw('UTC_TIMESTAMP(6)')]);
            if ($new) {
                Audit::log(new Actor($p['o'], 'recipient', 'viewer', 'system', ip: $request->ip()), 'suppression.unsubscribe', ['type' => 'suppression'], ['email' => $email, 'campaign' => $campaign]);
            }
        });

        return self::page('Unsubscribed', '<h1>You have been unsubscribed</h1><p>'.self::plain($email).' will not receive further emails from us.</p>');
    }
}
