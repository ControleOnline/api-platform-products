<?php

declare(strict_types=1);

namespace ControleOnline\Service\Inventory;

/**
 * Pure rule of the store stock switches (api-platform-products#75): useStock and showOutOfStock live in
 * product_showcase.settings. A value "1"/"0" sets the key, "default" removes it (back to the inherited default),
 * null keeps it. Nothing here touches the database.
 */
final class ShowcaseStockSettings
{
    public const KEYS = ['useStock', 'showOutOfStock'];

    /**
     * @param array<string, mixed> $settings current showcase settings
     * @param array<string, ?string> $changes key => "1" | "0" | "default" | null
     * @return array{ok: true, settings: array<string, mixed>, changed: bool}|array{ok: false, error: string}
     */
    public static function apply(array $settings, array $changes): array
    {
        $next = $settings;
        foreach ($changes as $key => $value) {
            if (!in_array($key, self::KEYS, true)) {
                return ['ok' => false, 'error' => 'Chave desconhecida: ' . $key];
            }
            if ($value === null) {
                continue;
            }
            $value = strtolower(trim($value));
            if ($value === 'default') {
                unset($next[$key]);
                continue;
            }
            if (!in_array($value, ['1', '0', 'true', 'false'], true)) {
                return ['ok' => false, 'error' => $key . ' deve ser 1, 0 ou default.'];
            }
            $next[$key] = in_array($value, ['1', 'true'], true);
        }

        return ['ok' => true, 'settings' => $next, 'changed' => $next !== $settings];
    }

    /**
     * Command line that restores the previous values (printed before any change).
     *
     * @param array<string, mixed> $settings settings before the change
     */
    public static function revertArguments(array $settings): string
    {
        $parts = [];
        foreach (self::KEYS as $key) {
            $option = $key === 'useStock' ? '--use-stock=' : '--show-out-of-stock=';
            $parts[] = $option . (array_key_exists($key, $settings) ? ($settings[$key] ? '1' : '0') : 'default');
        }

        return implode(' ', $parts);
    }
}
