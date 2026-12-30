<?php

declare(strict_types=1);

namespace MichaThemeV5\Kit\Platform\Shopware;

use MichaThemeV5\Kit\Install\{InstallClient, Settings, Store};
use MichaThemeV5\Kit\Account\{Account, AccountTexts};
use MichaThemeV5\Kit\Catalog\{CatalogItems, MediaCache, Recommendations};
use MichaThemeV5\Kit\License\{BundledLicense, CustomPackage, FreeLicense, FreeLicenseTexts, LegalFeed, LegalTextsTexts, LicenseCardTexts, LicenseChangeView, LicenseClient, LicenseStatus};
use MichaThemeV5\Kit\Support\ResetTexts;

// Logik hinter den Admin-API-Routen, ohne Symfony testbar. Antwort immer [HTTP-Status, Daten]
// Rechte werden hier nochmal geprüft (zusätzlich _acl an der Route)
final class ApiHandler
{
    // gemeinsam für alle MGD-Plugins im Shop, außerhalb jeder Plugin-Domäne
    public const COLORS_KEY = 'MgdKit.colors.mine';
    // wie Symfony JsonResponse: < > ' " & werden escaped
    public const JSON_FLAGS = JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
    public const ERROR = 'Das hat gerade nicht geklappt. Bitte lade die Seite neu und versuche es noch einmal.';
    public const DENIED = 'Dafür fehlen dir die Rechte.';

    public function __construct(
        private readonly string $pluginName,
        private readonly string $technicalName,
        private readonly ShopwareApi $shop,
        private readonly UpdateService $updates,
        private readonly PluginUpdater $updater,
        private readonly ?Recommendations $recommendations,
        private readonly ?InstallClient $install,
        private readonly LicenseClient $license,
        private readonly string $installSwitchKey = '',
        private readonly ?MediaCache $media = null,
        private readonly ?Account $account = null,
        // Free-Lizenz (Kit 1.22): Zustand vom Install-Client, ohne Store keine Zeile
        private readonly ?Store $installStore = null,
        private readonly bool $ownPro = false,
        // Lizenztexte (Kit 1.36), null = keine Karte
        private readonly ?LegalFeed $legalFeed = null,
        private readonly string $pluginDir = '',
    ) {
    }

    // Lizenztexte: eigene Anfrage, damit die Seite nicht auf den Server warten muss
    /** @return array{0:int,1:array<string,mixed>} */
    public function legalTexts(object $context): array
    {
        if (!Acl::allowed($context, Acl::READ)) {
            return self::denied();
        }

        return self::guard(fn (): array => [200, [
            'texts' => LegalTextsTexts::all(),
            'installed' => BundledLicense::read($this->pluginDir),
            'current' => array_map(static fn (array $t): array => $t + ['label' => LegalTextsTexts::version($t)], $this->legalFeed?->load()['texts'] ?? []),
            'links' => LegalFeed::KINDS,
            'overview' => LegalFeed::PAGE,
        ]]);
    }

    /** @return array{0:int,1:array<string,mixed>} */
    public function status(object $context, string $today, bool $fresh = false): array
    {
        if (!Acl::allowed($context, Acl::READ)) {
            return self::denied();
        }

        return self::guard(function () use ($context, $today, $fresh): array {
            $installed = (string) ($this->shop->plugin($this->technicalName, $context)['version'] ?? '');
            $out = [200, [
                'name' => $this->pluginName,
                'updates' => $this->updates->status($installed, $today, $fresh),
                'canUpdate' => $this->updater->canUpdate($context),
                'reset' => $this->resetData($context, $installed),
                'fallbackSteps' => PluginUpdater::STEPS,
                // nach updates, dann ist ein neues Angebot schon gemerkt
                'licenseChange' => $this->updater->canUpdate($context) ? LicenseChangeView::data($this->install, $this->bundled()) : null,
                'install' => $this->installData(),
                'license' => $this->licenseData(),
                'free' => $this->freeData(),
            ]];
            // Ersatz falls kein Scheduler läuft: erst NACH der Update-Prüfung (die fragt schon, setzt last_ping) > nie 2 Anfragen
            try {
                $this->install?->ping();
            } catch (\Throwable) {
            }

            return $out;
        });
    }

