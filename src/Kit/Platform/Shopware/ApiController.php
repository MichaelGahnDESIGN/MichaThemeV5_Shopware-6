<?php

declare(strict_types=1);

namespace MichaThemeV5\Kit\Platform\Shopware;

use Symfony\Component\HttpFoundation\{JsonResponse, Request};
use Symfony\Component\Routing\Attribute\Route;

// Admin-API unter /api/_action/mgd-kit/michatheme-v5-shopware/... - nur mit Admin-Login (Bearer), _acl prüft Shopware
// Logik steckt im ApiHandler, hier nur Symfony-Kleber
#[Route(defaults: ['_routeScope' => ['api']])]
final class ApiController
{
    public const PREFIX = '/api/_action/mgd-kit/michatheme-v5-shopware';

    public function __construct(private readonly ShopwareKit $kit)
    {
    }

    #[Route(path: self::PREFIX . '/status', name: 'api.action.mgd_kit.michatheme_v5_shopware.status', defaults: ['_acl' => ['system_config:read']], methods: ['GET'])]
    public function status(Request $request): JsonResponse
    {
        // fresh=1 = Knopf Jetzt prüfen im Kopf
        return self::json($this->kit->handler()->status(self::context($request), gmdate('Y-m-d'), $request->query->get('fresh') === '1'));
    }

    #[Route(path: self::PREFIX . '/recommendations', name: 'api.action.mgd_kit.michatheme_v5_shopware.recommendations', defaults: ['_acl' => ['system_config:read']], methods: ['GET'])]
    public function recommendations(Request $request): JsonResponse
    {
        return self::json($this->kit->handler()->recommendations(self::context($request)));
    }

    // Lizenztexte (Kit 1.36): Datei aus dem Paket + aktuelle Texte
    #[Route(path: self::PREFIX . '/legal-texts', name: 'api.action.mgd_kit.michatheme_v5_shopware.legal_texts', defaults: ['_acl' => ['system_config:read']], methods: ['GET'])]
    public function legalTexts(Request $request): JsonResponse
    {
        return self::json($this->kit->handler()->legalTexts(self::context($request)));
    }

    // Bild nur mit Admin-Login, Name = 32 hex .webp
    #[Route(path: self::PREFIX . '/media/{name}', name: 'api.action.mgd_kit.michatheme_v5_shopware.media', requirements: ['name' => '[a-f0-9]{32}\\.webp'], defaults: ['_acl' => ['system_config:read']], methods: ['GET'])]
    public function media(Request $request, string $name): JsonResponse
    {
        return self::json($this->kit->handler()->media(self::context($request), $name));
    }

    #[Route(path: self::PREFIX . '/update', name: 'api.action.mgd_kit.michatheme_v5_shopware.update', defaults: ['_acl' => ['system.plugin_maintain', 'system.plugin_upload']], methods: ['POST'])]
    public function update(Request $request): JsonResponse
    {
        return self::json($this->kit->handler()->update(self::context($request)));
    }

    #[Route(path: self::PREFIX . '/update/finish', name: 'api.action.mgd_kit.michatheme_v5_shopware.update_finish', defaults: ['_acl' => ['system.plugin_maintain', 'system.plugin_upload']], methods: ['POST'])]
    public function finish(Request $request): JsonResponse
    {
        return self::json($this->kit->handler()->finish(self::context($request)));
    }

    // Auf Originalzustand zurücksetzen (Kit 1.35), 2 Schritte wie das Update
    #[Route(path: self::PREFIX . '/reset', name: 'api.action.mgd_kit.michatheme_v5_shopware.reset', defaults: ['_acl' => ['system.plugin_maintain', 'system.plugin_upload']], methods: ['POST'])]
    public function reset(Request $request): JsonResponse
    {
        return self::json($this->kit->handler()->reset(self::context($request), 'start'));
    }

    #[Route(path: self::PREFIX . '/reset/finish', name: 'api.action.mgd_kit.michatheme_v5_shopware.reset_finish', defaults: ['_acl' => ['system.plugin_maintain', 'system.plugin_upload']], methods: ['POST'])]
    public function resetFinish(Request $request): JsonResponse
    {
        return self::json($this->kit->handler()->reset(self::context($request), 'finish'));
    }

    #[Route(path: self::PREFIX . '/reset/restore', name: 'api.action.mgd_kit.michatheme_v5_shopware.reset_restore', defaults: ['_acl' => ['system.plugin_maintain', 'system.plugin_upload']], methods: ['POST'])]
    public function resetRestore(Request $request): JsonResponse
    {
        return self::json($this->kit->handler()->reset(self::context($request), 'restore'));
    }

    // Neue Lizenz annehmen oder ablehnen (Kit 1.37)
    #[Route(path: self::PREFIX . '/license-change', name: 'api.action.mgd_kit.michatheme_v5_shopware.license_change', defaults: ['_acl' => ['system.plugin_maintain', 'system.plugin_upload']], methods: ['POST'])]
    public function licenseChange(Request $request): JsonResponse
    {
        $b = self::body($request);

        return self::json($this->kit->handler()->licenseChange(self::context($request), $b['do'] ?? null, $b['version'] ?? null, $b['box'] ?? null));
    }

    #[Route(path: self::PREFIX . '/install-report', name: 'api.action.mgd_kit.michatheme_v5_shopware.install_report', defaults: ['_acl' => ['system_config:update']], methods: ['POST'])]
    public function installReport(Request $request): JsonResponse
    {
        return self::json($this->kit->handler()->installReport(self::context($request), self::body($request)['enabled'] ?? null));
    }

