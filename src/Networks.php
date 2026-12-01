<?php

declare(strict_types=1);

namespace SchoolOsAdapter\Unifi;

use SchoolOs\ModuleApi\Settings\Settings;

/**
 * Which WLAN is what, by the installation's settings: a room network is `<prefix><room number>` (the prefix is
 * `room_ssid_prefix`, or else the guest network's name up to and including its first hyphen), the guest network is
 * `guest_ssid`, anything else is another network the adapter never touches. Two locks guard a write: only a room
 * network, and only one the `writable` setting allows (`*`: every room network; a list of names; empty: read only).
 * With no prefix, or a guest network that would itself look like a room network, no WLAN is a room network.
 */
final class Networks
{
    public readonly string $prefix;
    public readonly string $guest;
    /** @var list<string> */
    private readonly array $writable;

    /** @param list<string> $writable */
    public function __construct(string $guest, string $prefix = '', array $writable = [])
    {
        $this->guest = trim($guest);
        $this->prefix = self::prefixFrom($this->guest, trim($prefix));
        $this->writable = array_values(array_filter(array_map('trim', $writable), static fn (string $name): bool => $name !== ''));
    }

    public static function fromSettings(Settings $settings): self
    {
        $writable = $settings->get('writable');
        return new self($settings->string('guest_ssid'), $settings->string('room_ssid_prefix'),
            is_array($writable) ? array_values(array_filter($writable, 'is_string')) : []);
    }

    /**
     * The room networks' prefix: the given one, else the guest network's name up to its first hyphen (with it). Empty if
     * none can be told (no hyphen, or a leading one), and also when the guest network would look like a room network:
     * the adapter must never touch the guest network.
     */
    public static function prefixFrom(string $guest, string $prefix = ''): string
    {
        if ($prefix === '') {
            $hyphen = strpos($guest, '-');
            $prefix = $hyphen === false || $hyphen === 0 ? '' : substr($guest, 0, $hyphen + 1);
        }
        return self::matches($guest, $prefix) ? '' : $prefix;
    }

    /** The room number of a room network, or null if the name is not exactly `<prefix><digits>`. */
    public function room(string $name): ?string
    {
        return self::matches($name, $this->prefix) ? substr($name, strlen($this->prefix)) : null;
    }

    public function isGuest(string $name): bool
    {
        return $this->guest !== '' && $name === $this->guest;
    }

    /** Whether the adapter may write this network: a room network the `writable` setting allows. */
    public function writable(string $name): bool
    {
        return $this->room($name) !== null && (in_array('*', $this->writable, true) || in_array($name, $this->writable, true));
    }

    private static function matches(string $name, string $prefix): bool
    {
        return $prefix !== '' && preg_match('/^'.preg_quote($prefix, '/').'\d+$/D', $name) === 1;
    }
}
