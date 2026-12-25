<?php

declare(strict_types=1);

namespace Tomvondracek\ErrorAlerts\Tests;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Mime\Address;

final class BoltSettingsTest extends TestCase
{
    use Settings;

    #[TestWith(['https://www.example.com/', 'www.example.com'])]
    #[TestWith(['example.com', 'example.com'])]
    #[TestWith(['', null])]
    #[TestWith([null, null])]
    public function testHostIsTheCanonicalOne(?string $canonical, ?string $expected): void
    {
        self::assertSame($expected, self::settings([
            'canonical' => $canonical,
        ])->host());
    }

    public function testNameIsTheSitenameOrTheHost(): void
    {
        self::assertSame('My site', self::settings([
            'canonical' => 'https://example.com',
            'sitename' => 'My site',
        ])->name());
        self::assertSame('example.com', self::settings([
            'canonical' => 'https://example.com',
        ])->name());
    }

    public function testSiteWithoutAnyName(): void
    {
        self::assertSame('Bolt site', self::settings()->name());
    }

    public function testSenderIsTheOneOfThePasswordReset(): void
    {
        self::assertEquals(new Address('no-reply@example.com', 'My site'), self::settings([
            'reset_password_settings/mail_from' => 'no-reply@example.com',
            'reset_password_settings/mail_name' => 'My site',
        ])->sender());
    }

    #[TestWith([null])]
    #[TestWith(['do-not-reply@example.org'])]
    #[TestWith(['nonsense'])]
    public function testNoSenderWhileThePasswordResetHasNone(?string $address): void
    {
        self::assertNull(self::settings([
            'reset_password_settings/mail_from' => $address,
        ])->sender());
    }

    public function testMaintenanceMode(): void
    {
        self::assertTrue(self::settings([
            'maintenance_mode' => true,
        ])->isInMaintenance());
        self::assertFalse(self::settings([
            'maintenance_mode' => false,
        ])->isInMaintenance());
        self::assertFalse(self::settings()->isInMaintenance());
    }

    public function testContainerParametersWhenBoltsConfigIsBroken(): void
    {
        $settings = self::settings(parameters: [
            'bolt.canonical' => 'https://example.com',
            'bolt.reset_password_settings.mail_from' => 'no-reply@example.com',
        ], failure: new RuntimeException('Malformed YAML'));

        self::assertSame('example.com', $settings->name());
        self::assertSame('no-reply@example.com', $settings->sender()?->getAddress());
        self::assertFalse($settings->isInMaintenance());
    }
}
