<?php

declare(strict_types=1);

namespace MichaThemeV5\Kit\Platform\Shopware;

use MichaThemeV5\Kit\Install\{InstallClient, Store};
use MichaThemeV5\Kit\Update\UpdateInfo;

// Update-Stand fürs Shopware-Dashboard: Update-JSON über den Install-Client, 12 Std Cache, bei Fehler 30 Min
// Automatisch nur mit Schalter an + Konto + Originaldateien. Ohne das sieht nur der Klick auf "Jetzt prüfen" einmal nach (Link zum Selbst-Einspielen)
final class UpdateService
{
    public const CACHE_OK = 43200;
    public const CACHE_FAIL = 1800;

    /** @var \Closure():int */
    private \Closure $clock;

    public function __construct(
        private readonly ?InstallClient $client,
        private readonly Store $cache,
        private readonly string $product,
        private readonly string $rootDir,
        ?\Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): int => time();
    }

    public function downloadKey(string $url): ?string
    {
        return $this->client?->downloadKey($url);
    }

    /** '' = automatische Updates laufen, sonst der Grund als Satz */
    public function paused(): string
    {
        return $this->client === null || $this->client->autoReady() ? '' : $this->client->status();
    }

    /** null = Server weg, Datei kaputt, root_dir passt nicht oder automatische Updates aus/angehalten. $manual = Klick auf "Jetzt prüfen" */
    public function info(bool $fresh = false, bool $manual = false): ?UpdateInfo
    {
        try {
            if ($this->client?->blocked() !== null) {
                return $manual ? $this->parse((string) ($this->client->fetchUpdates(true) ?? '')) : null;
            }
            $now = ($this->clock)();
            $st = $this->load();
            $raw = $st['raw'] ?? null;
            if ($fresh || !is_string($raw) || (int) ($st['until'] ?? 0) <= $now) {
                $raw = (string) ($this->client?->fetchUpdates($manual) ?? '');
                if ($this->client?->autoReady() === false) {
                    // Konto fehlt: nur anzeigen, nicht merken
                    $this->save(['raw' => '', 'until' => $now + self::CACHE_FAIL]);

                    return $manual ? $this->parse($raw) : null;
                }
                $ok = $this->parse($raw) !== null;
                $this->save(['raw' => $ok ? $raw : '', 'until' => $now + ($ok ? self::CACHE_OK : self::CACHE_FAIL)]);
            }

            return $this->parse($raw);
        } catch (\Throwable) {
            return null;
        }
    }

    /** Original zum Zurücksetzen, auch für veränderte Installationen. Nie aus dem Cache. null = geht gerade nicht */
    public function original(): ?UpdateInfo
    {
        try {
            return $this->parse((string) ($this->client?->fetchOriginal() ?? ''));
        } catch (\Throwable) {
            return null;
        }
    }

    /** Lizenz angenommen > altes Angebot vergessen */
    public function forget(): void
    {
        $this->save([]);
    }

    public function product(): string
    {
        return $this->product;
    }

    /**
     * Für die Admin-Seite, nur geprüfte Werte
     * @return array{available:bool,installed:string,newest:string,newer:bool,downloadUrl:string,changelog:string,notice:?array{text:string,url:string},paused:string}
     */
    public function status(string $installed, string $today, bool $fresh = false): array
    {
        $u = $this->info($fresh, $fresh);
        $n = $u?->notice;
        $show = $n !== null && $n->shouldShow($installed, $today);

        return [
            'available' => $u !== null,
            'installed' => $installed,
            'newest' => $u?->version ?? '',
            'newer' => $u !== null && $u->isNewerThan($installed),
            'downloadUrl' => $u === null ? '' : ($u->platform ? PluginUpdater::FALLBACK_URL : $u->downloadUrl),
            'changelog' => $u?->changelog ?? '',
            'paused' => $this->paused(),
            'notice' => $show ? ['text' => $n->text, 'url' => $n->url] : null,
        ];
    }

    private function parse(string $raw): ?UpdateInfo
    {
        $u = UpdateInfo::parse($raw, $this->product);

        // root_dir = Plugin-Ordner in custom/plugins, sonst landet die ZIP woanders
        return $u !== null && $u->rootDir === $this->rootDir ? $u : null;
    }

    private function load(): array
    {
        try {
            return $this->cache->load();
        } catch (\Throwable) {
            return [];
        }
    }

    private function save(array $st): void
    {
        try {
            $this->cache->save($st);
        } catch (\Throwable) {
            // Cache kaputt egal, nächster Aufruf fragt halt neu
        }
    }
}
