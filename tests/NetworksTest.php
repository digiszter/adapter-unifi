<?php

declare(strict_types=1);

namespace SchoolOsAdapter\Unifi\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SchoolOsAdapter\Unifi\Networks;

/** Which network is a room network, and the two locks of a write: a room network, and one the settings allow. */
final class NetworksTest extends TestCase
{
    private const NAMES = ['Sample-006', 'Sample-101', 'Sample-999', 'Sample-0', 'Sample-staff', 'Sample-guest', 'Sample-',
        'Sample-10a', 'Sample-1 ', ' Sample-101', 'Sample--101', 'Sample-١٠١', "Sample-101\n", 'sample-101', 'XSample-101',
        'Sample101', 'Other-101', 'eduroam', '101', ''];

    /** @return list<string> */
    private static function rooms(Networks $networks): array
    {
        return array_values(array_filter(self::NAMES, static fn (string $name): bool => $networks->room($name) !== null));
    }

    public function testTheGuestNetworkGivesThePrefix(): void
    {
        $networks = new Networks('Sample-guest', '', ['*']);
        $this->assertSame('Sample-', $networks->prefix);
        $this->assertSame(['Sample-006', 'Sample-101', 'Sample-999', 'Sample-0'], self::rooms($networks));
        $this->assertSame('006', $networks->room('Sample-006'), 'the room number as the name has it');
        $this->assertTrue($networks->isGuest('Sample-guest'));
        $this->assertFalse($networks->isGuest('Sample-101'));
    }

    public function testThePrefixIsMatchedLiterally(): void
    {
        $networks = new Networks('', 'Room.(1)/', ['*']);
        $this->assertSame('101', $networks->room('Room.(1)/101'));
        $this->assertNull($networks->room('RoomX1101'));
        $this->assertNull($networks->room('RoomX(1)/101'));
    }

    public function testTheSettingOverridesTheGuestNetwork(): void
    {
        $this->assertSame('Room-', Networks::prefixFrom('Sample-guest', 'Room-'));
        $this->assertSame('Room-', (new Networks('guest', ' Room- '))->prefix, 'the guest network needs no hyphen then');
    }

    /** @return array<string,array{0:string,1:string}> */
    public static function undetermined(): array
    {
        return [
            'no guest network' => ['', ''],
            'no hyphen' => ['guest', ''],
            'leading hyphen' => ['-guest', ''],
            'blank setting' => ['', '  '],
            'the guest network looks like a room network' => ['Sample-100', ''],
            'the guest network matches the set prefix' => ['Room-100', 'Room-'],
        ];
    }

    #[DataProvider('undetermined')]
    public function testWithoutAPrefixNoNetworkIsARoomNetwork(string $guest, string $prefix): void
    {
        $networks = new Networks($guest, $prefix, ['*']);
        $this->assertSame('', $networks->prefix);
        $this->assertSame([], self::rooms($networks));
        $this->assertSame([], array_values(array_filter(self::NAMES, $networks->writable(...))));
    }

    public function testOnlyAllowedRoomNetworksAreWritable(): void
    {
        $this->assertSame([], array_values(array_filter(self::NAMES, (new Networks('Sample-guest'))->writable(...))), 'no list: read only');
        $listed = new Networks('Sample-guest', '', ['Sample-101', 'Other-101', 'Sample-guest', ' ']);
        $this->assertSame(['Sample-101'], array_values(array_filter(self::NAMES, $listed->writable(...))), 'the list opens no other network');
        $this->assertSame(['Sample-006', 'Sample-101', 'Sample-999', 'Sample-0'], array_values(array_filter(self::NAMES, (new Networks('Sample-guest', '', ['*']))->writable(...))));
    }
}
