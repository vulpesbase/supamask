# Configuration reference

Pass an array to `Supamask::boot()`. Supamask recursively merges supplied values over its defaults.

## Top-level settings

| Key | Default | Description |
| --- | --- | --- |
| `ip_blocking.enabled` | `true` | Enables exact IP/CIDR and AntiRed IP checks. |
| `ip_blocking.antired` | `true` | Loads the bundled AntiRed IP dataset. |
| `ip_blocking.rules` | `[]` | Exact IPs or CIDR rules. |
| `bot_blocking.enabled` | `true` | Enables User-Agent bot checks. |
| `bot_blocking.antired` | `true` | Loads bundled AntiRed bot signatures. |
| `bot_blocking.signatures` | `[]` | Additional case-insensitive signatures. |
| `block_vpn` | `false` | Denies a provider-confirmed VPN. |
| `detect_isp` | `false` | Enables ASN/organization exclusions. |
| `isp_exclusions` | `[]` | Exact `AS<number>` values or organization names. |
| `block_referrers` | `false` | Enables referrer hostname blocking. |
| `referrer_blocklist` | `[]` | Blocked hostnames; subdomains match. |
| `block_missing_referrer` | `false` | Denies a missing/empty referrer. |
| `proxy.enabled` | `false` | Enables forwarded client-IP processing from trusted proxies. |
| `proxy.trusted` | `[]` | Trusted proxy IPs/CIDRs. Forwarded headers from all other peers are ignored. |
| `trusted_routes` | `[]` | Exact path and method pairs that bypass all Supamask security processing. |

## Trusted application routes

Configure each route and method explicitly:

```php
Supamask::boot([
    'trusted_routes' => [
        ['path' => '/service/webhook', 'methods' => ['POST']],
        ['path' => '/service/health', 'methods' => ['GET', 'HEAD']],
    ],
]);
```

Only these exact path/method pairs bypass the normal security pipeline. Methods are case-normalized to uppercase; a method not listed for a path is not trusted. Paths must be origin-form absolute paths beginning with one `/`. Matching removes only the query string, then compares the remaining path byte-for-byte. Trailing or repeated slashes are not normalized, percent-encoded bytes are not decoded, and malformed percent encodings do not match. Fragments, query strings, wildcards, dot segments, backslashes, absolute URLs, missing paths/methods, and malformed declarations are rejected with `InvalidArgumentException` when `Supamask::boot()` is called or a `Kernel` is constructed.

A matching request returns from `Supamask::boot()` without a response or termination so the application can process its original request. Supamask skips client-IP resolution and all IP, AntiRed, persistent storage, bot, IP-intelligence, referrer, challenge, and other middleware work for that request. No request header, cookie, body field, query parameter, referrer, user-agent, or forwarded path header can activate the bypass.

**Security boundary:** only configure a route as trusted when the consuming application performs its own authentication and authorization. Supamask bypasses its entire security pipeline for matching requests. A trusted route does not verify that a caller is a webhook provider; the application must authenticate the request, validate any shared secret or provider mechanism, validate the payload, and apply any required replay protection.

## Challenge settings

| Key | Default | Description |
| --- | --- | --- |
| `challenge.enabled` | `true` | Enables real challenge creation; when false, a challenge decision yields a plain `403 Challenge` response. |
| `challenge.ttl` | `300` | Pending challenge lifetime in seconds. |
| `challenge.verification_ttl` | `1800` | Verified-session lifetime in seconds. |
| `challenge.middleware.enabled` | `false` | Turns route challenge enforcement on. |
| `challenge.protection.enabled` | `false` | Enables route policy matching. |
| `challenge.protection.hosts` | `[]` | Included hosts; empty means any host. |
| `challenge.protection.paths` | `[]` | Included paths; empty means any path. |
| `challenge.protection.exclude_hosts` | `[]` | Host exclusions, evaluated first. |
| `challenge.protection.exclude_paths` | `[]` | Path exclusions, evaluated first. |
| `challenge.proof_of_work.enabled` | `true` | Adds server-verified PoW to created challenges. |
| `challenge.proof_of_work.difficulty` | `16` | Required leading zero bits. |
| `challenge.proof_of_work.ttl` | `300` | PoW lifetime in seconds. |
| `routing.root.behavior` | `allow` | Explicit root behavior: `allow` or `challenge`. |

Path matching normalizes query strings, duplicate separators, and trailing slashes. `/*` and subtree patterns are supported; host matching supports `*.example.test`.

## Disposable and entry settings

