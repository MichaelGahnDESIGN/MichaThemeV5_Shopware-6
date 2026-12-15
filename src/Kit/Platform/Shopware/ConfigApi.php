<?php

declare(strict_types=1);

namespace MichaThemeV5\Kit\Platform\Shopware;

use MichaThemeV5\Kit\Config\{ConfigFile, ConfigService, ConfigTexts as T};

// Logik Konfiguration (Export, Import, Snapshots) hinter den Admin-API-Routen, Antwort [Status, Daten]
// Kein CSRF nötig: Admin-API geht nur mit Bearer-Token, nie mit Cookie. Rechte hier nochmal geprüft
final class ConfigApi
{
    private const PLATFORM = 'shopware6';

    public function __construct(
        private readonly ?ConfigService $service,
        private readonly string $version,
    ) {
    }

    /** @return array{0:int,1:array<string,mixed>} */
    public function info(object $context): array
    {
        if (!Acl::allowed($context, Acl::READ)) {
            return self::denied();
        }
        if ($this->service === null) {
            return [200, ['enabled' => false]];
        }

        return self::guard(fn (): array => [200, [
            'enabled' => true,
            'canWrite' => Acl::allowed($context, Acl::WRITE),
            'snapshots' => $this->snapshotList(),
            'texts' => self::texts(),
        ]]);
    }

    /** @return array{0:int,1:array<string,mixed>} */
    public function export(object $context): array
    {
        if (!Acl::allowed($context, Acl::READ)) {
            return self::denied();
        }
        if ($this->service === null) {
            return self::off();
        }

        return self::guard(function (): array {
            $r = $this->service->export(self::PLATFORM, $this->version);

            return [200, ['name' => 'mgd-config-' . $this->service->catalog()->product . '-' . gmdate('Ymd-His') . '.json', 'file' => ConfigFile::toJson($r['file']),
                'note' => $r['skipped'] !== [] ? sprintf(T::SKIPPED, implode(', ', $r['skipped'])) : '']];
        });
    }

    /** @return array{0:int,1:array<string,mixed>} */
    public function preview(object $context, mixed $file): array
    {
        if (!Acl::allowed($context, Acl::WRITE)) {
            return self::denied();
        }
        if ($this->service === null) {
            return self::off();
        }
        if (!is_string($file) || $file === '') {
            return [400, ['message' => T::message('nofile')]];
        }

        return self::guard(function () use ($file): array {
            $r = $this->service->previewFile($file, self::PLATFORM);

            return [200, $r + ['message' => $r['ok'] ? '' : T::message((string) ($r['errors'][0]['code'] ?? 'invalid'))]];
        });
    }

    /** Datei kommt nochmal mit, alles wird neu geprüft @return array{0:int,1:array<string,mixed>} */
    public function apply(object $context, mixed $file, mixed $revision, mixed $fields): array
    {
        if (!Acl::allowed($context, Acl::WRITE)) {
            return self::denied();
        }
        if ($this->service === null) {
            return self::off();
        }
        if (!is_string($file) || !is_string($revision) || preg_match('/^[a-f0-9]{64}$/D', $revision) !== 1 || !is_array($fields)) {
            return self::answer(false, 'invalid');
        }

        return self::guard(function () use ($file, $revision, $fields): array {
            // Kopf prüfen (Produkt, System, Prüfsumme)
            $head = $this->service->previewFile($file, self::PLATFORM);
            if (!$head['ok']) {
                return self::answer(false, (string) ($head['errors'][0]['code'] ?? 'invalid'));
            }
            $patch = ConfigFile::parse($file)['file']['options'];
            $r = $this->service->apply($patch, $revision, array_values(array_filter($fields, 'is_string')));

            return self::answer($r['ok'], $r['ok'] ? 'applied' : (string) $r['error'], ['snapshots' => $this->snapshotList()]);
        });
    }

    /** @return array{0:int,1:array<string,mixed>} */
    public function rollback(object $context, mixed $snapshot): array
    {
        if (!Acl::allowed($context, Acl::WRITE)) {
            return self::denied();
        }
        if ($this->service === null) {
            return self::off();
        }

        return self::guard(function () use ($snapshot): array {
            $r = $this->service->rollback(is_string($snapshot) ? $snapshot : '');

            return self::answer($r['ok'], $r['ok'] ? 'restored' : (string) $r['error'], ['snapshots' => $this->snapshotList()]);
        });
    }

    /** nur Kopfdaten, neueste zuerst, keine alten Werte nach außen */
    private function snapshotList(): array
    {
        return array_map(static fn (array $s): array => [
            'id' => (string) $s['id'], 'at' => (string) ($s['at'] ?? ''), 'why' => (string) ($s['why'] ?? ''),
            'count' => count((array) ($s['before'] ?? [])) + count((array) ($s['unset'] ?? [])),
        ], array_reverse($this->service?->snapshots() ?? []));
    }

    private static function texts(): array
    {
        return [
            'title' => T::MENU, 'intro' => T::INTRO, 'global' => T::GLOBAL_HINT, 'export' => T::EXPORT, 'exportHint' => T::EXPORT_HINT,
            'import' => T::IMPORT, 'importHint' => T::IMPORT_HINT, 'file' => T::IMPORT_FILE, 'preview' => T::PREVIEW, 'colOption' => T::COL_OPTION,
            'colOld' => T::COL_OLD, 'colNew' => T::COL_NEW, 'colTake' => T::COL_TAKE, 'apply' => T::APPLY, 'cancel' => T::CANCEL,
            'noChanges' => T::NO_CHANGES, 'locked' => str_replace('%s', '', T::LOCKED), 'otherSchema' => T::OTHER_SCHEMA, 'snapshots' => T::SNAPSHOTS,
            'snapshotsHint' => T::SNAPSHOTS_HINT, 'snapshotsNone' => T::SNAPSHOTS_NONE, 'restore' => T::RESTORE, 'on' => T::BOOL_ON, 'off' => T::BOOL_OFF, 'empty' => T::EMPTY,
        ];
    }

    private static function answer(bool $ok, string $code, array $more = []): array
    {
        return [200, ['ok' => $ok, 'message' => T::message($code) ?: T::message('invalid')] + $more];
    }

    private static function off(): array
    {
        return [404, ['message' => T::NONE]];
    }

    private static function denied(): array
    {
        return [403, ['message' => ApiHandler::DENIED]];
    }

    /** @param \Closure():array $fn */
    private static function guard(\Closure $fn): array
    {
        try {
            return $fn();
        } catch (\Throwable) {
            return [500, ['message' => ApiHandler::ERROR]];
        }
    }
}
