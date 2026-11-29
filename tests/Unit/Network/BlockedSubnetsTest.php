<?php

declare(strict_types=1);

namespace Nowo\OutboundUrlGuardBundle\Tests\Unit\Network;

use Generator;
use Nowo\OutboundUrlGuardBundle\Guard\OutboundUrlDecision;
use Nowo\OutboundUrlGuardBundle\Guard\OutboundUrlGuard;
use Nowo\OutboundUrlGuardBundle\Network\PrivateNetworkTarget;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\IpUtils;

use function count;

/**
 * Blocked subnet list: IpUtils::PRIVATE_SUBNETS merged with the bundle minimum.
 */
final class BlockedSubnetsTest extends TestCase
{
    /** IpUtils::PRIVATE_SUBNETS in Symfony 7.4 and 8.1 (identical). */
    private const SYMFONY_74 = [
        '127.0.0.0/8', '10.0.0.0/8', '192.168.0.0/16', '192.0.2.0/24', '198.51.100.0/24', '203.0.113.0/24',
        '172.16.0.0/12', '169.254.0.0/16', '198.18.0.0/15', '0.0.0.0/8', '240.0.0.0/4', '100.64.0.0/10',
        '::1/128', 'fc00::/7', 'fe80::/10', 'fec0::/10', '::ffff:0:0/96', '::/128', '::/96', '2002::/16',
        '2001::/32', '2001:db8::/32', '2001:0002::/48', '64:ff9b::/96', '64:ff9b:1::/48',
    ];

    /** Ranges Symfony 8.2 adds to IpUtils::PRIVATE_SUBNETS. */
    private const SYMFONY_82_ADDED = ['192.0.0.0/24', '192.88.99.0/24', '224.0.0.0/4', '100::/64', 'ff00::/8'];

    public function testMinimumListIsSupersetOfEverySupportedSymfonyList(): void
    {
        $minimum = PrivateNetworkTarget::blockedSubnets([]);
        foreach ([...self::SYMFONY_74, ...self::SYMFONY_82_ADDED] as $subnet) {
            $normalized = PrivateNetworkTarget::blockedSubnets([$subnet]);
            self::assertSame($minimum, $normalized, $subnet.' must be part of MINIMUM_BLOCKED_SUBNETS');
        }
        self::assertCount(count(PrivateNetworkTarget::MINIMUM_BLOCKED_SUBNETS), $minimum);
    }

    public function testMergeHasNoDuplicatesWhateverTheSymfonyVersion(): void
    {
        $on74 = PrivateNetworkTarget::blockedSubnets(self::SYMFONY_74);
        $on82 = PrivateNetworkTarget::blockedSubnets([...self::SYMFONY_74, ...self::SYMFONY_82_ADDED]);

        self::assertSame($on74, $on82);
        self::assertSame(array_values(array_unique($on74)), $on74);
        self::assertContains('2001:2::/48', $on74, 'written 2001:0002::/48 by Symfony, normalised once');
        self::assertContains('192.88.99.0/24', $on74);
    }

    public function testInstalledFrameworkRangesAreAlwaysBlocked(): void
    {
        $merged = PrivateNetworkTarget::blockedSubnets();
        foreach (IpUtils::PRIVATE_SUBNETS as $subnet) {
            self::assertSame([], array_diff(PrivateNetworkTarget::blockedSubnets([$subnet]), $merged), $subnet);
        }
        self::assertSame($merged, PrivateNetworkTarget::blockedSubnets(IpUtils::PRIVATE_SUBNETS));
    }

    public function testRangesSymfony82AddsAreBlockedOnOlderSymfony(): void
    {
        foreach (['192.0.0.1', '192.88.99.1', '224.0.0.1', '239.255.255.255', '100::1', 'ff02::1'] as $ip) {
            self::assertTrue(PrivateNetworkTarget::isBlockedIp($ip, self::SYMFONY_74), $ip.' with the 7.4 list');
            self::assertTrue(PrivateNetworkTarget::isBlockedIp($ip, [...self::SYMFONY_74, ...self::SYMFONY_82_ADDED]), $ip.' with the 8.2 list');
            self::assertTrue(PrivateNetworkTarget::isBlockedIp($ip), $ip.' with the installed list');
        }
    }

