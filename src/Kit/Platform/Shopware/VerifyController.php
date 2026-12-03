<?php

declare(strict_types=1);

namespace MichaThemeV5\Kit\Platform\Shopware;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

// Domain-Rückruf fürs Konto verbinden: theme.michael-gahn.de holt /mgd-kit/verify/{id}
// liefert nur ein gerade erzeugtes Prüfwort (5 Min), sonst 404. Gleicher Pfad in allen MGD-Plugins > gleicher Speicher
#[Route(defaults: ['_routeScope' => ['storefront']])]
final class VerifyController
{
    public function __construct(private readonly ShopwareKit $kit)
    {
    }

    #[Route(path: '/mgd-kit/verify/{id}', name: 'frontend.mgd_kit.michatheme_v5_shopware.verify', requirements: ['id' => '[a-f0-9]{32}'], defaults: ['_httpCache' => false, 'csrf_protected' => false], methods: ['GET'])]
    public function verify(string $id): JsonResponse
    {
        $a = null;
        try {
            $a = $this->kit->verifyAnswer($id);
        } catch (\Throwable) {
        }
        $h = ['Cache-Control' => 'no-store', 'X-Robots-Tag' => 'noindex'];

        return $a !== null ? new JsonResponse($a, 200, $h) : new JsonResponse(['message' => 'Not found'], 404, $h);
    }
}
