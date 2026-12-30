<?php

declare(strict_types=1);

namespace MichaThemeV5\Kit\Platform\Shopware;

use MichaThemeV5\Kit\Install\{CallbackStore, CurlTransport, InstallClient, Transport};
use MichaThemeV5\Kit\Account\{Account, AccountFiles};
use MichaThemeV5\Kit\Catalog\{MediaCache, Recommendations};
use MichaThemeV5\Kit\License\{CurlPost, HttpPost, LegalFeed, LicenseClient};
use MichaThemeV5\Kit\Config\ConfigService;

// Einstieg für Shopware-Plugins (docs/PLUGIN-BAUKASTEN.md, Kapitel Shopware). Wird per services.xml gebaut
// Zustand in der SystemConfig unter <Technischer Name>.config.*
final class ShopwareKit
{
    public const PRODUCT_RE = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/D';
    public const TECH_RE = '/^[A-Z][A-Za-z0-9]{2,60}$/D';
    public const VERSION_RE = '/^[0-9]{1,5}\.[0-9]{1,5}\.[0-9]{1,5}$/D';

    // alles was das Kit in der SystemConfig ablegt
    public const CONFIG_NAMES = ['installState', 'installReport', 'mgdKitUpdates', 'mgdKitRecommendations', 'mgdKitLicense', 'mgdKitAccount', 'mgdKitIntegrity', 'mgdKitConfigSnaps', 'mgdKitLegal'];

    private ?ApiHandler $handler = null;
    // eigener Reiter "Lizenzen" (Theme), kommt per <call> aus services.xml. Konstruktor bleibt wie er ist
    private bool $ownPro = false;
    // Tagescheck (Kit 1.25.0), nur wenn das Plugin ihn einschaltet: SKU des Pro-Pakets, feste öffentliche Schlüssel, Plugin-Ordner
    private string $integritySku = '';
    /** @var array<string,string> */
    private array $integrityKeys = [];
    private string $integrityDir = '';

    /**
     * @param string $rootDir Ordner in der ZIP / in custom/plugins, '' = technischer Name
     * @param list<array<string,mixed>> $fallback mitgelieferte Liste "Weitere Plugins"
     */
    public function __construct(
        private readonly ShopwareApi $shop,
        private readonly string $product,
        private readonly string $technicalName,
        private readonly string $pluginName,
        private readonly string $catalogSlug = '',
        private readonly bool $licenseEnabled = false,
        private string $rootDir = '',
        private readonly array $fallback = [],
        private readonly ?Download $download = null,
        private readonly ?Transport $http = null,
        private readonly ?HttpPost $post = null,
        private readonly ?MediaCache $media = null,
    ) {
        if (preg_match(self::PRODUCT_RE, $product) !== 1 || preg_match(self::TECH_RE, $technicalName) !== 1) {
            throw new \InvalidArgumentException('Produkt oder technischer Name ungültig.');
        }
        $this->rootDir = $rootDir !== '' ? $rootDir : $technicalName;
    }

    // Konfiguration sichern: Katalog-Datei, '' = Standardort src/Resources/config/optionen.json
    private string $configCatalog = '';
    private ?\Closure $configSanitize = null;

    public function setConfig(string $catalogFile, ?\Closure $sanitize = null): void
    {
        $this->configCatalog = $catalogFile;
        $this->configSanitize = $sanitize;
    }

    /** ohne Katalog-Datei ist der Baustein aus */
    public function configApi(): ConfigApi
    {
        $svc = null;
        $version = '';
        try {
            $file = $this->configCatalog !== '' ? $this->configCatalog : dirname(__DIR__, 3) . '/Resources/config/optionen.json';
            $cat = ConfigService::catalogFrom($file, $this->product);
            $version = (string) ($this->shop->plugin($this->technicalName)['version'] ?? '');
            if ($cat !== null && preg_match(self::VERSION_RE, $version) === 1) {
                $svc = new ConfigService($cat, new ConfigStoreShopware($this->shop, $this->technicalName, $cat),
                    fn (string $e): bool => $this->allows($e), $this->configSanitize);
            }
        } catch (\Throwable) {
            $svc = null;
        }

        return new ConfigApi($svc, $version);
    }

    public function setOwnPro(bool $on): void
    {
        $this->ownPro = $on;
        $this->handler = null;
    }

