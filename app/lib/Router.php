<?php
defined('APP_ROOT') || exit;

/**
 * Folder based router.
 *
 *   /                         -> app/pages/home.php
 *   /login, /account, ...     -> app/pages/<name>.php       (system pages)
 *   /projects                 -> modules/projects/index.php
 *   /projects/shows           -> modules/projects/shows/index.php
 *   /projects/shows/new       -> modules/projects/shows/new.php
 *   /projects/shows/1         -> modules/projects/shows/view.php     ($id = 1)
 *   /projects/shows/1/edit    -> modules/projects/shows/edit.php     ($id = 1)
 *   /projects/shows/1/notes/4/edit -> modules/projects/shows/notes/edit.php ($ids = [1, 4])
 *
 * Numeric segments become ids; every other segment must match [a-z0-9-] and is
 * part of the file path. Files whose name starts with "_" are partials and are
 * never routable. The resolved file is always checked to live inside the
 * modules (or pages) directory.
 */
final class Router
{
    public const SYSTEM_PAGES = ['home', 'login', 'logout', 'account', 'search', 'files', 'install', 'sort', 'logo', 'live'];

    public static function resolve(string $uriPath): array
    {
        $path = trim(rawurldecode($uriPath), '/');
        $segments = $path === '' ? [] : explode('/', $path);

        $parts = [];
        $ids = [];
        $lastWasId = false;
        foreach ($segments as $seg) {
            if ($seg === '') {
                continue;
            }
            if (ctype_digit($seg) && strlen($seg) <= 10) {
                $ids[] = (int) $seg;
                $lastWasId = true;
                continue;
            }
            if (!preg_match('/^[a-z0-9][a-z0-9-]{0,60}$/', $seg)) {
                return ['file' => null, 'status' => 404];
            }
            $parts[] = $seg;
            $lastWasId = false;
        }

        $route = [
            'path'   => implode('/', $segments),
            'parts'  => $parts,
            'ids'    => $ids,
            'id'     => $ids ? end($ids) : null,
            'module' => null,
            'page'   => null,
            'file'   => null,
            'status' => 200,
        ];

        // System pages
        if (!$parts && !$ids) {
            $route['file'] = APP_ROOT . '/app/pages/home.php';
            return $route;
        }
        if (count($parts) >= 1 && in_array($parts[0], self::SYSTEM_PAGES, true) && !module($parts[0])) {
            $file = APP_ROOT . '/app/pages/' . $parts[0] . '.php';
            $route['file'] = is_file($file) ? $file : null;
            $route['status'] = $route['file'] ? 200 : 404;
            return $route;
        }

        if (!$parts || !module($parts[0])) {
            return ['file' => null, 'status' => 404] + $route;
        }
        $route['module'] = $parts[0];
        $route['page'] = $parts[1] ?? '';

        if ($lastWasId) {
            $parts[] = 'view';
        }
        foreach ($parts as $p) {
            if ($p[0] === '_') {
                return ['file' => null, 'status' => 404] + $route;
            }
        }
        $base = APP_ROOT . '/modules/' . implode('/', $parts);
        $candidates = [$base . '.php', $base . '/index.php'];
        $root = realpath(APP_ROOT . '/modules');
        foreach ($candidates as $c) {
            $real = realpath($c);
            if ($real && is_file($real) && str_starts_with($real, $root . DIRECTORY_SEPARATOR)) {
                // Only a single trailing "action" file is allowed directly under a folder
                // that has an index.php (e.g. shows/new.php, shows/edit.php).
                $route['file'] = $real;
                return $route;
            }
        }
        $route['status'] = 404;
        return $route;
    }
}

/** The id from the URL (/module/page/<id>/...) – 404s when missing. */
function route_id(int $index = -1): int
{
    $ids = $GLOBALS['APP_ROUTE']['ids'] ?? [];
    if (!$ids) {
        abort(404);
    }
    $id = $index < 0 ? end($ids) : ($ids[$index] ?? null);
    if (!$id) {
        abort(404);
    }
    return (int) $id;
}