    /** @return array{0:int,1:array<string,mixed>} */
    public function recommendations(object $context): array
    {
        if (!Acl::allowed($context, Acl::READ)) {
            return self::denied();
        }
        if ($this->recommendations === null) {
            return [200, ['items' => [], 'source' => 'fallback', 'checkedAt' => 0]];
        }

        return self::guard(function (): array {
            $res = $this->recommendations->load();
            $m = $this->media;
            $m?->syncItems($res['items'], $res['source'] === 'fresh');
            // keine fremden Bild-URLs ans JS, nur Dateinamen aus dem eigenen Cache (Abruf über media())
            $items = CatalogItems::prepare($res['items'], $m !== null ? static fn (string $url): string => $m->local($url) : null);

            return [200, ['items' => $items, 'source' => $res['source'], 'checkedAt' => $res['checkedAt']]];
        });
    }

    /** Katalog-Bild als data:-URI aus dem Cache (Admin-Browser lädt nie von extern) @return array{0:int,1:array<string,mixed>} */
    public function media(object $context, mixed $name): array
    {
        if (!Acl::allowed($context, Acl::READ)) {
            return self::denied();
        }
        if (!is_string($name) || preg_match(MediaCache::FILE_RE, $name) !== 1) {
            return [400, ['message' => self::ERROR]];
        }

        return self::guard(function () use ($name): array {
            $data = $this->media?->dataUri($name) ?? '';

            return $data !== '' ? [200, ['data' => $data]] : [404, ['message' => self::ERROR]];
        });
    }

    /** @return array{0:int,1:array<string,mixed>} */
    public function update(object $context): array
    {
        return self::guard(fn (): array => self::result($this->updater->prepare($context)));
    }

    /** @return array{0:int,1:array<string,mixed>} */
    public function finish(object $context): array
    {
        return self::guard(fn (): array => self::result($this->updater->finish($context)));
    }

    /** Auf Originalzustand zurücksetzen (Kit 1.35): start | finish | restore @return array{0:int,1:array<string,mixed>} */
    public function reset(object $context, string $step): array
    {
        return self::guard(fn (): array => self::result(match ($step) {
            'finish' => $this->updater->resetFinish($context),
            'restore' => $this->updater->restore($context),
            default => $this->updater->reset($context),
        }));
    }

    /** Neue Lizenz (Kit 1.37): accept | keep, gleiche Rechte wie ein Update @return array{0:int,1:array<string,mixed>} */
    public function licenseChange(object $context, mixed $do, mixed $version, mixed $box): array
    {
        if (!Acl::allowed($context, Acl::PLUGIN)) {
            return self::denied();
        }
        if ($this->install === null || !in_array($do, ['accept', 'keep'], true)) {
            return [400, ['message' => self::ERROR]];
        }

        return self::guard(function () use ($do, $version, $box): array {
            $r = LicenseChangeView::handle($this->install, $this->bundled(), $do, $version, $box === true);
            if ($r['ok']) {
                $this->updates->forget();
            }

            return [200, $r];
        });
    }

    /** @return array<string,mixed> Lizenzdatei im installierten Paket */
    private function bundled(): array
    {
        return BundledLicense::read($this->pluginDir);
    }

    /** @return array{0:int,1:array<string,mixed>} */
    public function installReport(object $context, mixed $enabled): array
    {
        if (!Acl::allowed($context, Acl::WRITE)) {
            return self::denied();
        }
        if (!is_bool($enabled) || $this->install === null) {
            return [400, ['message' => self::ERROR]];
        }

        return self::guard(function () use ($enabled): array {
            $this->install->setEnabled($enabled);
            // alter Schalter in der Plugin-Konfig gleich mitziehen
            if ($this->installSwitchKey !== '') {
                $this->shop->set($this->installSwitchKey, $enabled);
            }

            return [200, ['install' => $this->installData()]];
        });
    }

    /**
     * Farbwähler: $mine null = lesen, sonst speichern (nur mit Schreibrecht). Ein Schlüssel für alle MGD-Plugins
     * @return array{0:int,1:array<string,mixed>}
     */
    public function colors(object $context, mixed $mine): array
    {
        if (!Acl::allowed($context, $mine === null ? Acl::READ : Acl::WRITE)) {
            return self::denied();
        }

        return self::guard(function () use ($mine): array {
            if ($mine !== null) {
                $this->shop->set(self::COLORS_KEY, (string) json_encode(\MichaThemeV5\Kit\Ui\Colors::clean($mine, \MichaThemeV5\Kit\Ui\Colors::MAX_MINE)));
            }
            $raw = $this->shop->get(self::COLORS_KEY);
            $list = is_string($raw) ? json_decode($raw, true, 4) : null;

            return [200, ['mine' => \MichaThemeV5\Kit\Ui\Colors::clean(is_array($list) ? $list : [], \MichaThemeV5\Kit\Ui\Colors::MAX_MINE)]];
        });
    }