    /**
     * Prüfsummen + Tagescheck einschalten (per <call> aus services.xml). Ohne Aufruf bleibt alles wie vorher
     * @param array<string,string> $keys kid => öffentlicher Schlüssel base64, fest im Plugin
     */
    public function setIntegrity(string $sku, array $keys, string $pluginDir): void
    {
        if (preg_match(\MichaThemeV5\Kit\License\ChecksumList::SKU_RE, $sku) === 1) {
            $this->integritySku = $sku;
            $this->integrityKeys = $keys;
            $this->integrityDir = $pluginDir;
            $this->handler = null;
        }
    }

    /** Für das Pro-Add-on (Dienst mgd.kit.<Produkt>): darf Pro mit dieser Berechtigung laufen? */
    public function allows(string $entitlement): bool
    {
        return $this->license()->allows($entitlement);
    }

    /** vom PingTaskHandler, 1x am Tag. Wirft nie */
    public function runDailyCheck(): void
    {
        try {
            $free = $this->integritySku === '' && !$this->licenseEnabled;
            if (!$free && ($this->integritySku === '' || !$this->licenseEnabled)) {
                return;
            }
            $version = (string) ($this->shop->plugin($this->technicalName)['version'] ?? '');
            if (preg_match(self::VERSION_RE, $version) !== 1) {
                return;
            }
            if ($free) {
                $this->runFreeCheck($version);

                return;
            }
            $check = new \MichaThemeV5\Kit\License\DailyCheck($this->license(), $this->store('mgdKitIntegrity'),
                $this->http ?? new CurlTransport('MGDKit/1.0 (shopware6)'), $this->integrityKeys);
            $r = $check->run($this->integritySku, $version, $this->integrityDir);
            // Befund > Glocke + Mail, einmal je Befund wie bei den Gratis-Plugins
            if ($r['notify'] && $this->shop instanceof AdminWarn) {
                $m = \MichaThemeV5\Kit\License\FreeIntegrity::message($this->pluginName, $this->shop->domain(), $version, $r['changed']);
                $this->shop->warnAdmin($m['subject'], sprintf(\MichaThemeV5\Kit\License\FreeIntegrity::WARN, $this->pluginName), $m['body']);
            }
        } catch (\Throwable) {
        }
    }

    // Themes + Gratis-Plugins (Kit 1.32): Glocke im Admin + Mail an die Shop-Adresse, einmal je Befund
    private function runFreeCheck(string $version): void
    {
        if (!\MichaThemeV5\Kit\License\FreeIntegrity::applies($this->product)) {
            return;
        }
        $dir = $this->pluginDir();
        if ($dir === '') {
            return;
        }
        // Liste nur mit eingeschalteten automatischen Updates laden
        $r = \MichaThemeV5\Kit\License\FreeIntegrity::run(\MichaThemeV5\Kit\License\FreeIntegrity::targets($dir, $version), $this->product, $version,
            fn (int $i): CallbackStore => $this->store('mgdKitIntegrity'), $this->installClient()?->isEnabled() === true ? ($this->http ?? new CurlTransport('MGDKit/1.0 (shopware6)')) : null);
        if ($r['notify'] && $this->shop instanceof AdminWarn) {
            $m = \MichaThemeV5\Kit\License\FreeIntegrity::message($this->pluginName, $this->shop->domain(), $version, $r['changed']);
            $this->shop->warnAdmin($m['subject'], sprintf(\MichaThemeV5\Kit\License\FreeIntegrity::WARN, $this->pluginName), $m['body']);
        }
    }

    // Plugin-Ordner = erster Ordner nach oben mit composer.json
    private function pluginDir(): string
    {
        if ($this->integrityDir !== '') {
            return $this->integrityDir;
        }
        $d = __DIR__;
        for ($i = 0; $i < 6; $i++) {
            $d = dirname($d);
            if (is_file($d . '/composer.json')) {
                return $d;
            }
        }

        return '';
    }

    // nur Tests
    public function setPluginDir(string $dir): void
    {
        $this->integrityDir = $dir;
    }

    public function handler(): ApiHandler
    {
        return $this->handler ??= $this->build();
    }

    public function configKey(string $name): string
    {
        return $this->technicalName . '.config.' . $name;
    }

    // eigener Bereich außerhalb von <Tech>.config: die Einstellungsseite schreibt beim Speichern alle config-Werte zurück
    // und könnte sonst einen neueren Zustand überschreiben (Befund theme). installReport bleibt in config (Schalter)
    public function stateKey(string $name): string
    {
        return $this->technicalName . '.mgdKit.' . $name;
    }

