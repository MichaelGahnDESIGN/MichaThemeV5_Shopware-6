<?php

declare(strict_types=1);

namespace MichaThemeV5\Kit\Platform\Shopware;

use MichaThemeV5\Kit\Support\{FolderBackup, FolderReset, ResetTexts};
use MichaThemeV5\Kit\Update\UpdateInfo;

// Knopf "Jetzt aktualisieren" (Plan: Shopware so einfach wie möglich). Läuft nur auf Klick, nie automatisch
// Schritt 1 prepare(): ZIP von der Plattform (oder GitHub) laden, Größe + SHA-256 + Inhalt prüfen, über Shopware entpacken
// Schritt 2 finish(): eigene Anfrage, damit Shopware den neuen Code lädt > Lifecycle updatePlugin
// Bei jedem Zweifel abbrechen + Rückfall: Download-Link mit 3 Schritten
final class PluginUpdater
{
    public const MAX_HOPS = 3;
    // Plattform zuerst, github.com leitet auf die Asset-Hosts weiter, mehr nicht (wie WordPress-Updater)
    public const HOSTS = ['theme.michael-gahn.de', 'github.com', 'objects.githubusercontent.com', 'release-assets.githubusercontent.com'];
    public const FALLBACK_URL = 'https://theme.michael-gahn.de/plugins';
    public const NEEDS_LICENSE = 'Lizenz nötig: Für dieses Update braucht der Shop eine gültige Lizenz. Prüfe deine Lizenz, ob „Automatische Updates“ eingeschaltet sind und ob der Shop mit deinem Konto verbunden ist. Es wurde nichts installiert.';
    public const STEPS = [
        'Lade die ZIP-Datei über den Link herunter.',
        'Öffne in Shopware „Erweiterungen > Meine Erweiterungen“ und klicke auf „Erweiterung hochladen“. Wähle die ZIP-Datei aus.',
        'Klicke danach beim Plugin auf „Aktualisieren“.',
    ];

    /** @var \Closure():string */
    private \Closure $tempFile;
    /** @var array<string,string>|null Prüfdaten des Dienstes bei Wasserzeichen-ZIP */
    private ?array $mark = null;

    public function __construct(
        private readonly ShopwareApi $shop,
        private readonly UpdateService $updates,
        private readonly Download $http,
        private readonly string $technicalName,
        private readonly string $rootDir,
        ?\Closure $tempFile = null,
        // (Datei, Kopfzeilen, Produkt, Version, Original-SHA) => bool. Standard: MarkedZip mit den festen Plugin-Schlüsseln
        private readonly ?\Closure $markVerify = null,
        // nach dem Zurücksetzen: Befund der Datei-Prüfung vergessen
        private readonly ?\Closure $forget = null,
    ) {
        $this->tempFile = $tempFile ?? static fn (): string => (string) tempnam(sys_get_temp_dir(), 'mgdkit');
    }

    /** darf der Benutzer + der Shop überhaupt? Für die Anzeige des Knopfs */
    public function canUpdate(object $context): bool
    {
        return Acl::allowed($context, Acl::PLUGIN) && $this->shop->runtimeAllowed();
    }

    /** @return array<string,mixed> */
    public function prepare(object $context): array
    {
        if (!Acl::allowed($context, Acl::PLUGIN)) {
            return self::denied();
        }
        // ohne automatische Updates (Schalter, Konto, Originaldateien) nur der Weg von Hand
        $u = $this->updates->info(true, true);
        $paused = $this->updates->paused();
        if ($paused !== '') {
            return self::fail($paused . ' Es wurde nichts installiert.', $u);
        }
        $err = $this->precheck($context, $u);
        if ($err !== null) {
            return $err;
        }
        $p = (array) $this->shop->plugin($this->technicalName, $context);
        if (!$u->isNewerThan((string) ($p['version'] ?? ''))) {
            return ['ok' => true, 'step' => 'current', 'message' => 'Du hast schon die aktuelle Version.'];
        }
        $tmp = ($this->tempFile)();
        try {
            $status = $tmp === '' ? 0 : $this->fetch($u, $tmp);
            if ($status !== 200) {
                if ($u->platform && ($status === 401 || $status === 403)) {
                    return self::fail(self::NEEDS_LICENSE, $u);
                }

                return self::fail('Der Download ' . (str_starts_with($u->downloadUrl, 'https://github.com/') ? 'von GitHub ' : '') . 'hat nicht geklappt oder kam von einer nicht erlaubten Adresse. Es wurde nichts installiert.', $u);
            }
            if (!$this->accepts($tmp, $u) || !ZipCheck::ok($tmp, $this->rootDir, $this->technicalName, $u->version)) {
                return self::fail('Die Prüfung der ZIP-Datei ist fehlgeschlagen (Prüfsumme oder Inhalt passt nicht). Es wurde nichts installiert.', $u);
            }
            try {
                $this->shop->extract($tmp, $context);
            } catch (\Throwable) {
                return self::fail('Shopware konnte die neue Version nicht einspielen. Oft fehlen Schreibrechte im Ordner custom/plugins.', $u);
            }
        } finally {
            if ($tmp !== '' && is_file($tmp)) {
                @unlink($tmp);
            }
        }

        return ['ok' => true, 'step' => 'uploaded', 'version' => $u->version, 'message' => 'Version ' . $u->version . ' ist eingespielt. Jetzt wird das Plugin aktualisiert.'];
    }