    /**
     * Free-Schlüssel nur auf ausdrückliche Anfrage (Anzeigen/Kopieren), Schreibrecht wie die Lizenz-Route. Nie loggen
     * @return array{0:int,1:array<string,mixed>}
     */
    public function freeKey(object $context): array
    {
        if (!Acl::allowed($context, Acl::WRITE)) {
            return self::denied();
        }

        return self::guard(function (): array {
            $key = $this->installStore !== null ? FreeLicense::key($this->installStore->load()) : '';

            return $key !== '' ? [200, ['key' => $key]] : [404, ['message' => FreeLicenseTexts::WAIT]];
        });
    }

    /** Pro-Schlüssel kopieren (Status-Karte), gleiche Rechte, nur wenn Lizenz an @return array{0:int,1:array<string,mixed>} */
    public function licenseKey(object $context): array
    {
        if (!Acl::allowed($context, Acl::WRITE)) {
            return self::denied();
        }

        return self::guard(function (): array {
            $key = $this->license->tokenForCopy();

            return $key !== '' ? [200, ['key' => $key]] : [404, ['message' => self::ERROR]];
        });
    }

    /** @return array{0:int,1:array<string,mixed>} */
    public function license(object $context, mixed $action, mixed $token): array
    {
        if (!$this->license->enabled() || !in_array($action, ['save', 'remove'], true)) {
            return [400, ['message' => self::ERROR]];
        }
        if (!Acl::allowed($context, Acl::WRITE)) {
            return self::denied();
        }

        return self::guard(function () use ($action, $token): array {
            if ($action === 'remove') {
                $this->license->forget();
                $msg = 'Der Lizenzschlüssel ist entfernt.';
            } elseif ($this->license->setToken(is_string($token) ? $token : '')) {
                $msg = 'Der Lizenzschlüssel ist gespeichert.';
            } else {
                return [400, ['message' => 'Der Lizenzschlüssel sieht nicht richtig aus. Bitte kopiere ihn vollständig aus deinem Kundenkonto.']];
            }

            return [200, ['message' => $msg, 'license' => $this->licenseData()]];
        });
    }

    /** Konto-Karte: Stand (eigener Abruf, damit status() nicht auf die Plattform wartet) @return array{0:int,1:array<string,mixed>} */
    public function account(object $context, bool $fresh = false): array
    {
        if (!Acl::allowed($context, Acl::READ)) {
            return self::denied();
        }
        if ($this->account === null) {
            return [200, ['account' => ['state' => 'none', 'name' => null]] + self::accountTexts()];
        }

        return self::guard(function () use ($fresh): array {
            $st = $this->account->status($fresh);
            if ($st['state'] === 'connected') {
                // gerade verbunden > automatische Updates sofort statt nach der Wartezeit
                $this->install?->accountConnected();
            }

            return [200, ['account' => $st] + self::accountTexts()];
        });
    }

    /** connect > url für den Knopf "Im Konto bestätigen", disconnect > neuer Stand @return array{0:int,1:array<string,mixed>} */
    public function accountAction(object $context, mixed $do): array
    {
        // Verbinden/Trennen nur mit Plugin-Recht, nicht jeder mit Einstellungs-Recht (Befund Review)
        if (!Acl::allowed($context, array_merge(Acl::WRITE, Acl::PLUGIN))) {
            return self::denied();
        }
        if ($this->account === null || !in_array($do, ['connect', 'disconnect'], true)) {
            return [400, ['message' => self::ERROR]];
        }

        return self::guard(function () use ($do): array {
            if ($do === 'disconnect') {
                $ok = $this->account->disconnect();

                return [200, ['ok' => $ok, 'message' => $ok ? AccountTexts::DISCONNECTED : AccountTexts::FAIL, 'account' => $ok ? ['state' => 'open', 'name' => null] : $this->account->status()]];
            }
            $r = $this->account->connect();

            return isset($r['url']) ? [200, ['ok' => true, 'url' => $r['url'], 'message' => AccountTexts::STEP2]] : [200, ['ok' => false, 'message' => (string) $r['error']]];
        });
    }

