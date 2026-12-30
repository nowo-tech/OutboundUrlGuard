# Baseline specification — Outbound URL Guard

**Package:** `nowo-tech/outbound-url-guard-bundle`  
**Status:** Implemented (1.0.1)  
**Last updated:** 2026-09-24  
**Integrator specification:** [`docs/SPEC-DRIVEN-DEVELOPMENT.md`](../../docs/SPEC-DRIVEN-DEVELOPMENT.md) (integrator docs: [installation](../../docs/INSTALLATION.md), [configuration](../../docs/CONFIGURATION.md), [usage](../../docs/USAGE.md))

## Product summary

Before an application opens an outbound `http` or `https` URL, this bundle rejects private networks and cloud metadata. Hostnames can be resolved once and pinned so a later DNS answer cannot steer the TCP connection. The bundle does not send the request.

Config root: `nowo_outbound_url_guard`. Main surface: `OutboundUrlGuard`; runtime private-URL switch: `RuntimeOutboundUrlGuard` (see [002-runtime-allow-private](../002-runtime-allow-private/spec.md)).

## User scenarios

### US-01 — Block a stored webhook that points at metadata (P1)

- **Given** `allow_private` is true or false
- **When** the caller inspects `http://169.254.169.254/latest/meta-data` or `http://2852039166/latest/meta-data`
- **Then** the decision is unsafe

### US-02 — Allow a Docker hub name (P2)

- **Given** `resolve_dns` is false
- **When** the caller inspects `http://mercure/.well-known/mercure`
- **Then** the decision is valid and no DNS lookup runs
- **And** a literal private IP is still unsafe

### US-03 — Pin a public hostname (P1)

- **Given** DNS returns `1.1.1.1` and no private address
- **When** the caller asks for `httpClientOptions()`
- **Then** the options contain `resolve[host] = 1.1.1.1` (IPv4 preferred when both families are public)

### US-04 — Bound DNS (P2)

- **Given** `dns_timeout` is `2`
- **When** a lookup runs
- **Then** the lookup child process is stopped if it is still running after 2 seconds

## Scope

### In scope

- Scheme allow-list `http` / `https`
- Private, reserved, and blocked hostnames
- Cloud metadata, including decimal, hex, and IPv4-mapped IPv6
- Optional DNS pin and `dns_timeout`
- Symfony config tree with safe defaults

### Explicit non-goals

- Performing the HTTP request
- Following redirects
- TLS verification policy
- Admin UI, translations, Twig, database

## Functional requirements

### Bundle and dependency injection

- **FR-BUNDLE-001**: `NowoOutboundUrlGuardBundle` exposes `NowoOutboundUrlGuardExtension`.
- **FR-DI-001**: The extension loads `services.yaml`, processes the config tree, and publishes `allow_private`, `resolve_dns`, and `dns_timeout`.
- **FR-DI-002**: Unknown configuration keys fail compilation. Defaults deny private URLs and enable DNS with a 2 second timeout.
- **FR-DI-003**: `DnsLookupClassPass` fails the container compile when `dns_lookup` names a service whose class does not implement `HostnameDnsLookupInterface` (a factory-built service without a resolvable class is left to the constructor type check).

### Decision

- **FR-DECISION-001**: `OutboundUrlResult` is the closed set `valid` / `invalid` / `unsafe`.
- **FR-DECISION-002**: `OutboundUrlDecision` carries the result, a message, and an optional pin. `httpClientOptions()` returns `resolve` only when both pin fields are set.
- **FR-DECISION-003**: `UnsafeOutboundUrlException` is an `InvalidArgumentException` thrown by `assertSafe()` and `httpClientOptions()`.

### Guard policy

- **FR-PORT-001**: `OutboundUrlGuardInterface` is the guard as a port (1.5). The container alias points at `RuntimeOutboundUrlGuard`, which answers like `OutboundUrlGuard` with the bundle configuration; adapters type-hint the interface.
- **FR-GUARD-001**: Empty values and non-http(s) URLs are invalid.
- **FR-GUARD-002**: Cloud metadata hosts and IPs are unsafe even when private URLs are allowed.
- **FR-GUARD-003**: With `allow_private`, other targets are valid and DNS is skipped.
- **FR-GUARD-004**: Blocked hostnames and private/reserved IPs are unsafe when private URLs are not allowed.
- **FR-GUARD-005**: With `resolve_dns` false, a non-literal hostname that is not blocked is valid without DNS.
- **FR-GUARD-006**: DNS that returns any blocked address is unsafe. A public answer is pinned, IPv4 preferred. No answer is unsafe.

### DNS and network

- **FR-DNS-001**: `HostnameDnsLookup` runs `dns_get_record` and `gethostbynamel` in a child PHP process with `dns_timeout` (`setTimeout` and `setIdleTimeout`) and stops the process on expiry. The class stays extensible for tests. The worker does not call `ini_set()`.
- **FR-DNS-002**: `HostnameDnsLookupInterface` is the DNS port. Implementations only supply addresses; the guard classifies every answer (private, reserved, metadata) before it pins one, so a custom lookup (`dns_lookup`) cannot allow a private target or switch the guard off.
- **FR-NET-001**: `PrivateNetworkTarget` canonicalizes dotted IPv4, IPv6, IPv4-mapped IPv6, and decimal/hex 32-bit hosts before private and metadata checks.

### FrankenPHP worker (`reset_kernel: false`)

- **FR-WORKER-001**: Shared services hold no per-request mutable state. `OutboundUrlGuard` is `readonly`; `HostnameDnsLookup` only stores the immutable timeout. No `kernel.reset` hook is required.
- **FR-WORKER-002**: No static mutable properties, static locals, `putenv`, persistent `ini_set`, superglobal writes, or request-scoped captures on the decision path.
- **FR-WORKER-003**: DNS lookups never cache pins on the service. Each call creates a short-lived Process and discards it.
- **FR-WORKER-004**: PHPStan includes FrankenPHP `ruleset-classic`, `ruleset-worker-strict`, and `ruleset-hardening` with zero errors.

## Key entities

- **`OutboundUrlDecision`**: the result of inspecting one URL (`OutboundUrlResult`, a message and, when resolved, the DNS pin).
- **`HostnameDnsLookupInterface`**: the port that supplies the addresses of a hostname.

## Assumptions

- The caller sends the request itself, applies the returned `resolve` option and does not follow redirects without inspecting the new URL.
- The `dns_timeout` bound needs a PHP CLI child process. Without one (`php_binary` empty, no CLI found or the process cannot run), lookups run in-process with no deadline.

## Success criteria

- **SC-001**: Every production file under `src/` is listed in `code-inventory.md` (**17/17**, `git ls-files src`).
- **SC-002**: `make test` covers the FR-* paths above.
- **SC-003**: PHP statement coverage stays at 100% (`make test-coverage`).

## Validation commands

```bash
make test
make phpstan
make test-coverage
```