    /** @return array<string,mixed> */
    public function finish(object $context): array
    {
        if (!Acl::allowed($context, Acl::PLUGIN)) {
            return self::denied();
        }
        // läuft nach dem Einspielen schon mit dem neuen Kit: Automatik ab Werk aus > Daten wie bei "Jetzt prüfen" lesen
        $u = $this->updates->info(false, true);
        $err = $this->precheck($context, $u);
        if ($err !== null) {
            return $err;
        }
        $p = (array) $this->shop->plugin($this->technicalName, $context);
        if (($p['version'] ?? '') === $u->version) {
            return self::done($u);
        }
        // Shopware muss genau die geprüfte Version als neu kennen, sonst nix anfassen
        if (($p['upgrade'] ?? null) !== $u->version) {
            return self::fail('Die neue Version ist noch nicht eingespielt. Bitte klicke noch einmal auf „Jetzt aktualisieren“.', $u);
        }
        try {
            $this->shop->update($this->technicalName, $context);
        } catch (\Throwable) {
            return self::fail('Shopware konnte das Plugin nicht aktualisieren.', $u);
        }

        return self::done($u);
    }

    /**
     * Auf Originalzustand zurücksetzen (Kit 1.35), Schritt 1: Original holen + prüfen, alten Ordner sichern, über Shopware entpacken
     * Schritt 2 ist resetFinish() in eigener Anfrage. Einstellungen + Inhalte liegen in der Datenbank und bleiben
     * @return array<string,mixed>
     */
    public function reset(object $context): array
    {
        if (!Acl::allowed($context, Acl::PLUGIN)) {
            return self::denied();
        }
        $err = $this->resetCheck($context);
        if ($err !== null) {
            return $err;
        }
        $u = $this->updates->original();
        if ($u === null) {
            return self::no(ResetTexts::NO_ORIGINAL);
        }
        $installed = (string) ($this->shop->plugin($this->technicalName, $context)['version'] ?? '');
        if (version_compare($u->version, $installed, '<')) {
            return self::no(ResetTexts::OLDER);
        }
        $dirs = $this->dirs();
        if ($dirs === null || !FolderReset::replaceable($dirs['plugin'])) {
            return self::no(ResetTexts::NO_FILES);
        }
        $tmp = ($this->tempFile)();
        try {
            $status = $tmp === '' ? 0 : $this->fetch($u, $tmp, true);
            if ($status !== 200) {
                return self::no($u->platform && ($status === 401 || $status === 403) ? self::NEEDS_LICENSE : ResetTexts::NO_ORIGINAL);
            }
            if (!$this->accepts($tmp, $u) || !ZipCheck::ok($tmp, $this->rootDir, $this->technicalName, $u->version)) {
                return self::no(ResetTexts::BAD_ZIP);
            }
            if ((new FolderBackup($dirs['backup']))->create($dirs['plugin'], $this->rootDir, $installed, FolderBackup::stamp()) === null) {
                return self::no(ResetTexts::NO_BACKUP);
            }
            try {
                $this->shop->extract($tmp, $context);
            } catch (\Throwable) {
                return self::no('Shopware konnte die Originaldateien nicht einspielen. Oft fehlen Schreibrechte im Ordner custom/plugins. Eine Sicherung der alten Dateien ist da.');
            }
        } finally {
            if ($tmp !== '' && is_file($tmp)) {
                @unlink($tmp);
            }
        }

        return ['ok' => true, 'step' => 'uploaded', 'version' => $u->version, 'message' => 'Die Originaldateien (Version ' . $u->version . ') sind eingespielt. Jetzt räumt Shopware noch auf.'];
    }