    public function testRangeAddedByTheFrameworkAppliesWithoutBundleRelease(): void
    {
        // 192.31.196.0/24 (AS112) is globally reachable: allowed unless the framework list names it.
        self::assertFalse(PrivateNetworkTarget::isBlockedIp('192.31.196.1'));
        self::assertTrue(PrivateNetworkTarget::isBlockedIp('192.31.196.1', [...self::SYMFONY_74, '192.31.196.0/24']));
        self::assertTrue(PrivateNetworkTarget::isBlockedIp('::ffff:192.31.196.1', ['192.31.196.0/24']));
        self::assertFalse(PrivateNetworkTarget::isBlockedIp('192.31.197.1', ['192.31.196.0/24']));
    }

    public function testInvalidFrameworkEntriesAreIgnored(): void
    {
        $merged = PrivateNetworkTarget::blockedSubnets(['not-a-subnet', '10.0.0.0/33', '10.0.0.0/x', '::/129', '192.31.196.7']);

        self::assertCount(count(PrivateNetworkTarget::MINIMUM_BLOCKED_SUBNETS) + 1, $merged);
        self::assertContains('192.31.196.7/32', $merged);
        self::assertTrue(PrivateNetworkTarget::isBlockedIp('192.31.196.7', ['192.31.196.7']));
        self::assertFalse(PrivateNetworkTarget::isBlockedIp('192.31.196.8', ['192.31.196.7']));
    }

    public function testRelayRangeEmbeddedInIpv6IsBlocked(): void
    {
        foreach (['::ffff:192.88.99.1', '::ffff:c058:6301', '64:ff9b::c058:6301', '2002:c058:6301::1'] as $ip) {
            self::assertTrue(PrivateNetworkTarget::isBlockedIp($ip), $ip);
        }
        foreach (['::ffff:8.8.8.8', '64:ff9b::808:808', '2002:808:808::1', '2002:c058:6401::1'] as $ip) {
            self::assertFalse(PrivateNetworkTarget::isBlockedIp($ip), $ip);
        }
    }

    public function testIpv4CompatibleAddressesAreBlockedInEverySpelling(): void
    {
        foreach (['::7f00:1', '::127.0.0.1', '::a9fe:a9fe', '::808:808', '::8.8.8.8', '0:0:0:0:0:0:c0a8:1'] as $ip) {
            self::assertTrue(PrivateNetworkTarget::isBlockedIp($ip), $ip);
        }
    }

    public function testIpv4TranslatedAddressesAreBlocked(): void
    {
        foreach (['::ffff:0:a9fe:a9fe', '::ffff:0:808:808', '::ffff:0:7f00:1', '::ffff:0:0:0', '::ffff:0:ffff:ffff'] as $ip) {
            self::assertTrue(PrivateNetworkTarget::isBlockedIp($ip), $ip);
        }
        self::assertFalse(PrivateNetworkTarget::isBlockedIp('::ffff:8.8.8.8'));
        self::assertFalse(PrivateNetworkTarget::isBlockedIp('64:ff9b::808:808'));
    }

    public function testGuardRefusesRelayRangeLiterals(): void
    {
        $guard = new OutboundUrlGuard(allowPrivate: false, resolveDns: false);

        self::assertSame(OutboundUrlDecision::RESULT_UNSAFE, $guard->inspect('https://192.88.99.1/hook')->result);
        self::assertSame(OutboundUrlDecision::RESULT_UNSAFE, $guard->inspect('https://[::ffff:192.88.99.1]/hook')->result);
        self::assertSame(OutboundUrlDecision::RESULT_UNSAFE, $guard->inspect('https://[2002:c058:6301::1]/hook')->result);
        self::assertSame(OutboundUrlDecision::RESULT_VALID, $guard->inspect('https://192.88.98.255/hook')->result);
        self::assertSame(OutboundUrlDecision::RESULT_VALID, $guard->inspect('https://192.88.100.0/hook')->result);
    }

    #[DataProvider('boundaryProvider')]
    public function testEveryRangeAtItsBoundaries(string $ip, bool $blocked): void
    {
        self::assertSame($blocked, PrivateNetworkTarget::isBlockedIp($ip), $ip);
        self::assertSame($blocked, PrivateNetworkTarget::isBlockedIp($ip, self::SYMFONY_74), $ip.' (Symfony 7.4 list)');
    }