    // Farbwähler: Meine Farben für alle MGD-Plugins im Shop (system_config MgdKit.colors)
    #[Route(path: self::PREFIX . '/colors', name: 'api.action.mgd_kit.michatheme_v5_shopware.colors', defaults: ['_acl' => ['system_config:read']], methods: ['GET'])]
    public function colors(Request $request): JsonResponse
    {
        return self::json($this->kit->handler()->colors(self::context($request), null));
    }

    #[Route(path: self::PREFIX . '/colors', name: 'api.action.mgd_kit.michatheme_v5_shopware.colors_save', defaults: ['_acl' => ['system_config:update']], methods: ['POST'])]
    public function colorsSave(Request $request): JsonResponse
    {
        return self::json($this->kit->handler()->colors(self::context($request), self::body($request)['mine'] ?? []));
    }

    #[Route(path: self::PREFIX . '/license', name: 'api.action.mgd_kit.michatheme_v5_shopware.license', defaults: ['_acl' => ['system_config:update']], methods: ['POST'])]
    public function license(Request $request): JsonResponse
    {
        $b = self::body($request);

        return self::json($this->kit->handler()->license(self::context($request), $b['action'] ?? null, $b['token'] ?? null));
    }

    // Schlüssel auf Anfrage (Kit 1.22), POST damit nichts im Verlauf/Cache landet, Schreibrecht wie die Lizenz
    #[Route(path: self::PREFIX . '/free-key', name: 'api.action.mgd_kit.michatheme_v5_shopware.free_key', defaults: ['_acl' => ['system_config:update']], methods: ['POST'])]
    public function freeKey(Request $request): JsonResponse
    {
        return self::json($this->kit->handler()->freeKey(self::context($request)));
    }

    #[Route(path: self::PREFIX . '/license-key', name: 'api.action.mgd_kit.michatheme_v5_shopware.license_key', defaults: ['_acl' => ['system_config:update']], methods: ['POST'])]
    public function licenseKey(Request $request): JsonResponse
    {
        return self::json($this->kit->handler()->licenseKey(self::context($request)));
    }

    // Konto verbinden (Kit 1.20)
    #[Route(path: self::PREFIX . '/account', name: 'api.action.mgd_kit.michatheme_v5_shopware.account', defaults: ['_acl' => ['system_config:read']], methods: ['GET'])]
    public function account(Request $request): JsonResponse
    {
        return self::json($this->kit->handler()->account(self::context($request), $request->query->get('fresh') === '1'));
    }

    #[Route(path: self::PREFIX . '/account', name: 'api.action.mgd_kit.michatheme_v5_shopware.account_action', defaults: ['_acl' => ['system_config:update', 'system.plugin_maintain']], methods: ['POST'])]
    public function accountAction(Request $request): JsonResponse
    {
        return self::json($this->kit->handler()->accountAction(self::context($request), self::body($request)['do'] ?? null));
    }

    // Konfiguration sichern (Kit 1.26), Lesen/Export mit Leserecht, Rest mit Schreibrecht
    #[Route(path: self::PREFIX . '/config', name: 'api.action.mgd_kit.michatheme_v5_shopware.config', defaults: ['_acl' => ['system_config:read']], methods: ['GET'])]
    public function config(Request $request): JsonResponse
    {
        return self::json($this->kit->configApi()->info(self::context($request)));
    }

    #[Route(path: self::PREFIX . '/config/export', name: 'api.action.mgd_kit.michatheme_v5_shopware.config_export', defaults: ['_acl' => ['system_config:read']], methods: ['GET'])]
    public function configExport(Request $request): JsonResponse
    {
        return self::json($this->kit->configApi()->export(self::context($request)));
    }

    #[Route(path: self::PREFIX . '/config/preview', name: 'api.action.mgd_kit.michatheme_v5_shopware.config_preview', defaults: ['_acl' => ['system_config:update']], methods: ['POST'])]
    public function configPreview(Request $request): JsonResponse
    {
        return self::json($this->kit->configApi()->preview(self::context($request), self::body($request)['file'] ?? null));
    }

    #[Route(path: self::PREFIX . '/config/apply', name: 'api.action.mgd_kit.michatheme_v5_shopware.config_apply', defaults: ['_acl' => ['system_config:update']], methods: ['POST'])]
    public function configApply(Request $request): JsonResponse
    {
        $b = self::body($request);

        return self::json($this->kit->configApi()->apply(self::context($request), $b['file'] ?? null, $b['revision'] ?? null, $b['fields'] ?? null));
    }

    #[Route(path: self::PREFIX . '/config/rollback', name: 'api.action.mgd_kit.michatheme_v5_shopware.config_rollback', defaults: ['_acl' => ['system_config:update']], methods: ['POST'])]
    public function configRollback(Request $request): JsonResponse
    {
        return self::json($this->kit->configApi()->rollback(self::context($request), self::body($request)['snapshot'] ?? null));
    }

    // Shopware legt den Context als Request-Attribut ab (PlatformRequest::ATTRIBUTE_CONTEXT_OBJECT)
    private static function context(Request $request): object
    {
        $c = $request->attributes->get('sw-context');

        return is_object($c) ? $c : new \stdClass();
    }

    private static function body(Request $request): array
    {
        $d = json_decode((string) $request->getContent(), true, 4);

        return is_array($d) ? $d : [];
    }

    /** @param array{0:int,1:array<string,mixed>} $r */
    private static function json(array $r): JsonResponse
    {
        return JsonResponse::fromJsonString(ApiHandler::encode($r[1]), $r[0], ['Cache-Control' => 'no-store']);
    }
}
