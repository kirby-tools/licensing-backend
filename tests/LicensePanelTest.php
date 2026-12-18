<?php

declare(strict_types = 1);

use Kirby\Cms\App;
use Kirby\Exception\InvalidArgumentException;
use Kirby\Http\Route;
use Kirby\Toolkit\HtmlString;
use Kirby\Toolkit\I18n;
use KirbyTools\Licensing\ActivationException;
use KirbyTools\Licensing\ActivationOutcome;
use KirbyTools\Licensing\Http\HttpClientInterface;
use KirbyTools\Licensing\LicensePanel;
use KirbyTools\Licensing\LicenseStatus;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

#[CoversClass(LicensePanel::class)]
final class LicensePanelTest extends LicenseTestCase
{
    private const PACKAGE_NAME = 'johannschopplich/test-plugin';

    // Kirby registers the plugin without the `kirby-` prefix this package name carries.
    private const PREFIXED_PACKAGE_NAME = 'johannschopplich/kirby-test-plugin';

    protected function setUp(): void
    {
        $this->appWithTranslations(LicensePanel::translations());
    }

    private function appWithTranslations(array $translations): App
    {
        return $this->appWithLicenseRoots(['translations' => $translations]);
    }

    private function appWithActivationRequest(string $licenseKey): App
    {
        return $this->appWithLicenseRoots([
            'translations' => LicensePanel::translations(),
            'request' => [
                'query' => ['email' => 'test@example.com', 'licenseKey' => $licenseKey]
            ]
        ]);
    }

    private function registerActivatedPlugin(string $licenseKey, string $version = '1.0.0'): void
    {
        App::plugin(name: self::PACKAGE_NAME, extends: [], info: ['version' => $version], version: $version);

        file_put_contents(self::LICENSE_FILE_PATH, json_encode([
            self::PACKAGE_NAME => [
                'licenseKey' => $licenseKey,
                'licenseCompatibility' => '^1.0.0',
                'pluginVersion' => $version
            ]
        ]));
    }

    private function licenseDialogText(string $pluginLabel): string
    {
        $load = LicensePanel::dialogs(self::PACKAGE_NAME, $pluginLabel)['johannschopplich-test-plugin/license']['load'];
        $props = $load->call(new Route('', 'GET', fn () => null))['props'];

        $this->assertInstanceOf(HtmlString::class, $props['text']);

        return (string)$props['text'];
    }

    private function submitHandler(): Closure
    {
        $this->appWithActivationRequest('KT1-ABC123-DEF456');
        App::plugin(name: self::PACKAGE_NAME, extends: [], info: ['version' => '1.0.0'], version: '1.0.0');

        $httpClient = $this->createStub(HttpClientInterface::class);
        $httpClient->method('request')->willReturn([
            'packageName' => self::PREFIXED_PACKAGE_NAME,
            'licenseKey' => 'KT1-ABC123-DEF456',
            'licenseCompatibility' => '^1.0.0',
            'order' => ['createdAt' => '2024-01-01T00:00:00Z']
        ]);

        return LicensePanel::dialogs(self::PREFIXED_PACKAGE_NAME, 'Test Plugin', ['httpClient' => $httpClient])['johannschopplich-kirby-test-plugin/activate']['submit'];
    }

    public static function activationHandlers(): array
    {
        return [
            'dialog submit handler' => [
                array_column(LicensePanel::dialogs(self::PACKAGE_NAME, 'Test Plugin'), 'submit')[0],
                fn (): Route => new Route('', 'POST', fn () => null)
            ]
        ];
    }

    public static function dialogFields(): array
    {
        return [
            'activate dialog' => ['johannschopplich-test-plugin/activate', 'email', 'label', 'E-Mail'],
            'license dialog' => ['johannschopplich-test-plugin/license', 'info', 'text', 'Keine Lizenz gefunden.']
        ];
    }

    public static function spanishAndPortugueseLocales(): array
    {
        return [
            'spanish without a country code' => ['es', 'Activar ahora'],
            'european spanish' => ['es_ES', 'Activar ahora'],
            'latin american spanish' => ['es_419', 'Activar ahora'],
            'european portuguese' => ['pt_PT', 'Ativar agora'],
            'brazilian portuguese' => ['pt_BR', 'Ativar agora']
        ];
    }

    public static function outcomes(): array
    {
        $cases = [];

        foreach (ActivationOutcome::cases() as $outcome) {
            $cases[$outcome->name] = [$outcome];
        }

        return $cases;
    }

