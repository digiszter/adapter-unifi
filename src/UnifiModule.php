<?php

declare(strict_types=1);

namespace SchoolOsAdapter\Unifi;

use SchoolOs\ModuleApi\Integration\IntegrationAdapter;
use SchoolOs\ModuleApi\Manifest;
use SchoolOs\ModuleApi\Module;
use SchoolOs\ModuleApi\Registrar;
use SchoolOs\ModuleApi\Settings\Setting;
use SchoolOs\ModuleApi\Wifi\WifiControl;

/**
 * The UniFi adapter of School OS's `core.wifi` function: one in-process provider, `unifi_network.wifi`, on a UniFi
 * Network controller the School OS server reaches over the school's network. No table, no screen, no job: the host's
 * WiFi job drives it once the installation binds it (`adapters.core.wifi.default`).
 */
final class UnifiModule implements Module
{
    public const NAME = 'unifi_network';
    public const PROVIDER = self::NAME.'.wifi';

    public function manifest(): Manifest
    {
        return new Manifest(self::NAME);
    }

    public function register(Registrar $registrar): void
    {
        $registrar->integrationAdapter(new IntegrationAdapter(self::PROVIDER, WifiControl::FUNCTION, '1.0', UnifiWifiControl::class,
            [WifiControl::SCHEDULE, WifiControl::ON_AIR, WifiControl::PASSWORDS]));
        $registrar->setting('controller_url', Setting::string()->pattern('~^(|https://[^\s/?#@]+)$~')->default('')
            ->example('https://192.0.2.1')->describe('the controller\'s address; the binding\'s endpoint allows it, with its tls_pin'));
        $registrar->setting('site', Setting::string()->nonEmpty()->default('default')->describe('the UniFi site'));
        $registrar->setting('guest_ssid', Setting::string()->default('')->describe('the guest network\'s name'));
        $registrar->setting('room_ssid_prefix', Setting::string()->default('')
            ->describe('a room network is <prefix><room number>; empty: the guest network\'s name up to its first hyphen'));
        $registrar->setting('writable', Setting::listOf(Setting::string()->nonEmpty())->default([])
            ->describe('the room networks it may switch: ["*"] all of them, or their names; empty: it only reads'));
    }
}