    // Texte für die Karte kommen vom Server (eine Quelle für alle Systeme)
    private static function accountTexts(): array
    {
        return ['texts' => [
            'title' => AccountTexts::TITLE, 'connected' => AccountTexts::CONNECTED, 'openText' => AccountTexts::OPEN_TEXT,
            'connect' => AccountTexts::CONNECT, 'register' => AccountTexts::REGISTER, 'open' => AccountTexts::OPEN,
            'disconnect' => AccountTexts::DISCONNECT, 'needReport' => AccountTexts::NEED_REPORT, 'offline' => AccountTexts::OFFLINE,
            'confirm' => AccountTexts::CONFIRM, 'step2' => AccountTexts::STEP2, 'step2Hint' => AccountTexts::STEP2_HINT, 'hint' => AccountTexts::HINT, 'leadConnected' => AccountTexts::LEAD_CONNECTED,
            'pillConnected' => AccountTexts::PILL_CONNECTED, 'pillOpen' => AccountTexts::PILL_OPEN, 'pillOff' => AccountTexts::PILL_OFF, 'pillNone' => AccountTexts::PILL_NONE,
            'pillWait' => AccountTexts::PILL_WAIT, 'needKey' => AccountTexts::NEED_KEY,
        ], 'links' => ['register' => Account::BASE . '/registrieren', 'open' => Account::BASE . '/app/updates']];
    }

    public static function encode(array $data): string
    {
        return (string) json_encode($data, self::JSON_FLAGS | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }

    // Karte "Auf Originalzustand zurücksetzen", null = keine Rechte / hier nicht möglich
    private function resetData(object $context, string $installed): ?array
    {
        if (!$this->updater->canUpdate($context)) {
            return null;
        }
        $b = $this->updater->backup();
        $old = $b !== null && $b['version'] === $installed ? sprintf(ResetTexts::BACKUP, gmdate('d.m.Y H:i', $b['time'])) : '';

        return ['backup' => $old, 'texts' => ['title' => ResetTexts::TITLE, 'intro' => ResetTexts::INTRO, 'warn' => trim(ResetTexts::WARN . ' ' . CustomPackage::resetWarn($this->pluginDir)),
            'box' => ResetTexts::BOX, 'go' => ResetTexts::GO, 'restore' => ResetTexts::RESTORE]];
    }

    private function installData(): ?array
    {
        if ($this->install === null) {
            return null;
        }

        $contract = $this->install->openContract();

        // Text 1:1 aus Settings
        return ['contract' => $contract === null ? null : ['text' => sprintf(Settings::CONTRACT, $contract), 'link' => Settings::CONTRACT_LINK, 'url' => Settings::CONTRACT_URL], 'enabled' => $this->install->isEnabled(), 'status' => $this->install->status(), 'label' => Settings::LABEL, 'hint' => Settings::HINT];
    }

    // Lizenz aus = gar nix rausgeben. Schlüssel nie, nur die letzten 4 Zeichen
    private function licenseData(): ?array
    {
        if (!$this->license->enabled()) {
            return null;
        }

        return ['status' => $this->license->status(), 'hasToken' => $this->license->hasToken(), 'hint' => $this->license->tokenHint(), 'pro' => $this->license->isPro(),
            'card' => LicenseStatus::of($this->license), 'cardTexts' => LicenseCardTexts::forScript()];
    }

    // Free-Lizenz immer (ohne Opt-in): Zeile verdeckt (nur letzte Zeichen), nie der volle Schlüssel
    private function freeData(): array
    {
        $st = [];
        try {
            $st = $this->installStore?->load() ?? [];
        } catch (\Throwable) {
        }
        $row = FreeLicense::describe($st, $this->install?->product() ?? '', $this->pluginName, $this->shop->domain());

        $satz = $this->ownPro ? sprintf(FreeLicenseTexts::OWN_PRO, $this->pluginName) : FreeLicenseTexts::NO_PRO;

        return ['row' => $row, 'noPro' => $this->license->enabled() ? '' : $satz, 'texts' => FreeLicenseTexts::forScript() + [
            'title' => FreeLicenseTexts::TITLE, 'intro' => FreeLicenseTexts::INTRO, 'colId' => FreeLicenseTexts::COL_ID, 'colLast' => FreeLicenseTexts::COL_LAST,
            'colKey' => FreeLicenseTexts::COL_KEY, 'domain' => FreeLicenseTexts::DOMAIN, 'copy' => FreeLicenseTexts::COPY, 'off' => FreeLicenseTexts::OFF,
            'wait' => FreeLicenseTexts::WAIT, 'fold' => FreeLicenseTexts::FOLD, 'secs' => FreeLicense::SHOW_SECONDS,
        ]];
    }

    private static function result(array $r): array
    {
        if (($r['denied'] ?? false) === true) {
            return [403, $r];
        }

        return [200, $r];
    }

    private static function denied(): array
    {
        return [403, ['message' => self::DENIED]];
    }

    /** @param \Closure():array $fn */
    private static function guard(\Closure $fn): array
    {
        try {
            return $fn();
        } catch (\Throwable) {
            return [500, ['message' => self::ERROR]];
        }
    }
}