    #[Test]
    public function activate_dialog_gives_sv_SE_the_english_license_key_help_as_an_HtmlString(): void
    {
        I18n::$locale = fn (): string => 'sv_SE';

        $load = LicensePanel::dialogs(self::PACKAGE_NAME, 'Test Plugin')['johannschopplich-test-plugin/activate']['load'];

        $help = $load->call(new Route('', 'GET', $load))['props']['fields']['licenseKey']['help'];

        $this->assertInstanceOf(HtmlString::class, $help);
        $this->assertStringStartsWith('Find your license key', $help->value());
    }

    #[Test]
    #[DataProvider('dialogFields')]
    public function dialogs_label_their_fields_when_the_translation_cache_lost_the_plugin_keys(
        string $dialogId,
        string $field,
        string $property,
        string $expected
    ): void {
        I18n::$locale = fn (): string => 'de';
        I18n::$translations = ['de' => ['error.page.undefined' => 'Die Seite kann nicht gefunden werden']];

        $load = LicensePanel::dialogs(self::PACKAGE_NAME, 'Test Plugin')[$dialogId]['load'];

        $dialog = $load->call(new Route('', 'GET', $load));

        $this->assertSame($expected, $dialog['props']['fields'][$field][$property]);
    }

    #[Test]
    #[DataProvider('activationHandlers')]
    public function activation_handler_translates_the_failure_when_the_translation_cache_lost_the_plugin_keys(
        Closure $handler,
        Closure $scope
    ): void {
        $licenseKey = 'KT1-ABC123-DEF456';

        $this->appWithActivationRequest($licenseKey);

        $this->registerActivatedPlugin($licenseKey);

        I18n::$locale = fn (): string => 'de';
        I18n::$translations = ['de' => ['error.page.undefined' => 'Die Seite kann nicht gefunden werden']];

        $this->expectExceptionMessage('Lizenz bereits aktiviert');
        $handler->call($scope());
    }

    #[Test]
    public function license_dialog_lists_an_active_license_with_its_coverage_and_status(): void
    {
        $this->registerActivatedPlugin('KT2-ABC123-DEF456');

        $text = $this->licenseDialogText('Test Plugin');

        $this->assertMatchesRegularExpression('#<dt>Coverage</dt><dd>v1 · <a [^>]*href="https://kirby\.tools/license-compatibility"[^>]*>Generation 2</a></dd>#', $text);
        $this->assertMatchesRegularExpression('#<dt>Status</dt><dd><p data-theme="positive">Active<svg#', $text);
        $this->assertStringNotContainsString('k-box', $text);
    }

    public static function licensesNeedingAttention(): array
    {
        return [
            'upgradeable' => ['2.0.0', 'notice', '<strong>Upgrade available.</strong> Test Plugin v2.0.0 needs a newer license. Upgrade this one, then activate the new key.'],
            'incompatible' => ['0.9.0', 'negative', '<strong>Not compatible with installed version.</strong> Test Plugin v0.9.0 is not one of the versions this license covers.']
        ];
    }

    #[Test]
    #[DataProvider('licensesNeedingAttention')]
    public function license_dialog_puts_a_license_needing_attention_in_a_box_in_place_of_the_status_row(
        string $pluginVersion,
        string $theme,
        string $notice
    ): void {
        $this->registerActivatedPlugin('KT2-ABC123-DEF456', $pluginVersion);

        $text = $this->licenseDialogText('Test Plugin');

        $this->assertMatchesRegularExpression('#<div class="k-box" data-theme="' . $theme . '"><svg.+</svg><div class="k-text">' . preg_quote($notice, '#') . '</div></div>#', $text);
        $this->assertStringNotContainsString('<dt>Status</dt>', $text);
    }

    #[Test]
    #[DataProvider('spanishAndPortugueseLocales')]
    public function statusLabel_translates_into_a_spanish_or_portuguese_panel_locale(
        string $locale,
        string $expected
    ): void {
        I18n::$locale = fn (): string => $locale;

        $this->assertSame($expected, LicensePanel::statusLabel(LicenseStatus::Inactive));
    }

    #[Test]
    public function dialogs_label_their_fields_when_the_fallback_locale_lost_the_plugin_keys(): void
    {
        $translations = LicensePanel::translations();
        unset($translations['de']['kirby-tools.license.activate.email']);
        $this->appWithTranslations($translations);

        I18n::$locale = fn (): string => 'de';
        I18n::$translations = ['en' => ['error.page.undefined' => 'The page cannot be found']];

        $load = LicensePanel::dialogs(self::PACKAGE_NAME, 'Test Plugin')['johannschopplich-test-plugin/activate']['load'];
        $dialog = $load->call(new Route('', 'GET', $load));

        $this->assertSame('Email', $dialog['props']['fields']['email']['label']);
    }

