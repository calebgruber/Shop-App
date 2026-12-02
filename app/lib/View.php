<?php
defined('APP_ROOT') || exit;

/* ==========================================================================
 * Page metadata – pages call page([...]) then echo their body. The front
 * controller wraps the output in app/views/layout.php.
 *
 *   title     Page title (also <title>)
 *   pretitle  Small coloured text above the title (defaults to module label)
 *   actions   HTML for the right-hand side of the page header (buttons)
 *   layout    'app' (default) | 'auth' | false (raw output)
 *   menu      Override which sub-menu item is highlighted
 *   back      URL for a "back" link in the header
 *   live      false = never auto-reload on live updates (page has its own
 *             live mechanism); idle/deactivation sign-out still applies
 * ======================================================================== */

function page(array $meta = []): array
{
    $GLOBALS['APP_PAGE'] = array_merge($GLOBALS['APP_PAGE'] ?? ['layout' => 'app'], $meta);
    return $GLOBALS['APP_PAGE'];
}

/** Button helper (Tabler .btn). */
function btn(string $label, string $href, string $icon = '', string $class = 'btn-primary', array $extra = []): string
{
    return '<a' . attrs(['href' => $href, 'class' => 'btn ' . $class] + $extra) . '>' . ($icon ? icon($icon) . ' ' : '') . e($label) . '</a>';
}

/** A POST button wrapped in its own form (for delete/archive etc.). */
function post_button(string $action, string $label, string $icon = '', string $class = 'btn-outline-danger', array $hidden = [], ?string $confirm = 'Are you sure?'): string
{
    $html = '<form method="post" action="' . e($action) . '" class="d-inline"' . ($confirm ? ' data-confirm="' . e($confirm) . '"' : '') . '>' . csrf_field();
    foreach ($hidden as $k => $v) {
        $html .= '<input type="hidden" name="' . e($k) . '" value="' . e($v) . '">';
    }
    return $html . '<button type="submit" class="btn ' . e($class) . '">' . ($icon ? icon($icon) . ' ' : '') . e($label) . '</button></form>';
}

/** Tabler card-header tabs. $tabs = [key => [label, url, icon, badge?]] */
function tabs(array $tabs, string $active): string
{
    $html = '<ul class="nav nav-tabs card-header-tabs" role="tablist">';
    foreach ($tabs as $key => $t) {
        $html .= '<li class="nav-item"><a href="' . e($t['url']) . '" class="nav-link' . ($key === $active ? ' active' : '') . '">'
            . (!empty($t['icon']) ? icon($t['icon'], 'me-2') : '') . e($t['label'])
            . (isset($t['badge']) && $t['badge'] !== '' ? ' <span class="badge bg-primary-lt ms-2">' . e($t['badge']) . '</span>' : '')
            . '</a></li>';
    }
    return $html . '</ul>';
}

function empty_state(string $title, string $subtitle = '', string $icon = 'mood-empty', string $action = ''): string
{
    return '<div class="empty"><div class="empty-icon">' . icon($icon, 'icon') . '</div>'
        . '<p class="empty-title">' . e($title) . '</p>'
        . ($subtitle ? '<p class="empty-subtitle text-secondary">' . e($subtitle) . '</p>' : '')
        . ($action ? '<div class="empty-action">' . $action . '</div>' : '') . '</div>';
}

/** A gradient stat card (Tabler 1.7 .card-gradient) in any hex colour. */
function stat_card(string $label, string|int $value, string $icon, string $color, string $href = '', string $sub = ''): string
{
    $c = hex_color($color);
    $tag = $href ? 'a' : 'div';
    return '<' . $tag . ($href ? ' href="' . e($href) . '"' : '') . ' class="card card-gradient card-link card-link-pop text-reset text-decoration-none" style="--tblr-card-gradient:' . $c . ', ' . $c . '99">'
        . '<div class="card-body"><div class="d-flex align-items-center">'
        . '<span class="avatar me-3" style="background-color:' . $c . '22;color:' . $c . '">' . icon($icon, 'icon') . '</span>'
        . '<div><div class="h1 m-0">' . e($value) . '</div><div class="text-secondary">' . e($label) . '</div>'
        . ($sub ? '<div class="small text-secondary">' . e($sub) . '</div>' : '')
        . '</div></div></div></' . $tag . '>';
}

