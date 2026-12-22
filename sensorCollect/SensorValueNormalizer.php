<?php
declare(strict_types=1);

namespace PbdKn\cohSensorcollector;

final class SensorValueNormalizer
{
    public static function isJsonSensorValue(string $value): bool
    {
        $value = trim($value);
        if ($value === '' || !in_array($value[0], ['{', '['], true)) return false;
        json_decode($value, true);
        return json_last_error() === JSON_ERROR_NONE;
    }

    /**
     * Erzeugt fuer semantisch identisches JSON immer dieselbe Schreibweise.
     * Die Reihenfolge von Objekt-Schluesseln ist dabei unerheblich; die Reihenfolge
     * numerischer Listen bleibt erhalten.
     */
    public static function normalizeJsonSensorValue(string $value): ?string
    {
        $decoded = json_decode($value, true);
        if (JSON_ERROR_NONE !== json_last_error()) {
            return null;
        }

        $sortObjectKeys = static function (mixed $item) use (&$sortObjectKeys): mixed {
            if (!is_array($item)) {
                return $item;
            }

            foreach ($item as $key => $child) {
                $item[$key] = $sortObjectKeys($child);
            }
            if (!array_is_list($item)) {
                ksort($item, SORT_STRING);
            }

            return $item;
        };

        return json_encode(
            $sortObjectKeys($decoded),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION
        ) ?: null;
    }

    /**
     * Speichert Leistungs- und Energiewerte in einheitlichen Basiseinheiten.
     * Rueckgabe: [umgerechneter Wert, Einheit].
     */
    public static function normalizePowerEnergyUnit(string $value, string $unit): array
    {
        $normalizedUnit = strtolower(trim($unit));
        if (!is_numeric(trim($value))) {
            return [$value, $unit];
        }

        $divisor = match ($normalizedUnit) {
            'ws' => 3600000.0,
            'wh', 'w' => 1000.0,
            default => null,
        };
        if ($divisor === null) {
            return [$value, $unit];
        }

        $converted = (float) $value / $divisor;
        $convertedValue = rtrim(rtrim(sprintf('%.9F', $converted), '0'), '.');
        if ($convertedValue === '' || $convertedValue === '-0') {
            $convertedValue = '0';
        }

        return [
            $convertedValue,
            in_array($normalizedUnit, ['ws', 'wh'], true) ? 'kWh' : 'kW',
        ];
    }
}
