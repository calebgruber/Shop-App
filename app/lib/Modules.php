<?php
defined('APP_ROOT') || exit;

/**
 * Module registry: app/config/modules.php defaults merged with the runtime
 * overrides saved from Admin › Settings › Appearance (settings table keys
 * "module.<key>.label|color|icon|enabled").
 */
function modules(): array
{
    static $modules = null;
    if ($modules !== null) {
        return $modules;
    }
    $modules = require APP_ROOT . '/app/config/modules.php';
    foreach ($modules as $key => &$m) {
        $m['key'] = $key;
        $m['label'] = (string) setting("module.$key.label", $m['label']);
        $m['icon'] = preg_replace('/[^a-z0-9-]/', '', (string) setting("module.$key.icon", $m['icon']));
        $m['color'] = hex_color((string) setting("module.$key.color", $m['color']), $m['color']);
        $m['enabled'] = (string) setting("module.$key.enabled", '1') === '1' || $key === 'admin';
    }
    unset($m);
    return $modules;
}

function module(string $key): ?array
{
    return modules()[$key] ?? null;
}

/** Modules the current user may open (enabled + permission). */
function visible_modules(): array
{
    return array_filter(modules(), fn ($m) => $m['enabled'] && empty($m['hidden']) && can($m['permission']));
}

/** Menu entries of a module the current user may see. */
function module_menu(string $key): array
{
    $m = module($key);
    if (!$m) {
        return [];
    }
    return array_values(array_filter($m['menu'], fn ($item) => empty($item['permission']) || can($item['permission'])));
}

function module_color(?string $key = null): string
{
    $key ??= $GLOBALS['APP_ROUTE']['module'] ?? null;
    return $key && module($key) ? module($key)['color'] : '#066fd1';
}