/* ==========================================================================
 * Form fields (Tabler markup). Every field picks up old() input and
 * error_for() automatically after a failed POST.
 * ======================================================================== */

function field_wrap(string $name, string $label, string $control, array $o): string
{
    $err = error_for($name);
    $hint = $o['hint'] ?? '';
    return '<div class="mb-3' . (isset($o['wrap_class']) ? ' ' . e($o['wrap_class']) : '') . '">'
        . ($label !== '' ? '<label class="form-label' . (!empty($o['required']) ? ' required' : '') . '" for="f_' . e(field_id($name)) . '">' . e($label) . '</label>' : '')
        . $control
        . ($err ? '<div class="invalid-feedback d-block">' . e($err) . '</div>' : '')
        . ($hint ? '<small class="form-hint">' . e($hint) . '</small>' : '')
        . '</div>';
}

function field_id(string $name): string
{
    return preg_replace('/[^a-zA-Z0-9_-]/', '_', $name);
}

function field_value(string $name, mixed $value): mixed
{
    $o = old($name);
    return $o !== null ? $o : $value;
}

/** Text-like input. $o: type, required, placeholder, hint, icon, maxlength, prefix, suffix, attrs */
function form_input(string $name, string $label, mixed $value = '', array $o = []): string
{
    $err = error_for($name);
    $a = [
        'type'        => $o['type'] ?? 'text',
        'name'        => $name,
        'id'          => 'f_' . field_id($name),
        'value'       => ($o['type'] ?? '') === 'password' ? '' : (string) field_value($name, $value),
        'class'       => 'form-control' . ($err ? ' is-invalid' : '') . (isset($o['class']) ? ' ' . $o['class'] : ''),
        'placeholder' => $o['placeholder'] ?? null,
        'required'    => !empty($o['required']),
        'maxlength'   => $o['maxlength'] ?? (in_array($o['type'] ?? 'text', ['text', 'email', 'url', 'tel', 'search'], true) ? 255 : null),
        'autocomplete'=> $o['autocomplete'] ?? null,
        'step'        => $o['step'] ?? null,
        'min'         => $o['min'] ?? null,
        'max'         => $o['max'] ?? null,
    ] + ($o['attrs'] ?? []);
    $control = '<input' . attrs($a) . '>';
    if (!empty($o['icon'])) {
        $control = '<div class="input-icon"><span class="input-icon-addon">' . icon($o['icon']) . '</span>' . $control . '</div>';
    } elseif (!empty($o['prefix']) || !empty($o['suffix'])) {
        $control = '<div class="input-group">'
            . (!empty($o['prefix']) ? '<span class="input-group-text">' . e($o['prefix']) . '</span>' : '')
            . $control
            . (!empty($o['suffix']) ? '<span class="input-group-text">' . e($o['suffix']) . '</span>' : '')
            . '</div>';
    }
    return field_wrap($name, $label, $control, $o);
}

function form_money(string $name, string $label, mixed $value = '', array $o = []): string
{
    if (!values_enabled()) {
        return '';
    }
    return form_input($name, $label, $value === null ? '' : $value, $o + ['type' => 'number', 'step' => '0.01', 'min' => '0', 'prefix' => setting('business.currency_symbol', '£')]);
}

