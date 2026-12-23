<?php

namespace Tests\Support;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * In-memory Cloudflare API v4 with its response envelope (port of fakeCloudflare in apps/api/test/scale.test.ts).
 * Use: Http::fake(['api.cloudflare.com/*' => $cf]). Zones are keyed by name, records are the raw Cloudflare shape.
 */
final class FakeCloudflare
{
    /** @var list<string> "METHOD /path" of every call */
    public array $calls = [];

    /** @param array<string, list<array<string, mixed>>> $zones */
    public function __construct(public array $zones = [], private ?string $token = null) {}

    public static function rec(string $type, string $name, string $content, ?int $priority = null): array
    {
        return ['id' => (string) Str::uuid(), 'type' => $type, 'name' => $name, 'content' => $content, 'ttl' => 1, ...($priority !== null ? ['priority' => $priority] : [])];
    }

    /** @return list<string> the calls that were not reads */
    public function writes(): array
    {
        return array_values(array_filter($this->calls, fn ($c) => ! str_starts_with($c, 'GET')));
    }

    public function find(string $zone, callable $where): ?array
    {
        foreach ($this->zones[$zone] as $r) {
            if ($where($r)) {
                return $r;
            }
        }

        return null;
    }

    public function __invoke(Request $request)
    {
        $u = parse_url($request->url());
        $path = str_replace('/client/v4', '', $u['path']);
        parse_str($u['query'] ?? '', $q);
        $m = $request->method();
        $this->calls[] = "$m $path";
        $ok = fn ($result) => Http::response(['success' => true, 'errors' => [], 'result' => $result], 200);
        if ($this->token !== null && ! $request->hasHeader('Authorization', "Bearer {$this->token}")) {
            return Http::response(['success' => false, 'errors' => [['code' => 9109, 'message' => 'Invalid access token']]], 403);
        }
        if ($path === '/user/tokens/verify') {
            return $ok(['id' => 't', 'status' => 'active']);
        }
        if ($path === '/zones') {
            $n = $q['name'] ?? '';

            return $ok(isset($this->zones[$n]) ? [['id' => "zone-$n", 'name' => $n, 'status' => 'active']] : []);
        }
        if (! preg_match('#^/zones/zone-([^/]+)/dns_records(?:/(.+))?$#', $path, $mm)) {
            return Http::response(['success' => false, 'errors' => []], 404);
        }
        $zone = $mm[1];
        if ($m === 'GET') {
            return $ok(array_values(array_filter($this->zones[$zone], fn ($r) => (empty($q['type']) || $r['type'] === $q['type']) && (empty($q['name']) || $r['name'] === $q['name']))));
        }
        $body = $request->body() !== '' ? json_decode($request->body(), true) : [];
        if ($m === 'POST') {
            $r = ['id' => (string) Str::uuid(), 'ttl' => 1, ...$body];
            $this->zones[$zone][] = $r;

            return $ok($r);
        }
        $i = null;
        foreach ($this->zones[$zone] as $k => $r) {
            if ($r['id'] === ($mm[2] ?? null)) {
                $i = $k;
            }
        }
        if ($i === null) {
            return Http::response(['success' => false, 'errors' => [['code' => 81044, 'message' => 'Record not found']]], 404);
        }
        if ($m === 'PUT') {
            $this->zones[$zone][$i] = [...$this->zones[$zone][$i], ...$body];

            return $ok($this->zones[$zone][$i]);
        }
        if ($m === 'DELETE') {
            array_splice($this->zones[$zone], $i, 1);

            return $ok(['id' => $mm[2]]);
        }

        return Http::response(['success' => false, 'errors' => []], 405);
    }
}
