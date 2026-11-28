<?php
/**
 * Shared helpers for the People module (directory, wiki).
 * Not routable (leading underscore).
 */
defined('APP_ROOT') || exit;

/** Bigger avatar with optional link to the directory profile. */
function people_avatar_link(array $u, string $size = 'sm'): string
{
    return '<a href="' . e(url('people/directory/' . (int) $u['id'])) . '" class="text-reset">' . avatar($u, $size) . '</a>';
}

/** Icon tile in a colour, used for wiki pages. */
function people_icon_tile(?string $icon, ?string $color, string $size = 'md'): string
{
    $c = hex_color($color, '#d6336c');
    return '<span class="avatar avatar-' . e($size) . ' rounded" style="background-color:' . $c . '22;color:' . $c . '">' . icon($icon ?: 'point') . '</span>';
}
