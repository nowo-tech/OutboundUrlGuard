# Configuration

## Table of contents

- [Runtime settings (REQ-RUNTIME-004)](#runtime-settings-req-runtime-004)
- [Runtime private-URL switch](#runtime-private-url-switch)
- [Fixed DNS answers in tests](#fixed-dns-answers-in-tests)
- [Timeout hierarchy (FrankenPHP / FPM)](#timeout-hierarchy-frankenphp--fpm)

```yaml
nowo_outbound_url_guard:
    allow_private: false
    allow_private_resolver: ~
    resolve_dns: true
    dns_timeout: 2
    php_binary: ~
    dns_lookup: ~
```

| Key | Default | Meaning |
| --- | --- | --- |
| `allow_private` | `false` | Permit loopback, RFC1918, and names such as `localhost`. Cloud metadata stays blocked: literal addresses always, and DNS answers when `resolve_dns` is true (the hostname is still resolved and the first answer is pinned). |
| `allow_private_resolver` | `null` | Service id (optional leading `@`) of an `AllowPrivateResolverInterface`. `OutboundUrlGuardFactory` and `RuntimeOutboundUrlGuard` call its `allowPrivate()` on every check. `null` uses the static `allow_private` value. `OutboundUrlGuard` ignores it. Cloud metadata stays blocked whatever it returns. |
| `resolve_dns` | `true` | Resolve hostnames and pin the first public address. Set `false` for Docker service names (`mercure`, `php`) that must stay valid without a public DNS record. With `false`, hostnames are not looked up, so a name whose DNS points at a metadata or private address is **not** detected; only literal addresses and known metadata names are checked. |
| `dns_timeout` | `2` | Seconds allowed for one DNS lookup. The lookup runs in a child PHP CLI process that is stopped when the deadline expires. Minimum `0.1`. |
| `php_binary` | `null` | PHP CLI used for the DNS child process. `null` auto-detects it with Symfony `PhpExecutableFinder` (`PHP_BINARY` is the server binary under php-fpm or FrankenPHP, not the CLI). `''` disables the child process. When no CLI is found, or the binary cannot run the lookup, DNS runs in-process: it works, but is only bounded by the system resolver timeouts (`/etc/resolv.conf`), not by `dns_timeout`. |
| `dns_lookup` | `null` | Service id (optional leading `@`) of a `Nowo\OutboundUrlGuardBundle\Dns\HostnameDnsLookupInterface`. Every guard the bundle registers (`OutboundUrlGuard`, `OutboundUrlGuardFactory`, `RuntimeOutboundUrlGuard`) gets its DNS answers from it. `null` uses the bundled `HostnameDnsLookup` (`dns_timeout`, `php_binary`); a custom lookup owns its own timeout. It only supplies answers: the guard still classifies each one, so private, reserved and metadata answers are rejected as before and the guard cannot be switched off this way. Meant for tests with fixed answers. |

Each call can override the boolean defaults:

```php
$guard->inspect($url, allowPrivate: true, resolveDns: false);
```

## Runtime settings (REQ-RUNTIME-004)

No setting of this bundle can be stored in the database: every key is a security control or wiring that must be fixed before any database read. The one value that hosts legitimately switch at runtime, "allow private URLs", already has its own hook: `allow_private_resolver` (see [Runtime private-URL switch](#runtime-private-url-switch)), which the host may back with its own setting store.

| Key | Type | Default | Secret | Env-only | Why env-only |
| --- | --- | --- | --- | --- | --- |
| `allow_private` | bool | `false` | no | yes | **security control**: opens loopback and RFC1918 targets (SSRF surface); hosts that need a runtime switch use `allow_private_resolver` |
| `allow_private_resolver` | string\|null | `null` (the static `allow_private` value) | no | yes | compile-time wiring: service id, fixed when the container is built |
| `resolve_dns` | bool | `true` | no | yes | **security control**: turning it off stops detection of hostnames that resolve to private or metadata addresses |
| `dns_timeout` | float (≥ 0.1, s) | `2.0` | no | yes | **security control** and resource limit: bounds the DNS child process; a stored value could stall every outbound check |
| `php_binary` | string\|null | `null` (auto-detected) | no | yes | **security control**: which program runs the DNS child process |
| `dns_lookup` | string\|null | `null` (the bundled `HostnameDnsLookup`) | no | yes | compile-time wiring: service id, fixed when the container is built; meant for tests |

**Named exception (REQ-RUNTIME-004 rule 6):** a host can already change "allow private URLs" at runtime through an
`AllowPrivateResolverInterface`, so this one control stays switchable. It fails closed: the bundle catches nothing from
the resolver, so when the resolver throws, the check throws too and no URL is accepted. Return `false` when your stored
value is missing or invalid. Whatever the resolver returns, cloud metadata stays blocked within the limits described for
`allow_private` and `resolve_dns`. It is the only exception of this bundle.

The bundle owns no secret and stores nothing.

## Runtime private-URL switch

When "allow private URLs" is an operator setting, implement the resolver on the service that reads it:

```php
use Nowo\OutboundUrlGuardBundle\Guard\AllowPrivateResolverInterface;

final class OpsSettings implements AllowPrivateResolverInterface
{
    public function allowPrivate(): bool
    {
        return $this->allowPrivateUrls(); // read per call, no cross-request cache
    }
}
```

```yaml
nowo_outbound_url_guard:
    allow_private_resolver: App\Settings\OpsSettings
```

Then inject `RuntimeOutboundUrlGuard` (or `OutboundUrlGuardFactory`). See [Usage](USAGE.md#runtime-private-url-switch).

## Fixed DNS answers in tests

Tests that point webhooks at reserved names (`hooks.example.test`) need an answer without a real resolver. Implement the lookup and set `dns_lookup` in `when@test` only:

```php
use Nowo\OutboundUrlGuardBundle\Dns\HostnameDnsLookupInterface;

final class TestDnsLookup implements HostnameDnsLookupInterface
{
    public function dnsGetRecord(string $hostname, int $type): array|false
    {
        return DNS_A === $type && str_ends_with($hostname, '.test')
            ? [['host' => $hostname, 'type' => 'A', 'ip' => '127.0.0.1']]
            : [];
    }

    public function hostByNameL(string $hostname): array|false
    {
        return false;
    }
}
```

```yaml
when@test:
    services:
        App\Tests\Support\TestDnsLookup: ~
    nowo_outbound_url_guard:
        allow_private: true # the answer above is loopback; metadata stays blocked
        dns_lookup: App\Tests\Support\TestDnsLookup
```

A subclass of `HostnameDnsLookup` also works (it implements the interface). Autowiring `HostnameDnsLookupInterface` returns the configured lookup.

## Timeout hierarchy (FrankenPHP / FPM)

DNS is the only blocking call in this bundle. It runs in a short-lived PHP CLI child process (see `php_binary`; without a CLI it runs in-process and falls back to the resolver's own timeouts). This bundle does not open an HTTP connection.

| Layer | This package |
| --- | --- |
| Operation | `dns_timeout` (default 2 seconds) on the DNS child process |
| PHP `max_execution_time` | Must be **greater** than `dns_timeout` |
| Reverse proxy / Caddy write timeout | Must be **greater** than PHP, in the host application |

This repository does not ship a FrankenPHP demo. Host applications that run the guard inside a worker should keep `dns_timeout` below PHP and the proxy write timeout. Raise those outer deadlines in the same change if you raise `dns_timeout`.

With FrankenPHP worker mode and `reset_kernel: false`, no bundle-specific reset is required: services are immutable and DNS pins are not cached. Details: [FRANKENPHP-WORKER-AUDIT.md](FRANKENPHP-WORKER-AUDIT.md).

A lookup that returns no address is rejected (`Outbound URL host could not be resolved`). The bundle does not retry.