    /** Sicherung vom letzten Zurücksetzen einspielen, danach resetFinish(). Nur wenn die Version noch passt @return array<string,mixed> */
    public function restore(object $context): array
    {
        if (!Acl::allowed($context, Acl::PLUGIN)) {
            return self::denied();
        }
        $err = $this->resetCheck($context);
        if ($err !== null) {
            return $err;
        }
        $installed = (string) ($this->shop->plugin($this->technicalName, $context)['version'] ?? '');
        $b = $this->backup();
        $dirs = $this->dirs();
        if ($b === null || $dirs === null || $b['version'] !== $installed || !ZipCheck::ok($b['file'], $this->rootDir, $this->technicalName, $installed)) {
            return self::no(ResetTexts::NO_RESTORE);
        }
        if (!FolderReset::replaceable($dirs['plugin'])) {
            return self::no(ResetTexts::NO_FILES);
        }
        // Shopware löscht die ZIP nach dem Entpacken > nur eine Kopie hergeben
        $tmp = ($this->tempFile)();
        try {
            if ($tmp === '' || !@copy($b['file'], $tmp)) {
                return self::no(ResetTexts::RESTORE_FAILED);
            }
            $this->shop->extract($tmp, $context);
        } catch (\Throwable) {
            return self::no(ResetTexts::RESTORE_FAILED);
        } finally {
            if ($tmp !== '' && is_file($tmp)) {
                @unlink($tmp);
            }
        }

        return ['ok' => true, 'step' => 'uploaded', 'version' => $installed, 'message' => ResetTexts::RESTORED];
    }

    /** Schritt 2: normales Shopware-Update auf die eingespielte Version (geht auch bei gleicher Version, kopiert die Assets neu) @return array<string,mixed> */
    public function resetFinish(object $context): array
    {
        if (!Acl::allowed($context, Acl::PLUGIN)) {
            return self::denied();
        }
        $err = $this->resetCheck($context);
        if ($err !== null) {
            return $err;
        }
        try {
            $this->shop->update($this->technicalName, $context);
        } catch (\Throwable) {
            return self::no('Die Dateien sind eingespielt, aber Shopware konnte das Plugin nicht aktualisieren. Bitte klicke unter „Erweiterungen > Meine Erweiterungen“ bei diesem Plugin auf „Aktualisieren“.');
        }
        try {
            $this->forget !== null && ($this->forget)();
        } catch (\Throwable) {
        }
        $v = (string) ($this->shop->plugin($this->technicalName, $context)['version'] ?? '');

        return ['ok' => true, 'step' => 'done', 'version' => $v, 'message' => 'Fertig. Die Dateien sind eingespielt (Version ' . $v . '). Deine Einstellungen sind unverändert. Bitte lade die Seite neu.'];
    }

    /** letzte Sicherung für den Knopf "Sicherung zurückspielen" @return array{file:string,time:int,version:string,stamp:string}|null */
    public function backup(): ?array
    {
        try {
            $d = $this->dirs();

            return $d === null ? null : (new FolderBackup($d['backup']))->latest($this->rootDir);
        } catch (\Throwable) {
            return null;
        }
    }

    /** @return array{plugin:string,backup:string}|null */
    private function dirs(): ?array
    {
        $d = $this->shop instanceof ResetDirs ? $this->shop->resetDirs($this->technicalName, $this->updates->product()) : null;

        return $d !== null && basename($d['plugin']) === $this->rootDir ? $d : null;
    }

    /** @return array<string,mixed>|null null = alles klar */
    private function resetCheck(object $context): ?array
    {
        if (!$this->shop->runtimeAllowed()) {
            return self::no('In diesem Shop ist das Verwalten von Erweiterungen im Admin abgeschaltet.');
        }
        $p = $this->shop->plugin($this->technicalName, $context);
        if ($p === null || !$p['installed'] || $p['composer'] || !str_starts_with($p['path'], 'custom/plugins/')) {
            return self::no('Dieses Plugin kann hier nicht automatisch zurückgesetzt werden.');
        }

        return null;
    }

    // Fehler beim Zurücksetzen: ohne die 3 Update-Schritte, die passen hier nicht
    private static function no(string $message): array
    {
        return ['ok' => false, 'message' => $message];
    }