/** Auto-growing textarea. $o['editor'] = true turns it into a HugeRTE rich-text editor. */
function form_textarea(string $name, string $label, mixed $value = '', array $o = []): string
{
    $err = error_for($name);
    $a = [
        'name'        => $name,
        'id'          => 'f_' . field_id($name),
        'class'       => 'form-control' . ($err ? ' is-invalid' : ''),
        'rows'        => $o['rows'] ?? 3,
        'placeholder' => $o['placeholder'] ?? null,
        'required'    => !empty($o['required']),
        'data-bs-toggle' => empty($o['editor']) ? 'autosize' : null,
        'data-editor' => !empty($o['editor']) ? '1' : null,
    ];
    return field_wrap($name, $label, '<textarea' . attrs($a) . '>' . e(field_value($name, $value)) . '</textarea>', $o);
}

/**
 * Advanced select (Tom Select is attached to every .form-select by assets/js/app.js).
 * $options: [value => label] or [value => ['label' => .., 'color' => .., 'icon' => ..]]
 * $o: multiple, required, placeholder, empty (label for "none" option), create (allow new values), hint
 */
function form_select(string $name, string $label, array $options, mixed $selected = null, array $o = []): string
{
    $err = error_for($name);
    $multiple = !empty($o['multiple']);
    $selected = field_value(rtrim($name, '[]'), $selected);
    $sel = array_map('strval', is_array($selected) ? $selected : [$selected]);
    $a = [
        'name'             => $name . ($multiple && !str_ends_with($name, '[]') ? '[]' : ''),
        'id'               => 'f_' . field_id($name),
        'class'            => 'form-select' . ($err ? ' is-invalid' : ''),
        'multiple'         => $multiple,
        'required'         => !empty($o['required']),
        'data-placeholder' => $o['placeholder'] ?? null,
        'data-create'      => !empty($o['create']) ? '1' : null,
        'data-remote'      => $o['remote'] ?? null,
        'data-submit-on-change' => !empty($o['autosubmit']) ? '1' : null,
    ] + ($o['attrs'] ?? []);
    $html = '<select' . attrs($a) . '>';
    if (!$multiple && array_key_exists('empty', $o)) {
        $html .= '<option value="">' . e($o['empty']) . '</option>';
    }
    foreach ($options as $value => $opt) {
        $lbl = is_array($opt) ? ($opt['label'] ?? '') : $opt;
        $data = [];
        if (is_array($opt)) {
            $data['disabled'] = !empty($opt['disabled']);
            if (!empty($opt['color'])) {
                $data['data-color'] = hex_color($opt['color']);
            }
            if (!empty($opt['icon'])) {
                $data['data-icon'] = preg_replace('/[^a-z0-9-]/', '', $opt['icon']);
            }
            if (!empty($opt['sub'])) {
                $data['data-sub'] = $opt['sub'];
            }
        }
        $html .= '<option' . attrs(['value' => (string) $value, 'selected' => in_array((string) $value, $sel, true)] + $data) . '>' . e($lbl) . '</option>';
    }
    // keep custom values (Tom Select "create") selected after a failed POST
    foreach ($sel as $s) {
        if ($s !== '' && !empty($o['create']) && !array_key_exists($s, $options)) {
            $html .= '<option value="' . e($s) . '" selected>' . e($s) . '</option>';
        }
    }
    return field_wrap(rtrim($name, '[]'), $label, $html . '</select>', $o);
}

/** Coloris colour picker, pre-loaded with the Tabler palette as swatches. */
function form_color(string $name, string $label, ?string $value = '#066fd1', array $o = []): string
{
    $err = error_for($name);
    $v = hex_color((string) field_value($name, $value), '#066fd1');
    $control = '<div class="input-group"><span class="input-group-text p-1"><span class="avatar avatar-xs rounded" data-color-preview style="background:' . $v . '"></span></span>'
        . '<input' . attrs([
            'type' => 'text', 'name' => $name, 'id' => 'f_' . field_id($name), 'value' => $v,
            'class' => 'form-control' . ($err ? ' is-invalid' : ''), 'data-coloris' => true,
            'pattern' => '#[0-9a-fA-F]{6}', 'maxlength' => 7, 'required' => !empty($o['required']),
        ]) . '></div>';
    return field_wrap($name, $label, $control, $o);
}

