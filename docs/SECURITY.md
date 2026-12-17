# Security

## Table of contents

- [Scope](#scope)
- [Attack surface](#attack-surface)
- [Threat model](#threat-model)
- [Mitigations](#mitigations)
- [Blocked address ranges](#blocked-address-ranges)
- [What the caller must still do](#what-the-caller-must-still-do)
- [Secrets and cryptography](#secrets-and-cryptography)
- [Logging](#logging)
- [Dependencies and updates](#dependencies-and-updates)
- [Permissions and exposure](#permissions-and-exposure)
- [Reporting](#reporting)
- [Release security checklist (12.4.1)](#release-security-checklist-1241)
- [AI security audit](#ai-security-audit)
  - [2026-10-26 re-audit](#2026-10-26-re-audit)
  - [2026-09-18 audit](#2026-09-18-audit)

## Scope

This bundle decides whether an outbound `http` or `https` URL is safe to open. It does not send the request, terminate TLS, follow redirects, or store credentials.

## Attack surface

- The URL string passed to `OutboundUrlGuard` (often a webhook or callback chosen by a user), in particular its host: trailing dots, non-ASCII (IDNA) spellings, percent signs, IPv6 zone IDs, and IPv6 forms that embed an IPv4 address.
- Bundle config: `allow_private`, `allow_private_resolver`, `resolve_dns`, `dns_timeout`, `php_binary`, `dns_lookup`.
- The host `HostnameDnsLookupInterface` service, when `dns_lookup` is configured (it supplies the DNS answers).
- The host `AllowPrivateResolverInterface` service, when configured (its answer switches private targets on for `RuntimeOutboundUrlGuard` / `OutboundUrlGuardFactory`).
- DNS answers for hostnames when `resolve_dns` is true.
- The DNS child process: up to three short-lived PHP CLI processes per check (A, AAAA, and the `gethostbynamel` fallback), each started with the hostname as an argument after `--`.
- No HTTP routes, forms, CLI commands, or admin UI.

## Threat model

| Threat | Risk |
| --- | --- |
| SSRF to loopback, RFC1918, or link-local | High if a user-controlled URL is fetched |
| Cloud metadata (`169.254.169.254`, Alibaba `100.100.100.200`, AWS IPv6 `fd00:ec2::254`, `fe80::/10`) including decimal, octal, hex, shorthand (`169.254.43518`), IPv4-mapped, and NAT64 forms | High |
| DNS rebinding after a check | High if the TCP connection is not pinned |
| Pin bypass through a host spelling the client keeps but the pin does not cover (`evil.test.`) | High (fixed in 2026-10-26 audit, M1) |
| Disguised literals the client normalises (fullwidth digits, IPv6 zone IDs, percent-encoding) | Medium with `resolve_dns: false` |
| Option injection into the DNS child (`-h` as a hostname) | Low: escaped the `dns_timeout` bound |
| Resource use: PHP child processes per check | Medium if URL submissions are not rate-limited |
| Redirect to a second host | High if `max_redirects` is left at the client default |
| Resolver hang | Medium under FrankenPHP / FPM (one stuck DNS call pins a worker) |
| XSS, CSRF, SQL injection, path traversal, deserialization | Not applicable: no HTML, no database, no file paths from the URL |

## Mitigations

- Schemes other than `http` and `https` are invalid.
- Private, reserved, and blocked hostnames are rejected unless `allow_private` is true. "Private" means every address PHP's filter flags reject (`FILTER_FLAG_NO_PRIV_RANGE`, `FILTER_FLAG_NO_RES_RANGE`, `FILTER_FLAG_GLOBAL_RANGE`: not globally reachable per RFC 6890) plus every subnet of Symfony's `IpUtils::PRIVATE_SUBNETS` merged with the bundle minimum list. See [Blocked address ranges](#blocked-address-ranges).
- IPv4 literals are normalized the way curl and `inet_aton()` read them (`127.1`, `0177.0.0.1`, `0x7f.0.0.1`, `2130706433`) before they are classified. The IPv4 embedded in IPv4-mapped (`::ffff:0:0/96`), NAT64 (`64:ff9b::/96`) and 6to4 (`2002::/16`) IPv6 is classified as that IPv4, for literals and DNS answers alike.
- The host is classified the way Symfony HttpClient will send it: non-ASCII hosts are mapped with IDNA UTS46 (same flags as HttpClient), so `１２７.０.０.１` is `127.0.0.1`. Without ext-intl or `symfony/polyfill-intl-idn`, non-ASCII hosts are rejected (HttpClient refuses them too). Hosts containing `%` (percent-encoding, IPv6 zone IDs such as `[fe80::1%25eth0]`), spaces, or control characters are rejected.
- Hostnames must be valid syntax before any lookup: letters, digits, hyphens, underscores; labels of 1-63 characters that do not start or end with `-`; at most 253 characters; one optional trailing dot.
- The DNS pin is emitted for both `host` and `host.`, because HttpClient keeps a trailing dot in the request host and matches `resolve` keys exactly.
- Cloud metadata literals and names stay blocked in both modes. With `resolve_dns: true`, DNS answers pointing at metadata are rejected in both modes too; with `allow_private: true` the host is still resolved and the first answer pinned.
- DNS answers that include any private, reserved, or metadata address fail closed. A public answer is pinned (IPv4 preferred) and returned as HttpClient `resolve`.
- `dns_timeout` (default 2 seconds) stops the DNS child process when the deadline expires. The worker does not call `ini_set()`. The child is the PHP CLI found by `PhpExecutableFinder` (or `php_binary`) and receives the hostname after `--`, so it is never parsed as a CLI option; when none is usable, the lookup runs in-process and is bounded only by the system resolver timeouts.
- `allow_private_resolver` only replaces the private-network switch. Metadata checks run before it is consulted, so a resolver returning true never unblocks metadata. The resolver is read on every call: there is no cached value that outlives a request in worker mode.
- `dns_lookup` (default `null` = the bundled lookup) only replaces where DNS answers come from. Only answers that are real IP addresses (`FILTER_VALIDATE_IP`) are kept: host names, inet_aton forms, bracketed literals and non-strings are dropped in both `allow_private` modes, so a non-IP string can never become the pin (IL-L1). Each kept answer is reduced to its canonical IP (the IPv4 inside IPv4-mapped, NAT64 and 6to4 addresses), goes through the same private, reserved and metadata checks, and that canonical IP is what gets pinned. A lookup with no usable answer, or one that throws, fails closed with an `unsafe` "could not be resolved" decision (`inspect()` never throws, IL-I1). A service whose class does not implement `HostnameDnsLookupInterface` fails the container compile (IL-I2). URL-literal checks never consult the lookup, so a custom lookup cannot allow a private or metadata target nor switch the guard off. It is a test seam: a production lookup is trusted host code and owns its own timeout (`dns_timeout` applies to the bundled lookup only).
- Defaults are deny-private and resolve-dns. Unknown config keys fail container compilation.

## Blocked address ranges

`PrivateNetworkTarget::isBlockedIp()` blocks an address when either check matches:

1. PHP's `filter_var()` with `FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE | FILTER_FLAG_GLOBAL_RANGE` rejects it.
2. It lies in a subnet of `PrivateNetworkTarget::blockedSubnets()`: `PrivateNetworkTarget::MINIMUM_BLOCKED_SUBNETS`
   merged with `Symfony\Component\HttpFoundation\IpUtils::PRIVATE_SUBNETS` (normalised, without duplicates).

Ranges a later Symfony release adds to `IpUtils::PRIVATE_SUBNETS` are blocked as soon as the host updates Symfony. The
minimum list is a superset of the Symfony 8.2 constant, so hosts on Symfony 7.4 or 8.1 (whose constant lacks
`192.0.0.0/24`, `192.88.99.0/24`, `224.0.0.0/4`, `100::/64` and `ff00::/8`) get the same protection. The bundle does
its own CIDR match and never calls `IpUtils::checkIp()`, whose static result cache would grow in a kept-alive worker.

Addresses are classified on their canonical form: inet_aton spellings (`127.1`, `0x7f.0.0.1`, `2130706433`) become
dotted IPv4, and the IPv4 embedded in IPv4-mapped (`::ffff:0:0/96`), NAT64 (`64:ff9b::/96`) and 6to4 (`2002::/16`)
addresses is classified as that IPv4. `2002:c058:6301::1` is blocked (it embeds `192.88.99.1`), `2002:808:808::1`
is not (it embeds `8.8.8.8`).

| Range | Purpose | Symfony 7.4 / 8.1 | Symfony 8.2 | PHP filter flags |
| --- | --- | :---: | :---: | :---: |
| `0.0.0.0/8` | "This network" (RFC 791) | yes | yes | yes |
| `10.0.0.0/8` | Private use (RFC 1918) | yes | yes | yes |
| `100.64.0.0/10` | Shared address space, CGNAT (RFC 6598) | yes | yes | yes |
| `127.0.0.0/8` | Loopback | yes | yes | yes |
| `169.254.0.0/16` | Link-local (RFC 3927) | yes | yes | yes |
| `172.16.0.0/12` | Private use (RFC 1918) | yes | yes | yes |
| `192.0.0.0/24` | IETF protocol assignments (RFC 6890) | no | yes | yes |
| `192.0.2.0/24` | Documentation (RFC 5737) | yes | yes | yes |
| `192.88.99.0/24` | 6to4 relay anycast (RFC 3068, deprecated by RFC 7526) | no | yes | **no** |
| `192.168.0.0/16` | Private use (RFC 1918) | yes | yes | yes |
| `198.18.0.0/15` | Benchmarking (RFC 2544) | yes | yes | yes |
| `198.51.100.0/24` | Documentation (RFC 5737) | yes | yes | yes |
| `203.0.113.0/24` | Documentation (RFC 5737) | yes | yes | yes |
| `224.0.0.0/4` | Multicast (RFC 5771) | no | yes | no |
| `240.0.0.0/4` | Reserved, limited broadcast | yes | yes | yes |
| `::/128` | Unspecified | yes | yes | yes |
| `::1/128` | Loopback | yes | yes | yes |
| `::/96` | IPv4-compatible, deprecated (RFC 4291) | yes | yes | **partly** |
| `::ffff:0:0:0/96` | IPv4-translated (RFC 2765) | no | no | **no** |
| `::ffff:0:0/96` | IPv4-mapped: embedded IPv4 decides | yes | yes | n/a |
| `64:ff9b::/96` | NAT64 well-known prefix: embedded IPv4 decides | yes | yes | n/a |
| `64:ff9b:1::/48` | NAT64 local-use (RFC 8215) | yes | yes | no |
| `100::/64` | Discard-only (RFC 6666) | no | yes | yes |
| `100:0:0:1::/64` | Dummy prefix (RFC 9780) | no | no | **no** |
| `2001::/23` | IETF protocol assignments (RFC 2928) | no | no | yes |
| `2001::/32` | Teredo (RFC 4380) | yes | yes | yes |
| `2001:2::/48` | Benchmarking (RFC 5180) | yes | yes | yes |
| `2001:db8::/32` | Documentation (RFC 3849) | yes | yes | yes |
| `2002::/16` | 6to4: embedded IPv4 decides | yes | yes | n/a |
| `3fff::/20` | Documentation (RFC 9637) | no | no | **no** |
| `5f00::/16` | SRv6 SIDs (RFC 9602) | no | no | **no** |
| `fc00::/7` | Unique local (RFC 4193) | yes | yes | yes |
| `fe80::/10` | Link-local | yes | yes | yes |
| `fec0::/10` | Site-local, deprecated (RFC 3879) | yes | yes | no |
| `ff00::/8` | Multicast | no | yes | no |

Every row is in `MINIMUM_BLOCKED_SUBNETS`. "PHP filter flags" shows which ranges the filter flags alone reject. The
bold rows were let through before 1.6.0: `192.88.99.0/24`, `100:0:0:1::/64`, `3fff::/20`, `5f00::/16`, and `::/96`
written in hexadecimal (`::7f00:1`; the flags only reject the dotted spelling `::127.0.0.1`), and IPv4-translated
`::ffff:0:a9fe:a9fe`. The other "no" rows
were already refused by explicit checks. Globally reachable special-purpose ranges stay valid: AS112
`192.31.196.0/24` and `192.175.48.0/24`, and AMT `192.52.193.0/24`. Inside `2001::/23`, the flags already refused the
reachable sub-ranges (`2001:3::/32`, `2001:4:112::/48`, `2001:20::/28`, `2001:30::/28`) before 1.6.0; that is
unchanged.

Cloud metadata (`169.254.0.0/16`, `100.100.100.200`, `fd00:ec2::254`, `fe80::/10`) is a separate check that stays
blocked when `allow_private` is true.

## What the caller must still do

- Pass `max_redirects: 0` (or re-check every redirect). The pin applies to the first host only.
- Apply the pin: pass `httpClientOptions()` to Symfony HttpClient. If you read `pinHost` / `pinIp` to configure another client (Guzzle, raw curl, a proxy), pin every spelling of the host that client will use (at least `host` and `host.`). Other clients may parse URLs differently from PHP `parse_url()` and Symfony HttpClient (IDNA, backslashes, userinfo); hand them the exact URL string the guard accepted, never a re-built one.
- Do not send guarded requests through a forward proxy. With `http_proxy` / `https_proxy` / `all_proxy` in the environment or the HttpClient `proxy` option, the pin only applies to the proxy connection and the proxy resolves the target itself (for HTTPS through `CONNECT` too), so DNS rebinding is possible again. Set `proxy: ''` / `no_proxy` for these requests, or enforce the same egress policy at the proxy.
- Rate-limit URL submissions. With `resolve_dns: true`, each check can start up to three PHP CLI child processes (A, AAAA, and the `gethostbynamel` fallback), each bounded by `dns_timeout`.
- Do not enable `allow_private` for URLs chosen by untrusted users.
- Leave `dns_lookup` unset outside tests. A host lookup that returns attacker-chosen public addresses changes where the request goes (the pin follows its answer); back it with a real resolver, never with request input.
- Treat `allow_private: true` as an operator opt-in. The same applies to an `allow_private_resolver` service: back it with an admin-only setting, never with request input.
- With `resolve_dns: false` hostnames are not looked up, so a hostname whose DNS answer is a metadata or private address is **not** detected. Use it only for trusted names (Docker service names) and keep the HTTP client from reaching metadata at the network layer.
- Set HTTP connect/total timeouts and a response size limit on the HTTP client. This bundle does not open the connection.
- Keep PHP `max_execution_time` and the reverse-proxy write timeout strictly above `dns_timeout`.

## Secrets and cryptography

The bundle does not implement cryptography and does not embed secrets. Do not put tokens in committed config.

## Logging

The guard does not log the URL, the host, or DNS answers. Those values can contain credentials in the userinfo or query string. There is no `error_log` / `dump` on the decision path. Integrators should not add request logging of the raw URL at info level.

## Dependencies and updates

Runtime dependencies are Symfony components only. `composer audit --locked` runs in CI. Security updates are applied with Dependabot (Composer and GitHub Actions groups) and shipped as patch or minor releases.

## Permissions and exposure

No endpoints are registered. The public services are `OutboundUrlGuard`, `OutboundUrlGuardFactory` and `RuntimeOutboundUrlGuard`. Access control is the host application's.

## Reporting

Report vulnerabilities to **hectorfranco@nowo.tech**. Do not open a public issue for an unfixed bypass. See also [.github/SECURITY.md](../.github/SECURITY.md).

## Release security checklist (12.4.1)

Confirm before each tag:

| Item | Status |
| --- | --- |
| `docs/SECURITY.md` and `.github/SECURITY.md` exist and stay in English | Required |
| `.env` is gitignored; no secrets in the tree | Required |
| Flex recipe defaults are safe (`allow_private: false`) | Required |
| URL input is validated; no HTML output to escape | Required |
| `composer audit` reviewed in CI | Required |
| No secret logging | Required |
| No custom cryptography | N/A |
| No public endpoints | N/A |
| `dns_timeout` limits resolver wait (DoS) | Required |
| FrankenPHP worker (`reset_kernel: false`) audit | Pass, 2026-09-24. See [FRANKENPHP-WORKER-AUDIT.md](FRANKENPHP-WORKER-AUDIT.md). |
| AI security audit (REQ-SEC-004) | Pass (good), 2026-10-26 re-audit (fix verification, Low). Overall risk Low after fixes. One Medium (M1) and four Low findings fixed in the next release; no open findings. |

## AI security audit

### 2026-10-26 re-audit

Static re-audit of `src/` on **2026-10-26** (v1.2.1, `3d6d2cb`). All findings were verified against the code and fixed in the next release, each with a regression test.

| ID | Severity | Finding | Fix |
| --- | --- | --- | --- |
| M1 | Medium | The trailing dot was stripped before pinning, but HttpClient keeps it in the request host and matches `resolve` keys exactly: `http://rebind.attacker.tld./` missed the pin and was re-resolved (DNS rebinding) on the default config. | `httpClientOptions()` pins `host` and `host.`; hosts with more than one trailing dot are rejected. |
| L1 | Low | CGNAT `100.64.0.0/10`, multicast, benchmarking, documentation and other RFC 6890 non-global ranges were allowed with `allow_private: false`; an AAAA answer such as `::ffff:127.0.0.1` passed as well. | `FILTER_FLAG_GLOBAL_RANGE` plus explicit multicast / site-local / local-use NAT64 checks, on the canonical (embedded IPv4) address. |
| L2 | Low | The DNS child ran `php -r CODE <host> <type>` without `--`: a host starting with `-` was parsed as a PHP CLI option, and a failing child fell back to the in-process lookup that `dns_timeout` does not bound. | `--` before the arguments; invalid hostname syntax is rejected before any lookup. |
| L3 | Low | AWS IPv6 metadata `fd00:ec2::254` was not treated as metadata, so it passed with `allow_private: true` or a resolver returning true. | Added to the metadata set (blocked in every mode); NAT64 `64:ff9b::/96` and 6to4 are unwrapped to the embedded IPv4. |
| L4 | Low | With `resolve_dns: false`, `http://１２７.０.０.１/` (UTS46 maps it to `127.0.0.1`) and `http://[fe80::1%25eth0]/` were accepted as hostnames. | Hosts are IDNA/UTS46-mapped before classification (rejected when no IDNA implementation is available); `%` is rejected. |

Residuals (caller duties): set `max_redirects: 0` and apply the pin; no forward proxy for guarded requests; rate-limit URL submissions (up to three PHP child processes per check); parser differences with non-Symfony clients (see [What the caller must still do](#what-the-caller-must-still-do)).

### 2026-09-18 audit

Static review of `src/`, the Flex recipe, and these security docs on **2026-09-18**.

- **Grade:** Pass (good)
- **Risk:** Low
- **Method:** Cursor agent static pass (full package)
- **Residuals:** none in package code. Callers must still set `max_redirects` to 0 and use the DNS pin. That duty is documented above; it is not an open finding in this package.

The monorepo report `BUNDLES_SECURITY_ANALYSIS.md` records the same grade.
