<?php

declare(strict_types=1);

namespace MichaThemeV5\Kit\Platform\Shopware;

use MichaThemeV5\Kit\Config\{ConfigStore, OptionCatalog};

// Speicher Shopware: <Tech>.config.<name> (nur "Alle Verkaufskanäle"), Snapshots im Kit-Bereich
// ID b1_show_on > Feld b1ShowOn aus der config.xml
final class ConfigStoreShopware implements ConfigStore
{
    /** @var array<string,string> Option-ID => voller SystemConfig-Schlüssel */
    private array $keys = [];

    public function __construct(private readonly ShopwareApi $shop, private readonly string $technicalName, private readonly OptionCatalog $catalog)
    {
        $seen = [];
        foreach ($catalog->exportable() as $id) {
            $name = self::name($id);
            // Kit-eigene Felder (Schalter Automatische Updates usw.) sind nie Teil der Konfig
            if (isset($seen[$name]) || str_starts_with($name, 'install') || str_starts_with($name, 'mgdKit')) {
                throw new \InvalidArgumentException('Option passt nicht zu Shopware: ' . $id);
            }
            $seen[$name] = true;
            $this->keys[$id] = $technicalName . '.config.' . $name;
        }
    }

    public static function name(string $id): string
    {
        return lcfirst(str_replace('_', '', ucwords($id, '_')));
    }

    public function values(): array
    {
        $out = [];
        foreach ($this->keys as $id => $key) {
            $v = $this->shop->get($key);
            if ($v === null) {
                continue;
            }
            $type = $this->catalog->option($id)['type'];
            // leeres Zahlen-/Farbfeld = nicht gesetzt
            if ($v === '' && $type !== 'string') {
                continue;
            }
            if ($type === 'int' && is_string($v) && preg_match('/^-?\d{1,9}$/D', $v) === 1) {
                $v = (int) $v;
            } elseif ($type === 'set' && is_array($v)) {
                $v = array_values($v);
            }
            $out[$id] = $v;
        }

        return $out;
    }

    public function save(array $values): bool
    {
        try {
            $current = $this->values();
            foreach ($this->keys as $id => $key) {
                if (array_key_exists($id, $values)) {
                    if (!array_key_exists($id, $current) || $current[$id] !== $values[$id]) {
                        $this->shop->set($key, $values[$id]);
                    }
                } elseif (array_key_exists($id, $current)) {
                    $this->shop->set($key, null);
                }
            }

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    public function snapshots(): array
    {
        $raw = $this->shop->get($this->snapKey());
        $d = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($d) ? array_values($d) : [];
    }

    public function saveSnapshots(array $snapshots): bool
    {
        try {
            $this->shop->set($this->snapKey(), (string) json_encode($snapshots, JSON_THROW_ON_ERROR));

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    private function snapKey(): string
    {
        return $this->technicalName . '.mgdKit.mgdKitConfigSnaps';
    }
}