/** Tabler .form-colorinput swatch picker (radio). */
function form_swatches(string $name, string $label, ?string $value, array $o = []): string
{
    $palette = $o['palette'] ?? tabler_palette();
    $v = hex_color((string) field_value($name, $value), '');
    $html = '<div class="row g-2">';
    foreach ($palette as $pname => $hex) {
        $html .= '<div class="col-auto"><label class="form-colorinput" title="' . e(ucfirst($pname)) . '">'
            . '<input' . attrs(['name' => $name, 'type' => 'radio', 'value' => $hex, 'class' => 'form-colorinput-input', 'checked' => $v === $hex]) . '>'
            . '<span class="form-colorinput-color" style="background-color:' . $hex . '"></span></label></div>';
    }
    return field_wrap($name, $label, $html . '</div>', $o);
}

function tabler_palette(): array
{
    return [
        'blue' => '#066fd1', 'azure' => '#4299e1', 'indigo' => '#4263eb', 'purple' => '#ae3ec9', 'pink' => '#d6336c',
        'red' => '#d63939', 'orange' => '#f76707', 'yellow' => '#f59f00', 'lime' => '#74b816', 'green' => '#2fb344',
        'teal' => '#0ca678', 'cyan' => '#17a2b8', 'gray' => '#868e96', 'dark' => '#182433',
    ];
}

function form_switch(string $name, string $label, mixed $checked = false, array $o = []): string
{
    $v = old($name) !== null ? (old($name) === '1' || old($name) === 'on') : (bool) $checked;
    return '<div class="mb-3"><label class="form-check form-switch' . (!empty($o['large']) ? ' form-switch-lg' : '') . '">'
        . '<input type="hidden" name="' . e($name) . '" value="0">'
        . '<input' . attrs(['class' => 'form-check-input', 'type' => 'checkbox', 'name' => $name, 'value' => '1', 'checked' => $v]) . '>'
        . '<span class="form-check-label">' . e($label) . '</span>'
        . (!empty($o['hint']) ? '<span class="form-check-description">' . e($o['hint']) . '</span>' : '')
        . '</label></div>';
}

/** Date picker (Tabler datepicker / Vanilla Calendar Pro). Value Y-m-d. */
function form_date(string $name, string $label, ?string $value = '', array $o = []): string
{
    $err = error_for($name);
    $v = (string) field_value($name, $value ? substr((string) $value, 0, 10) : '');
    $control = '<div class="input-icon"><span class="input-icon-addon">' . icon('calendar') . '</span>'
        . '<input' . attrs([
            'type' => 'text', 'name' => $name, 'id' => 'f_' . field_id($name), 'value' => $v, 'autocomplete' => 'off',
            'class' => 'form-control' . ($err ? ' is-invalid' : ''), 'data-bs-toggle' => 'datepicker', 'data-bs-date-format' => 'iso', 'placeholder' => 'YYYY-MM-DD',
            'required' => !empty($o['required']), 'pattern' => '\d{4}-\d{2}-\d{2}',
        ]) . '></div>';
    return field_wrap($name, $label, $control, $o);
}

