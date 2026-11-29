# Blocked subnets follow the framework list

**Package:** `nowo-tech/outbound-url-guard-bundle`  
**Status:** Implemented (1.6.0)  
**Last updated:** 2026-11-29  
**Origin:** host request 2026-11-29 (refuse `192.88.99.0/24`, follow `IpUtils::PRIVATE_SUBNETS`)

## Problem

`PrivateNetworkTarget::isBlockedIp()` classified addresses with PHP's filter flags plus a few hand-written checks
(multicast, `fec0::/10`, `64:ff9b:1::/48`). PHP lets the deprecated 6to4 relay anycast prefix `192.88.99.0/24` through,
while Symfony 8.2's `IpUtils::PRIVATE_SUBNETS` (used by `NoPrivateNetworkHttpClient`) refuses it. Ranges Symfony adds
later should apply without a bundle release, and hosts on Symfony 7.4 / 8.1 (whose constant lacks the 8.2 ranges)
must be protected the same way.

## User scenarios

### US-01 — Relay prefix refused

- **Given** the default config (`allow_private: false`)
- **When** the caller inspects `https://192.88.99.1/hook`, `https://[::ffff:192.88.99.1]/hook` or `https://[2002:c058:6301::1]/hook`
- **Then** the decision is unsafe

### US-02 — Older Symfony

- **Given** a host on Symfony 7.4 or 8.1
- **When** it inspects an address in a range only Symfony 8.2 lists (`192.0.0.0/24`, `192.88.99.0/24`, `224.0.0.0/4`, `100::/64`, `ff00::/8`)
- **Then** the decision is unsafe (the bundle minimum list covers it)

### US-03 — Future framework range

- **Given** a Symfony release that adds a range to `IpUtils::PRIVATE_SUBNETS`
- **When** the host updates Symfony only
- **Then** addresses in that range are refused

### US-04 — Public addresses unchanged

- **Given** a globally reachable address (`8.8.8.8`, `2606:4700::1111`, `192.31.196.1`, `2002:808:808::1`)
- **Then** it stays valid

## Functional requirements

- **FR-SUB-001**: `PrivateNetworkTarget::MINIMUM_BLOCKED_SUBNETS` lists the bundle minimum: every Symfony 8.2 `IpUtils::PRIVATE_SUBNETS` entry plus `2001::/23`, `100:0:0:1::/64`, `3fff::/20` and `5f00::/16`.
- **FR-SUB-002**: `PrivateNetworkTarget::blockedSubnets(array $frameworkSubnets = IpUtils::PRIVATE_SUBNETS): list<string>` merges the minimum with the framework list, normalised (`inet_ntop` address, prefix length), without duplicates; invalid entries are ignored and a bare address is a `/32` or `/128`.
- **FR-SUB-003**: `isBlockedIp()` blocks an address when PHP's filter flags (`FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE | FILTER_FLAG_GLOBAL_RANGE`) reject it or when its canonical form lies in a merged subnet. The IPv4 embedded in IPv4-mapped, NAT64 `64:ff9b::/96` and 6to4 `2002::/16` addresses is what gets classified.
- **FR-SUB-004**: The CIDR match is the bundle's own (packed bytes); `IpUtils::checkIp()` is not called, so no static result cache grows in worker mode (REQ-RUNTIME-003).
- **FR-SUB-005**: `symfony/http-foundation` is a direct requirement (`^7.4 || ^8.0`).

- **FR-SUB-006**: Subnet membership uses the packed address, so every spelling of an address is classified alike (`::7f00:1` and `::127.0.0.1` are both in `::/96`).

## Non-goals

- Changing cloud-metadata classification or hostname rules.
- Blocking globally reachable special-purpose ranges (AS112 `192.31.196.0/24`, `192.175.48.0/24`, AMT `192.52.193.0/24`).

## Tests

- `tests/Unit/Network/BlockedSubnetsTest.php`: first and last address of every minimum range and both neighbours (with the installed and the Symfony 7.4 lists), superset of the 7.4 / 8.1 / 8.2 constants, merge without duplicates, framework-only range applied, invalid entries ignored, relay prefix embedded in IPv4-mapped / NAT64 / 6to4 addresses, guard-level refusal.
