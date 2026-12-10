<?php

declare(strict_types = 1);

use Kirby\Cms\App;
use KirbyTools\Licensing\ActivationException;
use KirbyTools\Licensing\ActivationOutcome;
use KirbyTools\Licensing\Http\HttpClientInterface;
use KirbyTools\Licensing\Licenses;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\Stub;

#[CoversClass(Licenses::class)]
final class LicensesTest extends LicenseTestCase
{
    private const LICENSE_STORED_FOR_PLUGIN_1_0_0 = [
        'licenseKey' => 'KT1-ABC123-DEF456',
        'licenseCompatibility' => '^1.0.0',
        'pluginVersion' => '1.0.0',
    ];

    private App $app;
    private HttpClientInterface&Stub $httpClient;

    protected function setUp(): void
    {
        $this->app = $this->appWithLicenseRoots();

        $plugin = $this->createStub(\Kirby\Plugin\Plugin::class);
        $plugin->method('version')->willReturn('1.0.0');

        $this->app->extend([
            'plugins' => [
                'test/package' => $plugin
            ]
        ]);

        $this->httpClient = $this->createStub(HttpClientInterface::class);
    }

    #[Test]
    public function read_drops_the_stored_license_on_a_401(): void
    {
        App::plugin(name: 'test/licensed', extends: [], info: ['version' => '1.1.0'], version: '1.1.0');

        $otherLicense = [
            'licenseKey' => 'KT1-GHI789-JKL012',
            'licenseCompatibility' => '^1.0.0',
            'pluginVersion' => '1.0.0',
        ];
        file_put_contents(self::LICENSE_FILE_PATH, json_encode([
            'test/licensed' => self::LICENSE_STORED_FOR_PLUGIN_1_0_0,
            'other/package' => $otherLicense
        ]));

        $this->httpClient->method('request')->willThrowException(
            new ActivationException(ActivationOutcome::InvalidCredentials)
        );

        $licenses = Licenses::read('test/licensed', ['httpClient' => $this->httpClient]);

        $this->assertSame('inactive', $licenses->getStatus());
        $this->assertSame(
            ['other/package' => $otherLicense],
            json_decode(file_get_contents(self::LICENSE_FILE_PATH), true)
        );
    }

    #[Test]
    public function read_posts_the_license_key_to_plugin_refresh(): void
    {
        App::plugin(name: 'test/licensed', extends: [], info: ['version' => '1.1.0'], version: '1.1.0');

        file_put_contents(self::LICENSE_FILE_PATH, json_encode([
            'test/licensed' => self::LICENSE_STORED_FOR_PLUGIN_1_0_0
        ]));

        $httpClient = $this->createMock(HttpClientInterface::class);
        $httpClient
            ->expects($this->once())
            ->method('request')
            ->with(
                'https://repo.kirby.tools/api/plugin/refresh',
                $this->callback(fn (array $options) => $options['method'] === 'POST' && $options['data'] === [
                    'licenseKey' => 'KT1-ABC123-DEF456'
                ])
            )
            ->willReturn([
                'packageName' => 'test/licensed',
                'licenseKey' => 'KT1-ABC123-DEF456',
                'licenseCompatibility' => '^1.0.0',
                'order' => ['createdAt' => '2024-01-01T00:00:00Z']
            ]);

        Licenses::read('test/licensed', ['httpClient' => $httpClient]);
    }

    #[Test]
    public function read_refreshes_once_per_plugin_version(): void
    {
        App::plugin(name: 'test/licensed', extends: [], info: ['version' => '1.1.0'], version: '1.1.0');

        file_put_contents(self::LICENSE_FILE_PATH, json_encode([
            'test/licensed' => self::LICENSE_STORED_FOR_PLUGIN_1_0_0
        ]));

        $httpClient = $this->createMock(HttpClientInterface::class);
        $httpClient
            ->expects($this->once())
            ->method('request')
            ->willReturn([
                'packageName' => 'test/licensed',
                'licenseKey' => 'KT1-ABC123-DEF456',
                'licenseCompatibility' => '^1.0.0',
                'order' => ['createdAt' => '2024-01-01T00:00:00Z']
            ]);

        Licenses::read('test/licensed', ['httpClient' => $httpClient]);

        // The next request reads the license stored for the installed version.
        $this->appWithLicenseRoots();

        Licenses::read('test/licensed', ['httpClient' => $httpClient]);
    }

    public static function refreshFailuresOtherThan401(): array
    {
        return [
            'a 500' => [new ActivationException(ActivationOutcome::RequestFailed, ['status' => 500])],
            'a network failure' => [new Exception('Could not resolve host: repo.kirby.tools', 6)]
        ];
    }

    #[Test]
    #[DataProvider('refreshFailuresOtherThan401')]
    public function read_keeps_the_stored_license_on_a_failure_other_than_401(Throwable $failure): void
    {
        App::plugin(name: 'test/licensed', extends: [], info: ['version' => '1.1.0'], version: '1.1.0');

        $storedLicenses = ['test/licensed' => self::LICENSE_STORED_FOR_PLUGIN_1_0_0];
        file_put_contents(self::LICENSE_FILE_PATH, json_encode($storedLicenses));

        $this->httpClient->method('request')->willThrowException($failure);

        $licenses = Licenses::read('test/licensed', ['httpClient' => $this->httpClient]);

        $this->assertSame('active', $licenses->getStatus());
        $this->assertSame(
            $storedLicenses,
            json_decode(file_get_contents(self::LICENSE_FILE_PATH), true)
        );
    }

    #[Test]
    public function read_retries_a_failed_refresh_in_the_next_request_only(): void
    {
        App::plugin(name: 'test/licensed', extends: [], info: ['version' => '1.1.0'], version: '1.1.0');

        file_put_contents(self::LICENSE_FILE_PATH, json_encode([
            'test/licensed' => self::LICENSE_STORED_FOR_PLUGIN_1_0_0
        ]));

        $httpClient = $this->createMock(HttpClientInterface::class);
        $httpClient
            ->expects($this->exactly(2))
            ->method('request')
            ->willThrowException(new Exception('Could not resolve host: repo.kirby.tools', 6));

        Licenses::read('test/licensed', ['httpClient' => $httpClient]);
        Licenses::read('test/licensed', ['httpClient' => $httpClient]);

        $this->appWithLicenseRoots();

        Licenses::read('test/licensed', ['httpClient' => $httpClient]);
    }

    #[Test]
    public function get_status_returns_inactive_for_a_package_missing_from_the_license_file(): void
    {
        file_put_contents(self::LICENSE_FILE_PATH, json_encode([
            'other/package' => [
                'licenseKey' => 'KT1-ABC123-DEF456',
                'licenseCompatibility' => '^1.0.0'
            ]
        ]));

        $licenses = Licenses::read('test/package', ['httpClient' => $this->httpClient]);
        $this->assertEquals('inactive', $licenses->getStatus());
    }

}