/** Date (Tabler datepicker) + time input pair; read back with datetime_in(). */
function form_datetime(string $name, string $label, ?string $value = '', array $o = []): string
{
    $err = error_for($name);
    $old = old($name);
    $date = is_array($old) ? (string) ($old['date'] ?? '') : ($value ? substr((string) $value, 0, 10) : '');
    $time = is_array($old) ? (string) ($old['time'] ?? '') : ($value ? substr((string) $value, 11, 5) : ($o['default_time'] ?? ''));
    $control = '<div class="input-group">'
        . '<span class="input-group-text">' . icon('calendar') . '</span>'
        . '<input' . attrs(['type' => 'text', 'name' => $name . '[date]', 'id' => 'f_' . field_id($name), 'value' => $date, 'autocomplete' => 'off', 'class' => 'form-control' . ($err ? ' is-invalid' : ''), 'data-bs-toggle' => 'datepicker', 'data-bs-date-format' => 'iso', 'placeholder' => 'YYYY-MM-DD', 'required' => !empty($o['required']), 'pattern' => '\d{4}-\d{2}-\d{2}']) . '>'
        . '<span class="input-group-text">' . icon('clock') . '</span>'
        . '<input' . attrs(['type' => 'time', 'name' => $name . '[time]', 'value' => $time, 'class' => 'form-control', 'style' => 'max-width:8rem']) . '>'
        . '</div>';
    return field_wrap($name, $label, $control, $o);
}

/** Tabler .form-selectgroup – big pill/box radio buttons. $options value => [label, icon, color] */
function form_selectgroup(string $name, string $label, array $options, mixed $selected = null, array $o = []): string
{
    $sel = (string) field_value($name, $selected);
    $html = '<div class="form-selectgroup' . (!empty($o['boxes']) ? ' form-selectgroup-boxes d-flex flex-column flex-md-row' : '') . '">';
    foreach ($options as $value => $opt) {
        $opt = is_array($opt) ? $opt : ['label' => $opt];
        $c = !empty($opt['color']) ? hex_color($opt['color']) : null;
        $html .= '<label class="form-selectgroup-item' . (!empty($o['boxes']) ? ' flex-fill' : '') . '">'
            . '<input' . attrs(['type' => 'radio', 'name' => $name, 'value' => (string) $value, 'class' => 'form-selectgroup-input', 'checked' => $sel === (string) $value, 'required' => !empty($o['required'])]) . '>'
            . '<span class="form-selectgroup-label d-flex align-items-center' . (!empty($o['boxes']) ? ' p-3' : '') . '">'
            . ($c ? '<span class="me-2">' . status_dot($c) . '</span>' : '')
            . (!empty($opt['icon']) ? icon($opt['icon'], 'me-2') : '')
            . '<span>' . e($opt['label']) . (!empty($opt['sub']) ? '<span class="d-block small text-secondary">' . e($opt['sub']) . '</span>' : '') . '</span>'
            . '</span></label>';
    }
    return field_wrap($name, $label, $html . '</div>', $o);
}

/** Range slider (Tabler .form-range) with live value badge. */
function form_range(string $name, string $label, int $value, int $min = 1, int $max = 10, array $o = []): string
{
    $v = (int) field_value($name, $value);
    $control = '<div class="d-flex align-items-center gap-3"><input' . attrs(['type' => 'range', 'class' => 'form-range', 'name' => $name, 'id' => 'f_' . field_id($name), 'min' => $min, 'max' => $max, 'step' => 1, 'value' => $v, 'data-range-output' => '#ro_' . field_id($name)]) . '>'
        . '<span class="badge bg-primary-lt fs-4" id="ro_' . e(field_id($name)) . '">' . $v . '</span></div>';
    return field_wrap($name, $label, $control, $o);
}

/** Icon slug input with live Tabler icon preview. */
function form_icon(string $name, string $label, ?string $value = 'point', array $o = []): string
{
    $v = preg_replace('/[^a-z0-9-]/', '', (string) field_value($name, $value));
    $control = '<div class="input-group"><span class="input-group-text" data-icon-preview>' . icon($v ?: 'point') . '</span>'
        . '<input' . attrs(['type' => 'text', 'name' => $name, 'id' => 'f_' . field_id($name), 'value' => $v, 'class' => 'form-control', 'data-icon-input' => true, 'pattern' => '[a-z0-9\-]+', 'maxlength' => 60]) . '>'
        . '<a class="input-group-text" href="https://tabler.io/icons" target="_blank" rel="noopener" title="Browse icons">' . icon('external-link') . '</a></div>';
    return field_wrap($name, $label, $control, $o + ['hint' => 'Any Tabler Icons name, e.g. bulb, speaker, truck']);
}