    /** Install-Client mit der Version aus der Plugin-Tabelle, null = Angaben fehlen */
    public function installClient(): ?InstallClient
    {
        $version = (string) ($this->shop->plugin($this->technicalName)['version'] ?? '');
        if (preg_match(self::VERSION_RE, $version) !== 1) {
            return null;
        }
        try {
            // wie Install\Platform\Shopware::client, nur mit austauschbarem Transport (Tests)
            // Befund der Datei-Prüfung bleibt im Shop: verändert = keine automatischen Updates
            \MichaThemeV5\Kit\Install\LocalCheck::provide($this->product, fn (string $v): ?array => \MichaThemeV5\Kit\License\DailyCheck::reportAll([$this->store('mgdKitIntegrity')], $v, time()),
                fn (string $v): bool => \MichaThemeV5\Kit\License\CustomPackage::held($this->pluginDir(), $this->integritySku !== '' ? $this->integritySku : $this->product, $v, $this->integrityKeys !== [] ? $this->integrityKeys : null));
            return new InstallClient($this->http ?? new CurlTransport('MGDInstallClient/' . InstallClient::CLIENT_VERSION . ' (shopware6)'),
                $this->store('installState'), $this->product, 'shopware6', $version, $this->shop->domain());
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Aus Plugin::uninstall(): Kit für den UninstallContext bauen, nur mit SystemConfigService
     * @param object $uninstallContext Shopware\Core\Framework\Plugin\Context\UninstallContext
     * @param object $systemConfig Shopware\Core\System\SystemConfig\SystemConfigService
     * @param object|null $connection Doctrine\DBAL\Connection, ohne > aus dem SystemConfigService geholt
     */
    public static function forUninstall(object $uninstallContext, object $systemConfig, string $product, ?Transport $http = null, ?object $connection = null): ?self
    {
        try {
            $tech = (string) $uninstallContext->getPlugin()->getName();
            $version = (string) $uninstallContext->getCurrentPluginVersion();
            $db = $connection ?? UninstallShop::connectionOf($systemConfig);

            return new self(new UninstallShop($systemConfig, $tech, $version, $db), $product, $tech, $tech, http: $http);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Aus activate()/postUpdate(): Kit ohne services.xml bauen (Dienste gibts da noch nicht, Befund slider)
     * Version: bei UpdateContext die NEUE Version, sonst die aktuelle
     * @param object $context Shopware\Core\Framework\Plugin\Context\ActivateContext|UpdateContext|InstallContext
     */
    public static function forLifecycle(object $context, object $systemConfig, string $product, ?Transport $http = null, ?object $connection = null): ?self
    {
        try {
            $tech = (string) $context->getPlugin()->getName();
            $version = method_exists($context, 'getUpdatePluginVersion') ? (string) $context->getUpdatePluginVersion() : (string) $context->getCurrentPluginVersion();
            $db = $connection ?? UninstallShop::connectionOf($systemConfig);

            return new self(new UninstallShop($systemConfig, $tech, $version, $db), $product, $tech, $tech, http: $http);
        } catch (\Throwable) {
            return null;
        }
    }

    /** sofort anfragen, nur mit eingeschalteten automatischen Updates. Wirft nie */
    public function reportNow(): bool
    {
        try {
            $c = $this->installClient();

            return $c !== null && $c->isEnabled() && $c->ping(true);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Deinstallieren: Eintrag auf der Plattform löschen (immer), Kit-Config nur ohne keepUserData. Wirft nie
     * true = Install-Client war da
     */
    public function uninstall(object $uninstallContext): bool
    {
        $keep = true;
        try {
            $keep = !method_exists($uninstallContext, 'keepUserData') || $uninstallContext->keepUserData() !== false;
        } catch (\Throwable) {
        }
        $done = false;
        try {
            $c = $this->installClient();
            if ($c !== null) {
                // Daten bleiben > Schalter wie vorher, nur ohne alte Anmeldung
                $keep ? $c->signOff() : $c->setEnabled(false);
                $done = true;
            }
        } catch (\Throwable) {
        }
        if (!$keep) {
            foreach (self::CONFIG_NAMES as $name) {
                foreach ([$this->configKey($name), $this->stateKey($name)] as $k) {
                    try {
                        $this->shop->set($k, null);
                    } catch (\Throwable) {
                    }
                }
            }
        }

        return $done;
    }

    // Konto verbinden (Kit 1.20), Ausweis aus dem Install-Zustand. Cache in der SystemConfig, Prüfwort als Datei
    public function account(): Account
    {
        $shop = $this->shop;
        $key = $this->stateKey('mgdKitAccount');
        $files = new AccountFiles('', $this->verifyDir());
        $isVerify = static fn (string $n): bool => str_starts_with($n, Account::VERIFY_PREFIX);

        $st = $this->store('installState')->load();

        return new Account(Account::credentials($st, $this->product),
            static fn (string $n): mixed => $isVerify($n) ? $files->get($n) : Account::unpack($shop->get($key)),
            static function (string $n, mixed $v, int $ttl) use ($shop, $key, $files, $isVerify): void {
                $isVerify($n) ? $files->set($n, $v, $ttl) : $shop->set($key, Account::pack($v, $ttl));
            },
            static function (string $n) use ($shop, $key, $files, $isVerify): void {
                $isVerify($n) ? $files->del($n) : $shop->set($key, null);
            },
            $this->post, 'MGDKit/1.0 (shopware6)', Account::reports($st));
    }

    /** Antwort für /mgd-kit/verify/{id}, null = 404. Nur lesen */
    public function verifyAnswer(string $id): ?array
    {
        $dir = $this->verifyDir();

        return $dir === '' ? null : Account::verifyAnswer($id, (new AccountFiles('', $dir))->get(...));
    }

    // <projekt>/var/mgd-kit/verify, shopweit für alle MGD-Plugins
    private function verifyDir(): string
    {
        $cat = $this->shop instanceof CatalogMediaDir ? $this->shop->catalogMediaDir($this->product) : '';

        return $cat !== '' ? dirname($cat, 2) . '/' . AccountFiles::VERIFY_FOLDER : '';
    }

    public function license(): LicenseClient
    {
        $on = $this->licenseEnabled;

        $client = new LicenseClient($on ? ($this->post ?? new CurlPost('MGDKit/1.0 (shopware6)')) : null, $this->store('mgdKitLicense'), $on ? $this->shop->domain() : '', $on);
        if ($on && $this->integritySku !== '') {
            // Dateien verändert > nur Pro aus
            $state = $this->store('mgdKitIntegrity');
            $client->withIntegrity(static fn (): bool => \MichaThemeV5\Kit\License\DailyCheck::changedIn($state));
            $client->withWatermark(\MichaThemeV5\Kit\License\Watermark::read($this->integrityDir)['hint'] ?? '');
        }

        return $client;
    }

    private function build(): ApiHandler
    {
        $client = $this->installClient();
        $updates = new UpdateService($client, $this->store('mgdKitUpdates'), $this->product, $this->rootDir);
        $updater = new PluginUpdater($this->shop, $updates, $this->download ?? new CurlDownload('MGDKit/1.0 (shopware6)'), $this->technicalName, $this->rootDir,
            forget: fn () => \MichaThemeV5\Kit\License\DailyCheck::forget($this->store('mgdKitIntegrity')));

        return new ApiHandler($this->pluginName, $this->technicalName, $this->shop, $updates, $updater, $this->recommendations(), $client, $this->license(), $this->configKey('installReport'), $this->mediaCache(), $this->account(), $this->store('installState'), $this->ownPro, new LegalFeed($this->http ?? new CurlTransport('MGDKit/1.0 (shopware6)'), $this->store('mgdKitLegal')), $this->pluginDir());
    }

    // Katalog-Bilder im privaten var/-Ordner, raus nur als data:-URI über die Admin-API
    private function mediaCache(): ?MediaCache
    {
        if ($this->media !== null) {
            return $this->media;
        }
        $dir = $this->shop instanceof CatalogMediaDir ? $this->shop->catalogMediaDir($this->product) : '';

        return $dir !== '' ? new MediaCache($dir, MediaCache::curl('MGDKit/1.0 (shopware6)')) : null;
    }

    private function recommendations(): ?Recommendations
    {
        try {
            return new Recommendations($this->http ?? new CurlTransport('MGDKit/1.0 (shopware6)'), $this->store('mgdKitRecommendations'), 'shopware6', $this->catalogSlug, $this->fallback);
        } catch (\Throwable) {
            return null;
        }
    }

    // neuer Schlüssel, alter Wert aus <Tech>.config wird 1x übernommen und dort gelöscht
    private function store(string $name): CallbackStore
    {
        $key = $this->stateKey($name);
        $old = $this->configKey($name);
        $shop = $this->shop;

        return new CallbackStore(static function () use ($shop, $key, $old): mixed {
            $v = $shop->get($key);
            if ($v !== null && $v !== '') {
                return $v;
            }
            $legacy = $shop->get($old);
            if (is_string($legacy) && $legacy !== '') {
                $shop->set($key, $legacy);
                $shop->set($old, null);
            }

            return $legacy;
        }, static function (string $v) use ($shop, $key): void {
            $shop->set($key, $v);
        });
    }
}
