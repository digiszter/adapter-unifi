<?php

declare(strict_types=1);

namespace SchoolOsAdapter\Unifi\Tests;

use PHPUnit\Framework\TestCase;
use SchoolOs\ModuleApi\Wifi\WifiControl;
use SchoolOs\ModuleTestkit\BoundaryCheck;
use SchoolOs\ModuleTestkit\FakeSettings;
use SchoolOs\ModuleTestkit\RecordingRegistrar;
use SchoolOsAdapter\Unifi\UnifiModule;
use SchoolOsAdapter\Unifi\UnifiWifiControl;

/** What the module registers, and that it stays inside the module API. */
final class UnifiModuleTest extends TestCase
{
    public function testItRegistersOneWifiProviderAndItsSettingsOnly(): void
    {
        $module = new UnifiModule();
        $this->assertSame('unifi_network', $module->manifest()->name);
        $this->assertSame([], $module->manifest()->tables);
        $registrar = RecordingRegistrar::of($module);
        $this->assertCount(1, $registrar->integrationAdapters);
        $adapter = $registrar->integrationAdapters[0];
        $this->assertSame(['unifi_network.wifi', WifiControl::FUNCTION, WifiControl::VERSION, UnifiWifiControl::class],
            [$adapter->provider, $adapter->function, $adapter->version, $adapter->adapter]);
        $this->assertSame([WifiControl::SCHEDULE, WifiControl::ON_AIR, WifiControl::PASSWORDS], $adapter->capabilities);
        $this->assertSame(['controller_url', 'site', 'guest_ssid', 'room_ssid_prefix', 'writable'], array_keys($registrar->settings));
        $this->assertSame([[], [], [], [], [], []], [$registrar->routes, $registrar->jobs, $registrar->mainModules, $registrar->integrationFunctions,
            $registrar->studentPortalModules, $registrar->roles]);
    }

    public function testTheDefaultsOnlyRead(): void
    {
        $settings = FakeSettings::of(new UnifiModule());
        $this->assertSame(['', 'default', '', '', []], [$settings->string('controller_url'), $settings->string('site'), $settings->string('guest_ssid'),
            $settings->string('room_ssid_prefix'), $settings->get('writable')]);
    }

    public function testItUsesOnlyTheModuleApi(): void
    {
        $this->assertSame([], BoundaryCheck::package(dirname(__DIR__)));
    }
}