    public static function allowedUrl(mixed $url): bool
    {
        $p = is_string($url) && strlen($url) <= 2000 ? parse_url($url) : false;

        return is_array($p) && ($p['scheme'] ?? '') === 'https' && in_array($p['host'] ?? '', self::HOSTS, true)
            && !isset($p['user']) && !isset($p['pass']) && ($p['port'] ?? 443) === 443;
    }

    /** Normal: Größe + SHA-256 der Update-Datei. Mit Wasserzeichen-ZIP: Signatur bindet Original und markiertes ZIP */
    private function accepts(string $file, UpdateInfo $u): bool
    {
        $m = $this->mark;
        $this->mark = null;
        if ($m !== null) {
            return $this->markVerify !== null
                ? (bool) ($this->markVerify)($file, $m, $u->product, $u->version, $u->sha256)
                : \MichaThemeV5\Kit\License\MarkedZip::verify($file, $u->product, $u->version, $u->sha256, $m);
        }

        return self::verify($file, $u);
    }

    public static function verify(string $file, UpdateInfo $u): bool
    {
        clearstatcache(true, $file);

        return is_file($file) && filesize($file) === $u->size && hash_equals($u->sha256, (string) hash_file('sha256', $file));
    }

    /** @return array<string,mixed>|null null = alles klar */
    private function precheck(object $context, ?UpdateInfo $u): ?array
    {
        if (!$this->shop->runtimeAllowed()) {
            return self::fail('In diesem Shop ist das Verwalten von Erweiterungen im Admin abgeschaltet.', $u);
        }
        if ($u === null) {
            return self::fail('Die Update-Daten von theme.michael-gahn.de fehlen gerade oder passen nicht zu diesem Plugin.', null);
        }
        $p = $this->shop->plugin($this->technicalName, $context);
        // nur unser Plugin, installiert, in custom/plugins und nicht per Composer verwaltet
        if ($p === null || !$p['installed'] || $p['composer'] || !str_starts_with($p['path'], 'custom/plugins/') || $u->rootDir !== $this->rootDir) {
            return self::fail('Dieses Plugin kann hier nicht automatisch aktualisiert werden.', $u);
        }

        return null;
    }

    // Weiterleitungen selbst folgen, jeder Hop muss auf die Host-Liste. Gibt den HTTP-Status zurück, 0 = kaputt
    private function fetch(UpdateInfo $u, string $tmp, bool $reset = false): int
    {
        $url = $u->downloadUrl;
        if ($u->platform) {
            // privat: ein Abruf mit Schlüssel, Weiterleitung wird nicht gefolgt
            $key = $this->updates->downloadKey($url);
            if ($key === null) {
                return 401;
            }
            try {
                // X-MGD-Mark: Kit 1.34 versteht das Wasserzeichen-ZIP (signierte Bindung an die Original-Prüfsumme)
                $r = $this->http->get($url, $tmp, $u->size + 65536, ['Authorization' => 'Bearer ' . $key, 'X-MGD-Mark' => '1'] + ($reset ? ['X-MGD-Reset' => '1'] : []));
                $this->mark = is_array($r['headers'] ?? null) && isset($r['headers']['x-mgd-mark-sig']) ? $r['headers'] : null;

                return (int) ($r['status'] ?? 0);
            } catch (\Throwable) {
                return 0;
            }
        }
        for ($hop = 0; $hop <= self::MAX_HOPS; ++$hop) {
            if (!self::allowedUrl($url)) {
                return 0;
            }
            try {
                $r = $this->http->get($url, $tmp, $u->size);
            } catch (\Throwable) {
                return 0;
            }
            $code = (int) ($r['status'] ?? 0);
            if (!in_array($code, [301, 302, 303, 307, 308], true)) {
                return $code;
            }
            $url = $r['location'] ?? '';
        }

        return 0;
    }

    private static function done(UpdateInfo $u): array
    {
        return ['ok' => true, 'step' => 'done', 'version' => $u->version, 'message' => 'Fertig. Das Plugin ist jetzt auf Version ' . $u->version . '. Bitte lade die Seite neu.'];
    }

    private static function denied(): array
    {
        return ['ok' => false, 'denied' => true, 'message' => 'Dafür fehlen dir die Rechte. Du brauchst die Rechte zum Hochladen und Verwalten von Erweiterungen.'];
    }

    /** Rückfall immer mit Link + 3 Schritten */
    public static function fail(string $message, ?UpdateInfo $u): array
    {
        return [
            'ok' => false,
            'message' => $message,
            'fallback' => ['url' => $u === null || $u->platform ? self::FALLBACK_URL : $u->downloadUrl, 'steps' => self::STEPS],
        ];
    }
}