/* ==========================================================================
 * Common lookups for selects
 * ======================================================================== */

function options_users(bool $activeOnly = true): array
{
    $rows = DB::all('SELECT id, first_name, last_name, color, job_title FROM users WHERE deleted_at IS NULL' . ($activeOnly ? ' AND is_active = 1' : '') . ' ORDER BY first_name, last_name');
    $out = [];
    foreach ($rows as $r) {
        $out[$r['id']] = ['label' => full_name($r), 'color' => $r['color'] ?: '#066fd1', 'sub' => $r['job_title']];
    }
    return $out;
}

/** Generic [id => [label, color]] list from a lookup table with name/color/sort_order. */
function options_lookup(string $table, bool $withColor = true, string $order = 'sort_order, name'): array
{
    DB::assertIdent($table);
    if (!preg_match('/^[a-z_, ]+$/', $order)) {
        $order = 'name';
    }
    $rows = DB::all('SELECT * FROM `' . $table . '` ORDER BY ' . $order);
    $out = [];
    foreach ($rows as $r) {
        $out[$r['id']] = $withColor && isset($r['color']) ? ['label' => $r['name'], 'color' => $r['color'], 'icon' => $r['icon'] ?? null] : $r['name'];
    }
    return $out;
}

/* ==========================================================================
 * Branding & theme (Admin › Settings › Appearance)
 * ======================================================================== */

/** Tabler theme bases (tabler-themes.css) and the corner radius choices. */
const THEME_BASES = ['slate' => 'Slate', 'gray' => 'Gray', 'zinc' => 'Zinc', 'neutral' => 'Neutral', 'stone' => 'Stone', 'mist' => 'Mist'];
const THEME_RADII = ['0' => '0px – square', '0.5' => '3px – subtle', '1' => '6px – default'];

/** data-bs-theme-base / data-bs-theme-radius attributes for <html>. */
function theme_attrs(): string
{
    $base = APP_INSTALLED ? (string) setting('appearance.theme_base', 'slate') : 'slate';
    $radius = APP_INSTALLED ? (string) setting('appearance.radius', '1') : '1';
    return attrs([
        'data-bs-theme-base'   => array_key_exists($base, THEME_BASES) ? $base : 'slate',
        'data-bs-theme-radius' => array_key_exists($radius, THEME_RADII) ? $radius : '1',
    ]);
}

/** Absolute path of the uploaded logo, or null when none is set. */
function brand_logo_path(string $kind = 'logo'): ?string
{
    if (!in_array($kind, ['logo', 'background'], true)) {
        return null;
    }
    $file = APP_INSTALLED ? (string) setting('appearance.' . $kind . '_file', '') : '';
    if (!preg_match('/^' . $kind . '-[a-f0-9]{16}\.(png|jpg|webp|gif)$/', $file)) {
        return null;
    }
    $path = upload_dir() . '/branding/' . $file;
    return is_file($path) ? $path : null;
}

/** Brand mark: the uploaded logo picture, or the icon avatar. */
function brand_mark(string $size = 'sm', string $class = ''): string
{
    if (brand_logo_path()) {
        $file = (string) setting('appearance.logo_file');
        return '<img src="' . e(url('logo', ['v' => substr($file, 5, 8)])) . '" alt="' . e((string) setting('business.name', 'Logo')) . '" class="app-brand-logo app-brand-logo-' . e($size) . ($class ? ' ' . e($class) : '') . '">';
    }
    $icon = APP_INSTALLED ? (string) setting('appearance.logo_icon', 'box-seam') : 'box-seam';
    return '<span class="avatar avatar-' . e($size) . ' app-brand-mark' . ($class ? ' ' . e($class) : '') . '">' . icon($icon) . '</span>';
}
