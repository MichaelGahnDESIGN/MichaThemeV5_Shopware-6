<?php

declare(strict_types=1);

namespace MichaThemeV5\Kit\Platform\Shopware;

// Ordner fürs Zurücksetzen (Kit 1.35). Eigene Schnittstelle, damit alte ShopwareApi-Attrappen weiter passen
interface ResetDirs
{
    /** Plugin-Ordner (custom/plugins/...) + geschützter Ordner für Sicherungen, null = geht hier nicht @return array{plugin:string,backup:string}|null */
    public function resetDirs(string $technicalName, string $product): ?array;
}