    #[Test]
    public function repairTranslationCache_probes_every_locale_it_is_called_for(): void
    {
        I18n::$locale = fn (): string => 'de';
        I18n::$translations = [
            'de' => ['error.page.undefined' => 'Die Seite kann nicht gefunden werden'],
            'fr' => ['error.page.undefined' => 'La page est introuvable']
        ];

        LicensePanel::repairTranslationCache();

        I18n::$locale = fn (): string => 'fr';

        $this->assertSame('Sous licence', LicensePanel::statusLabel(LicenseStatus::Active));
    }

    #[Test]
    public function activate_dialog_warns_when_the_license_file_cannot_be_read(): void
    {
        file_put_contents(self::LICENSE_FILE_PATH, '{ this is not json');

        $load = LicensePanel::dialogs(self::PACKAGE_NAME, 'Test Plugin')['johannschopplich-test-plugin/activate']['load'];
        $dialog = $load->call(new Route('', 'GET', $load));

        $this->assertSame('negative', $dialog['props']['fields']['info']['theme']);
        $this->assertStringContainsString('could not be read', $dialog['props']['fields']['info']['text']);
    }

    #[Test]
    #[DataProvider('activationHandlers')]
    public function activation_handler_falls_back_to_english_when_the_locale_has_no_plugin_translations(
        Closure $handler,
        Closure $scope
    ): void {
        $licenseKey = 'KT1-ABC123-DEF456';

        // No `translations` prop, so the key resolves to null and Kirby would
        // otherwise substitute its own `error.invalidArgument` placeholder.
        $this->appWithLicenseRoots([
            'request' => [
                'query' => ['email' => 'test@example.com', 'licenseKey' => $licenseKey]
            ]
        ]);

        $this->registerActivatedPlugin($licenseKey);

        $this->expectExceptionMessage('License already activated');
        $handler->call($scope());
    }

    #[Test]
    #[DataProvider('outcomes')]
    public function activationFailure_translates_every_outcome_into_de(ActivationOutcome $outcome): void
    {
        I18n::$locale = fn (): string => 'de';

        $expected = LicensePanel::translations()['de']['kirby-tools.license.error.' . $outcome->value] ?? null;
        $this->assertIsString($expected);

        $e = LicensePanel::activationFailure(new ActivationException($outcome, ['status' => 500]), self::PACKAGE_NAME);

        $this->assertSame($expected, $e->getMessage());
    }

    public static function unwritableLicenseFiles(): array
    {
        return [
            'a read-only file' => [
                function (string $path): void {
                    file_put_contents($path, '{}');
                    chmod($path, 0444);
                },
                fn (string $path): bool => chmod($path, 0644)
            ]
        ];
    }

    #[Test]
    #[DataProvider('unwritableLicenseFiles')]
    public function activate_dialog_submit_fails_when_the_license_file_cannot_be_written(Closure $block, Closure $unblock): void
    {
        $submit = $this->submitHandler();

        $block(self::LICENSE_FILE_PATH);

        try {
            $submit->call(new Route('', 'POST', $submit));
            $this->fail('The submit reported success.');
        } catch (InvalidArgumentException $e) {
            $this->assertNotInstanceOf(ActivationException::class, $e->getPrevious());
            $this->assertSame('The file "' . self::LICENSE_FILE_PATH . '" is not writable', $e->getMessage());
            $this->assertSame(['package' => self::PREFIXED_PACKAGE_NAME], $e->getDetails());
        } finally {
            $unblock(self::LICENSE_FILE_PATH);
        }
    }

    #[Test]
    public function activate_dialog_submit_returns_message_event_and_reload(): void
    {
        $submit = $this->submitHandler();

        $this->assertSame(
            [
                'message' => 'Plugin activated!',
                'event' => ['kirby-tools.license.activate', 'kirby-tools.license.activate.test-plugin'],
                'reload' => true,
                'package' => self::PREFIXED_PACKAGE_NAME,
                'status' => 'active'
            ],
            $submit->call(new Route('', 'POST', $submit))
        );
    }

    #[Test]
    public function activationSuccess_translates_its_message_when_the_translation_cache_lost_the_plugin_keys(): void
    {
        I18n::$locale = fn (): string => 'de';
        I18n::$translations = ['de' => ['error.page.undefined' => 'Die Seite kann nicht gefunden werden']];

        $this->assertSame('Plugin aktiviert!', LicensePanel::activationSuccess(self::PACKAGE_NAME)['message']);
    }

    #[Test]
    public function translations_cover_every_english_key_in_every_locale(): void
    {
        $translations = LicensePanel::translations();

        foreach ($translations as $locale => $strings) {
            $this->assertSame(array_keys($translations['en']), array_keys($strings), $locale);
        }
    }
}