    /**
     * First and last address of every MINIMUM_BLOCKED_SUBNETS entry, and the address on either side.
     *
     * @return Generator<string, array{string, bool}>
     */
    public static function boundaryProvider(): Generator
    {
        yield '0.0.0.0/8 0.0.0.0' => ['0.0.0.0', true];
        yield '0.0.0.0/8 0.255.255.255' => ['0.255.255.255', true];
        yield '0.0.0.0/8 1.0.0.0' => ['1.0.0.0', false];
        yield '10.0.0.0/8 9.255.255.255' => ['9.255.255.255', false];
        yield '10.0.0.0/8 10.0.0.0' => ['10.0.0.0', true];
        yield '10.0.0.0/8 10.255.255.255' => ['10.255.255.255', true];
        yield '10.0.0.0/8 11.0.0.0' => ['11.0.0.0', false];
        yield '100.64.0.0/10 100.63.255.255' => ['100.63.255.255', false];
        yield '100.64.0.0/10 100.64.0.0' => ['100.64.0.0', true];
        yield '100.64.0.0/10 100.127.255.255' => ['100.127.255.255', true];
        yield '100.64.0.0/10 100.128.0.0' => ['100.128.0.0', false];
        yield '127.0.0.0/8 126.255.255.255' => ['126.255.255.255', false];
        yield '127.0.0.0/8 127.0.0.0' => ['127.0.0.0', true];
        yield '127.0.0.0/8 127.255.255.255' => ['127.255.255.255', true];
        yield '127.0.0.0/8 128.0.0.0' => ['128.0.0.0', false];
        yield '169.254.0.0/16 169.253.255.255' => ['169.253.255.255', false];
        yield '169.254.0.0/16 169.254.0.0' => ['169.254.0.0', true];
        yield '169.254.0.0/16 169.254.255.255' => ['169.254.255.255', true];
        yield '169.254.0.0/16 169.255.0.0' => ['169.255.0.0', false];
        yield '172.16.0.0/12 172.15.255.255' => ['172.15.255.255', false];
        yield '172.16.0.0/12 172.16.0.0' => ['172.16.0.0', true];
        yield '172.16.0.0/12 172.31.255.255' => ['172.31.255.255', true];
        yield '172.16.0.0/12 172.32.0.0' => ['172.32.0.0', false];
        yield '192.0.0.0/24 191.255.255.255' => ['191.255.255.255', false];
        yield '192.0.0.0/24 192.0.0.0' => ['192.0.0.0', true];
        yield '192.0.0.0/24 192.0.0.255' => ['192.0.0.255', true];
        yield '192.0.0.0/24 192.0.1.0' => ['192.0.1.0', false];
        yield '192.0.2.0/24 192.0.1.255' => ['192.0.1.255', false];
        yield '192.0.2.0/24 192.0.2.0' => ['192.0.2.0', true];
        yield '192.0.2.0/24 192.0.2.255' => ['192.0.2.255', true];
        yield '192.0.2.0/24 192.0.3.0' => ['192.0.3.0', false];
        yield '192.88.99.0/24 192.88.98.255' => ['192.88.98.255', false];
        yield '192.88.99.0/24 192.88.99.0' => ['192.88.99.0', true];
        yield '192.88.99.0/24 192.88.99.255' => ['192.88.99.255', true];
        yield '192.88.99.0/24 192.88.100.0' => ['192.88.100.0', false];
        yield '192.168.0.0/16 192.167.255.255' => ['192.167.255.255', false];
        yield '192.168.0.0/16 192.168.0.0' => ['192.168.0.0', true];
        yield '192.168.0.0/16 192.168.255.255' => ['192.168.255.255', true];
        yield '192.168.0.0/16 192.169.0.0' => ['192.169.0.0', false];
        yield '198.18.0.0/15 198.17.255.255' => ['198.17.255.255', false];
        yield '198.18.0.0/15 198.18.0.0' => ['198.18.0.0', true];
        yield '198.18.0.0/15 198.19.255.255' => ['198.19.255.255', true];
        yield '198.18.0.0/15 198.20.0.0' => ['198.20.0.0', false];
        yield '198.51.100.0/24 198.51.99.255' => ['198.51.99.255', false];
        yield '198.51.100.0/24 198.51.100.0' => ['198.51.100.0', true];
        yield '198.51.100.0/24 198.51.100.255' => ['198.51.100.255', true];
        yield '198.51.100.0/24 198.51.101.0' => ['198.51.101.0', false];
        yield '203.0.113.0/24 203.0.112.255' => ['203.0.112.255', false];
        yield '203.0.113.0/24 203.0.113.0' => ['203.0.113.0', true];
        yield '203.0.113.0/24 203.0.113.255' => ['203.0.113.255', true];
        yield '203.0.113.0/24 203.0.114.0' => ['203.0.114.0', false];
        yield '224.0.0.0/4 223.255.255.255' => ['223.255.255.255', false];
        yield '224.0.0.0/4 224.0.0.0' => ['224.0.0.0', true];
        yield '224.0.0.0/4 239.255.255.255' => ['239.255.255.255', true];
        yield '224.0.0.0/4 240.0.0.0' => ['240.0.0.0', true];
        yield '240.0.0.0/4 239.255.255.255' => ['239.255.255.255', true];
        yield '240.0.0.0/4 240.0.0.0' => ['240.0.0.0', true];
        yield '240.0.0.0/4 255.255.255.255' => ['255.255.255.255', true];
        yield '::/128 ::' => ['::', true];
        yield '::/128 ::1' => ['::1', true];
        yield '::1/128 ::' => ['::', true];
        yield '::1/128 ::1' => ['::1', true];
        yield '::1/128 ::2' => ['::2', true];
        yield '::/96 ::' => ['::', true];
        yield '::/96 ::ffff:ffff' => ['::ffff:ffff', true];
        yield '::/96 ::1:0:0' => ['::1:0:0', false];
        yield '::ffff:0:0/96 ::fffe:ffff:ffff' => ['::fffe:ffff:ffff', false];
        yield '::ffff:0:0/96 ::ffff:0:0' => ['::ffff:0:0', true];
        yield '::ffff:0:0/96 ::ffff:ffff:ffff' => ['::ffff:ffff:ffff', true];
        yield '::ffff:0:0/96 ::1:0:0:0' => ['::1:0:0:0', false];
        yield '64:ff9b::/96 64:ff9a:ffff:ffff:ffff:ffff:ffff:ffff' => ['64:ff9a:ffff:ffff:ffff:ffff:ffff:ffff', false];
        yield '64:ff9b::/96 64:ff9b::' => ['64:ff9b::', true];
        yield '64:ff9b::/96 64:ff9b::ffff:ffff' => ['64:ff9b::ffff:ffff', true];
        yield '64:ff9b::/96 64:ff9b::1:0:0' => ['64:ff9b::1:0:0', false];
        yield '64:ff9b:1::/48 64:ff9b:0:ffff:ffff:ffff:ffff:ffff' => ['64:ff9b:0:ffff:ffff:ffff:ffff:ffff', false];
        yield '64:ff9b:1::/48 64:ff9b:1::' => ['64:ff9b:1::', true];
        yield '64:ff9b:1::/48 64:ff9b:1:ffff:ffff:ffff:ffff:ffff' => ['64:ff9b:1:ffff:ffff:ffff:ffff:ffff', true];
        yield '64:ff9b:1::/48 64:ff9b:2::' => ['64:ff9b:2::', false];
        yield '100::/64 ff:ffff:ffff:ffff:ffff:ffff:ffff:ffff' => ['ff:ffff:ffff:ffff:ffff:ffff:ffff:ffff', false];
        yield '100::/64 100::' => ['100::', true];
        yield '100::/64 100::ffff:ffff:ffff:ffff' => ['100::ffff:ffff:ffff:ffff', true];
        yield '100::/64 100:0:0:1::' => ['100:0:0:1::', true];
        yield '100:0:0:1::/64 100::ffff:ffff:ffff:ffff' => ['100::ffff:ffff:ffff:ffff', true];
        yield '100:0:0:1::/64 100:0:0:1::' => ['100:0:0:1::', true];
        yield '100:0:0:1::/64 100::1:ffff:ffff:ffff:ffff' => ['100::1:ffff:ffff:ffff:ffff', true];
        yield '100:0:0:1::/64 100:0:0:2::' => ['100:0:0:2::', false];
        yield '2001::/23 2000:ffff:ffff:ffff:ffff:ffff:ffff:ffff' => ['2000:ffff:ffff:ffff:ffff:ffff:ffff:ffff', false];
        yield '2001::/23 2001::' => ['2001::', true];
        yield '2001::/23 2001:1ff:ffff:ffff:ffff:ffff:ffff:ffff' => ['2001:1ff:ffff:ffff:ffff:ffff:ffff:ffff', true];
        yield '2001::/23 2001:200::' => ['2001:200::', false];
        yield '2001::/32 2000:ffff:ffff:ffff:ffff:ffff:ffff:ffff' => ['2000:ffff:ffff:ffff:ffff:ffff:ffff:ffff', false];
        yield '2001::/32 2001::' => ['2001::', true];
        yield '2001::/32 2001:0:ffff:ffff:ffff:ffff:ffff:ffff' => ['2001:0:ffff:ffff:ffff:ffff:ffff:ffff', true];
        yield '2001::/32 2001:1::' => ['2001:1::', true];
        yield '2001:2::/48 2001:1:ffff:ffff:ffff:ffff:ffff:ffff' => ['2001:1:ffff:ffff:ffff:ffff:ffff:ffff', true];
        yield '2001:2::/48 2001:2::' => ['2001:2::', true];
        yield '2001:2::/48 2001:2:0:ffff:ffff:ffff:ffff:ffff' => ['2001:2:0:ffff:ffff:ffff:ffff:ffff', true];
        yield '2001:2::/48 2001:2:1::' => ['2001:2:1::', true];
        yield '2001:db8::/32 2001:db7:ffff:ffff:ffff:ffff:ffff:ffff' => ['2001:db7:ffff:ffff:ffff:ffff:ffff:ffff', false];
        yield '2001:db8::/32 2001:db8::' => ['2001:db8::', true];
        yield '2001:db8::/32 2001:db8:ffff:ffff:ffff:ffff:ffff:ffff' => ['2001:db8:ffff:ffff:ffff:ffff:ffff:ffff', true];
        yield '2001:db8::/32 2001:db9::' => ['2001:db9::', false];
        yield '2002::/16 2001:ffff:ffff:ffff:ffff:ffff:ffff:ffff' => ['2001:ffff:ffff:ffff:ffff:ffff:ffff:ffff', false];
        yield '2002::/16 2002::' => ['2002::', true];
        yield '2002::/16 2002:ffff:ffff:ffff:ffff:ffff:ffff:ffff' => ['2002:ffff:ffff:ffff:ffff:ffff:ffff:ffff', true];
        yield '2002::/16 2003::' => ['2003::', false];
        yield '3fff::/20 3ffe:ffff:ffff:ffff:ffff:ffff:ffff:ffff' => ['3ffe:ffff:ffff:ffff:ffff:ffff:ffff:ffff', false];
        yield '3fff::/20 3fff::' => ['3fff::', true];
        yield '3fff::/20 3fff:fff:ffff:ffff:ffff:ffff:ffff:ffff' => ['3fff:fff:ffff:ffff:ffff:ffff:ffff:ffff', true];
        yield '3fff::/20 3fff:1000::' => ['3fff:1000::', false];
        yield '5f00::/16 5eff:ffff:ffff:ffff:ffff:ffff:ffff:ffff' => ['5eff:ffff:ffff:ffff:ffff:ffff:ffff:ffff', false];
        yield '5f00::/16 5f00::' => ['5f00::', true];
        yield '5f00::/16 5f00:ffff:ffff:ffff:ffff:ffff:ffff:ffff' => ['5f00:ffff:ffff:ffff:ffff:ffff:ffff:ffff', true];
        yield '5f00::/16 5f01::' => ['5f01::', false];
        yield 'fc00::/7 fbff:ffff:ffff:ffff:ffff:ffff:ffff:ffff' => ['fbff:ffff:ffff:ffff:ffff:ffff:ffff:ffff', false];
        yield 'fc00::/7 fc00::' => ['fc00::', true];
        yield 'fc00::/7 fdff:ffff:ffff:ffff:ffff:ffff:ffff:ffff' => ['fdff:ffff:ffff:ffff:ffff:ffff:ffff:ffff', true];
        yield 'fc00::/7 fe00::' => ['fe00::', false];
        yield 'fe80::/10 fe7f:ffff:ffff:ffff:ffff:ffff:ffff:ffff' => ['fe7f:ffff:ffff:ffff:ffff:ffff:ffff:ffff', false];
        yield 'fe80::/10 fe80::' => ['fe80::', true];
        yield 'fe80::/10 febf:ffff:ffff:ffff:ffff:ffff:ffff:ffff' => ['febf:ffff:ffff:ffff:ffff:ffff:ffff:ffff', true];
        yield 'fe80::/10 fec0::' => ['fec0::', true];
        yield 'fec0::/10 febf:ffff:ffff:ffff:ffff:ffff:ffff:ffff' => ['febf:ffff:ffff:ffff:ffff:ffff:ffff:ffff', true];
        yield 'fec0::/10 fec0::' => ['fec0::', true];
        yield 'fec0::/10 feff:ffff:ffff:ffff:ffff:ffff:ffff:ffff' => ['feff:ffff:ffff:ffff:ffff:ffff:ffff:ffff', true];
        yield 'fec0::/10 ff00::' => ['ff00::', true];
        yield 'ff00::/8 feff:ffff:ffff:ffff:ffff:ffff:ffff:ffff' => ['feff:ffff:ffff:ffff:ffff:ffff:ffff:ffff', true];
        yield 'ff00::/8 ff00::' => ['ff00::', true];
        yield 'ff00::/8 ffff:ffff:ffff:ffff:ffff:ffff:ffff:ffff' => ['ffff:ffff:ffff:ffff:ffff:ffff:ffff:ffff', true];
    }
}