| Key | Default | Description |
| --- | --- | --- |
| `disposable.enabled` | `false` | Enables disposable-entry classification. |
| `disposable.slug_length` | `12` | Positive even hex slug length. |
| `disposable.ttl` | `900` | Entry lifetime in seconds. |
| `disposable.single_use` | `true` | Consumes the entry after successful verification. |
| `entry.enabled` | `false` | Enables direct/referred/seeded classification policy. |
| `entry.referrers` | `[]` | Referrers classified as referred traffic. |
| `entry.policy` | see below | Per-classification decision. |

Default `entry.policy` values are `direct: allow`, `referred: allow`, `seeded: challenge`, and `unknown: allow`. Each accepts `allow`, `challenge`, or `deny`.

## Response, intelligence, and logging settings

| Key | Default | Description |
| --- | --- | --- |
| `responses.deny.action` | `block` | `block` or `redirect`. |
| `responses.deny.status` | `403` | Blocking DENY status; accepts integer HTTP error statuses 400–599. Invalid values use 403. |
| `responses.deny.html_file` | `null` | Optional absolute path to a static HTML deny page. |
| `responses.deny.body` | `Access denied` | Legacy literal body, used when explicitly configured and no custom file is set. |
| `responses.deny.headers` | `[]` | Additional denial headers. |
| `responses.deny.redirect` | `null` | Required trusted URL for redirects. |
| `responses.deny.redirect_status` | `302` | A 3xx redirect status. |
| `ip_intelligence.provider` | `ipinfo` | Supported provider identifier. |
| `ip_intelligence.token` | `''` | Provider token/key; IPinfo may also use `SUPAMASK_IPINFO_TOKEN`, and ipapi.is may use `SUPAMASK_IPAPI_IS_KEY`. |
| `ip_intelligence.timeout` | `2` | Provider HTTP timeout in seconds. |
| `ip_intelligence.cache_ttl` | `3600` | Cache lifetime in seconds. |
| `ip_intelligence.cache_directory` | `null` | Use file cache when set; otherwise in-memory cache. |
| `ip_intelligence.skip_private` | `true` | Skips provider lookup for private/reserved IPs. |
| `ip_intelligence.fail_closed` | `false` | Denies an unavailable provider when true. |
| `logging.enabled` | `false` | Enables the file logger. |
| `logging.directory` | `storage/logs` | Directory containing `bouncer.log`. |
| `logging.base_path` | `null` | Base directory for a relative log directory. |
| `logging.include_query_string` | `false` | Includes query strings in logged URIs. |

See [security model](security-model.md) for precedence and [operations](operations.md) for credential and failure behavior.

## Custom denial page

Provide an absolute filesystem path to a readable regular file:

```php
Supamask::boot([
    'responses' => [
        'deny' => [
            'status' => 403,
            'html_file' => dirname(__DIR__) . '/pages/denied.html',
        ],
    ],
]);
```

Supamask reads the file as static text. It never includes, evaluates, or renders it as PHP. Windows paths may use a drive prefix such as `C:\\app\\pages\\denied.html` or a UNC path; POSIX systems use paths beginning with `/`. Relative paths and unavailable, unreadable, non-regular, or malformed path values use Supamask's built-in neutral HTML fallback. A valid configured status is retained when that fallback is used. Invalid status values—including numeric strings, non-integers, values below 400, or values above 599—fall back to 403.

Without a custom file or an explicitly configured legacy `body`, the built-in fallback is used. Empty custom HTML files are served as empty documents. Supamask adds `Content-Type: text/html; charset=UTF-8`, `Cache-Control: no-store`, and `X-Content-Type-Options: nosniff` to blocking DENY responses, preserving unrelated safe application headers. Redirect DENY responses retain their existing redirect behavior. The page changes presentation only; it does not change the security decision. Ensure the PHP process can read the file and its parent directories. Supamask does not expose the configured path or filesystem errors in the response.

## Trusted proxies and client IPs

By default Supamask uses PHP's `REMOTE_ADDR`. To use `Forwarded`,
`X-Forwarded-For`, or `X-Real-IP`, explicitly enable the resolver and name the
addresses that connect directly to PHP:

```php
'proxy' => [
    'enabled' => true,
    'trusted' => ['10.0.0.0/8', '2001:db8:1::/64'],
],
```

For a trusted peer, Supamask walks the forwarded chain from right to left and
uses the first non-trusted address. This supports stacked CDN/load-balancer
deployments while rejecting spoofed forwarded headers from direct clients.
