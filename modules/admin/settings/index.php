<?php
defined('APP_ROOT') || exit;
require_perm('admin.settings');
require_once __DIR__ . '/../_lib.php';
require_once APP_ROOT . '/modules/assets/_lib.php';
require_once APP_ROOT . '/modules/assets/_tag_rebuild.php';
require_once APP_ROOT . '/app/lib/ProductionCalendar.php';

$tab = enum_in('tab', ['business', 'appearance', 'security', 'danger'], 'business', 'get');
if ($tab === 'danger' && !is_admin()) {
    abort(403, 'Only administrators can reset all products.');
}
$defaults = require APP_ROOT . '/app/config/modules.php';
$dateFormats = [
    'd M Y'  => date('d M Y') . '  (d M Y)',
    'j M Y'  => date('j M Y') . '  (j M Y)',
    'd/m/Y'  => date('d/m/Y') . '  (d/m/Y)',
    'm/d/Y'  => date('m/d/Y') . '  (m/d/Y)',
    'Y-m-d'  => date('Y-m-d') . '  (Y-m-d)',
    'D j M Y'=> date('D j M Y') . '  (D j M Y)',
    'j F Y'  => date('j F Y') . '  (j F Y)',
];
$currencies = ['GBP' => 'GBP — Pound sterling', 'EUR' => 'EUR — Euro', 'USD' => 'USD — US dollar', 'AUD' => 'AUD — Australian dollar', 'CAD' => 'CAD — Canadian dollar', 'NZD' => 'NZD — New Zealand dollar', 'ZAR' => 'ZAR — South African rand', 'CHF' => 'CHF — Swiss franc', 'SEK' => 'SEK — Swedish krona', 'NOK' => 'NOK — Norwegian krone', 'DKK' => 'DKK — Danish krone', 'JPY' => 'JPY — Japanese yen', 'INR' => 'INR — Indian rupee', 'AED' => 'AED — UAE dirham'];
$timezones = DateTimeZone::listIdentifiers();
$fonts = ['sans-serif' => 'Sans-serif', 'serif' => 'Serif', 'monospace' => 'Monospace', 'comic' => 'Comic'];

/** Save $values (key => ?string) and return the keys that changed. */
$save = function (array $values): array {
    $changed = [];
    foreach ($values as $key => $value) {
        $value = $value === '' ? null : $value;
        $old = DB::value('SELECT `value` FROM settings WHERE `key` = ?', [$key]);
        $old = $old === '' ? null : $old;
        if ($old !== $value) {
            setting_set($key, $value);
            $changed[] = $key;
        }
    }
    return $changed;
};

if (is_post()) {
    $section = enum_in('section', ['business', 'appearance', 'logo', 'logo_remove', 'background', 'background_remove', 'rebuild_tags', 'production_calendar', 'production_calendar_remove', 'audit_retention', 'audit_prune', 'reset_products'], '');
    if ($section === 'reset_products') {
        if (!is_admin()) {
            abort(403, 'Only administrators can reset all products.');
        }
        if (!csrf_valid()) {
            abort(419, 'Your form expired. Refresh the page and try again.');
        }
        if (($_POST['confirm_reset'] ?? null) !== 'DELETE ALL PRODUCTS'
            || ($_POST['acknowledge_reset'] ?? null) !== '1') {
            flash('danger', 'Type DELETE ALL PRODUCTS exactly and acknowledge the irreversible loss of inventory and show product history.');
            redirect('admin/settings', ['tab' => 'danger']);
        }
        try {
            $counts = admin_reset_products();
            flash('success', 'Permanently deleted ' . number_format($counts['asset_types']) . ' products and '
                . number_format($counts['assets']) . ' stock records. Product history was cleared from every show.');
        } catch (Throwable $ex) {
            error_log('Product reset failed: ' . $ex->getMessage());
            flash('danger', 'Nothing changed. Product reset failed; check the server log and database migrations before retrying.');
        }
        redirect('admin/settings', ['tab' => 'danger']);
    }
    if ($section === 'audit_retention') {
        $days = int_in('audit_retention_days');
        if ($days === null || $days < 1 || $days > 3650) {
            fail_back(['audit_retention_days' => 'Enter a number of days between 1 and 3650.'], 'admin/settings?tab=security');
        }
        $changed = $save(['audit.retention_days' => $days === 7 ? null : (string) $days]);
        if ($changed) {
            audit('settings.update', 'settings', null, ['section' => $section, 'keys' => $changed]);
            flash('success', 'Audit log retention saved.');
        } else {
            flash('info', 'Nothing changed.');
        }
        redirect('admin/settings', ['tab' => 'security']);
    }
    if ($section === 'audit_prune') {
        $deleted = audit_prune(true);
        audit('audit.prune', 'audit', null, ['deleted' => $deleted, 'retention_days' => audit_retention_days()]);
        flash('success', 'Deleted ' . number_format($deleted) . ' audit log entr' . ($deleted === 1 ? 'y' : 'ies') . ' older than ' . audit_retention_days() . ' day' . (audit_retention_days() === 1 ? '' : 's') . '.');
        redirect('admin/settings', ['tab' => 'security']);
    }
    if ($section === 'production_calendar' || $section === 'production_calendar_remove') {
        $old = ProductionCalendar::path();
        if ($section === 'production_calendar') {
            $f = $_FILES['production_calendar'] ?? null;
            [$ext, $error] = ProductionCalendar::validate(is_array($f) ? $f : null);
            if ($error) {
                fail_back(['production_calendar' => $error], 'admin/settings?tab=business');
            }
            setting_set(ProductionCalendar::SETTING, ProductionCalendar::store($f['tmp_name'], $ext));
            flash('success', 'Production calendar uploaded.');
        } else {
            setting_set(ProductionCalendar::SETTING, null);
            flash('success', 'Production calendar removed.');
        }
        if ($old && is_file($old)) {
            @unlink($old);
        }
        audit('settings.update', 'settings', null, ['section' => $section]);
        redirect('admin/settings', ['tab' => 'business']);
    }
    if ($section === 'rebuild_tags') {
        if (input('confirm_rebuild') !== 'REBUILD') {
            flash('danger', 'Type REBUILD to confirm the operation.');
        } else {
            try {
                $count = assets_rebuild_tags();
                flash('success', 'Regenerated tags and barcodes for ' . $count . ' stock records. Reprint all stock labels.');
            } catch (DomainException $ex) {
                flash('danger', 'Nothing changed: ' . $ex->getMessage());
            }
        }
        redirect('admin/settings', ['tab' => 'business']);
    }
    if (in_array($section, ['logo', 'logo_remove', 'background', 'background_remove'], true)) {
        $kind = str_starts_with($section, 'background') ? 'background' : 'logo';
        $old = brand_logo_path($kind);
        if (!str_ends_with($section, '_remove')) {
            $f = $_FILES[$kind] ?? null;
            $types = [IMAGETYPE_PNG => 'png', IMAGETYPE_JPEG => 'jpg', IMAGETYPE_WEBP => 'webp', IMAGETYPE_GIF => 'gif'];
            $mimes = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'webp' => 'image/webp', 'gif' => 'image/gif'];
            if (!is_array($f) || !is_string($f['tmp_name'] ?? null) || ($f['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) {
                fail_back([$kind => 'Please choose an image to upload.'], 'admin/settings?tab=appearance');
            }
            if ((int) $f['size'] > 2 * 1024 * 1024) {
                fail_back([$kind => 'The image must be 2 MB or smaller.'], 'admin/settings?tab=appearance');
            }
            $info = @getimagesize($f['tmp_name']);
            $ext = $info ? ($types[$info[2]] ?? null) : null;
            $mime = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
            if (!$ext || $mime !== $mimes[$ext] || $info[0] < 16 || $info[1] < 16 || $info[0] > 4000 || $info[1] > 4000) {
                fail_back([$kind => 'Upload a PNG, JPG, WebP or GIF image between 16 and 4000 pixels.'], 'admin/settings?tab=appearance');
            }
            $dir = upload_dir() . '/branding';
            if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
                throw new RuntimeException('Could not create ' . $dir);
            }
            $name = $kind . '-' . bin2hex(random_bytes(8)) . '.' . $ext;
            if (!move_uploaded_file($f['tmp_name'], $dir . '/' . $name)) {
                throw new RuntimeException('Could not store the uploaded logo.');
            }
            @chmod($dir . '/' . $name, 0640);
            setting_set('appearance.' . $kind . '_file', $name);
            flash('success', ucfirst($kind) . ' uploaded.');
        } else {
            setting_set('appearance.' . $kind . '_file', null);
            flash('success', ucfirst($kind) . ' removed.');
        }
        if ($old && is_file($old)) {
            @unlink($old);
        }
        audit('settings.update', 'settings', null, ['section' => $section]);
        redirect('admin/settings', ['tab' => 'appearance']);
    }
    $errors = [];
    $values = [];
    if ($section === 'business') {
        $values = [
            'business.name'            => str_in('business_name', 120),
            'business.production_contact_label' => str_in('business_production_contact_label', 120) ?: 'Production Electrician',
            'business.values_enabled'  => bool_in('business_values_enabled') ? '1' : '0',
            'business.timezone'        => enum_in('business_timezone', $timezones, 'UTC'),
            'business.date_format'     => enum_in('business_date_format', array_keys($dateFormats), 'd M Y'),
            'business.email'           => email_in('business_email'),
            'business.phone'           => str_in('business_phone', 50),
            'business.address'         => str_in('business_address', 500),
            'assets.barcode_format'     => enum_in('assets_barcode_format', array_keys(assets_barcode_types()), 'CODE_128'),
        ];
        // Hidden currency controls cannot overwrite the saved currency, including on re-enable.
        if (values_enabled() && $values['business.values_enabled'] === '1') {
            $values['business.currency'] = enum_in('business_currency', array_keys($currencies), 'GBP');
            $values['business.currency_symbol'] = str_in('business_currency_symbol', 5);
        }
        if ($values['business.name'] === '') {
            $errors['business_name'] = 'Please enter the business name.';
        }
        if (isset($values['business.currency_symbol']) && $values['business.currency_symbol'] === '') {
            $errors['business_currency_symbol'] = 'Please enter a currency symbol, e.g. £.';
        }
        if (str_in('business_email', 190) !== '' && $values['business.email'] === '') {
            $errors['business_email'] = 'Please enter a valid email address.';
        }
    } elseif ($section === 'appearance') {
        $values = [
            'appearance.primary'   => color_in('appearance_primary', '#066fd1'),
            'appearance.logo_icon' => icon_in('appearance_logo_icon', 'box-seam'),
            'appearance.font'      => enum_in('appearance_font', array_keys($fonts), 'sans-serif'),
            'appearance.navbar'    => enum_in('appearance_navbar', ['light', 'dark'], 'light'),
            'appearance.theme_base'=> enum_in('appearance_theme_base', array_keys(THEME_BASES), 'slate'),
            'appearance.radius'    => enum_in('appearance_radius', array_map('strval', array_keys(THEME_RADII)), '1'),
            'appearance.module_colors' => bool_in('appearance_module_colors') ? null : '0',
            'appearance.footer'    => str_in('appearance_footer', 250),
        ];
        foreach (['appearance.primary' => '#066fd1', 'appearance.logo_icon' => 'box-seam', 'appearance.font' => 'sans-serif', 'appearance.navbar' => 'light', 'appearance.theme_base' => 'slate', 'appearance.radius' => '1'] as $k => $default) {
            if (strtolower((string) $values[$k]) === $default) {
                $values[$k] = null;
            }
        }
        foreach ($defaults as $key => $def) {
            if (!empty($def['hidden'])) {
                continue;
            }
            $label = str_in("module_{$key}_label", 40);
            $color = color_in("module_{$key}_color", $def['color']);
            $icon = icon_in("module_{$key}_icon", $def['icon']);
            // Store only real overrides so future changes to the defaults still apply.
            $values["module.$key.label"] = $label === $def['label'] ? null : $label;
            $values["module.$key.color"] = strtolower($color) === strtolower($def['color']) ? null : $color;
            $values["module.$key.icon"] = $icon === $def['icon'] ? null : $icon;
            $values["module.$key.enabled"] = $key === 'admin' || bool_in("module_{$key}_enabled") ? null : '0';
        }
    } else {
        abort(400);
    }
    if ($errors) {
        fail_back($errors, 'admin/settings?tab=' . $section);
    }
    $changed = $section === 'business'
        ? DB::transaction(function () use ($save, $values) { assets_lock_identifiers(); return $save($values); })
        : $save($values);
    if ($changed) {
        audit('settings.update', 'settings', null, ['section' => $section, 'keys' => $changed]);
        flash('success', count($changed) . ' setting' . (count($changed) === 1 ? '' : 's') . ' saved.');
    } else {
        flash('info', 'Nothing changed.');
    }
    redirect('admin/settings', ['tab' => $section]);
}

$script = <<<'JS'
document.addEventListener('input', function (ev) {
    var row = ev.target.closest('[data-module-row]');
    if (!row) { return; }
    var card = row.querySelector('[data-preview]');
    var label = row.querySelector('[name$="_label"]').value || row.getAttribute('data-default-label');
    var color = row.querySelector('[name$="_color"]').value;
    var icon = (row.querySelector('[name$="_icon"]').value || 'point').replace(/[^a-z0-9-]/g, '');
    if (/^#[0-9a-fA-F]{6}$/.test(color)) {
        card.style.setProperty('--tblr-card-gradient', color + ', ' + color + '99');
        card.querySelector('.avatar').style.color = color;
        card.querySelector('.avatar').style.backgroundColor = color + '22';
    }
    card.querySelector('[data-preview-label]').textContent = label;
    card.querySelector('.avatar i').className = 'ti ti-' + icon + ' icon';
});
document.addEventListener('change', function (ev) {
    var row = ev.target.closest('[data-module-row]');
    if (row && ev.target.type === 'checkbox') {
        row.querySelector('[data-preview]').classList.toggle('opacity-50', !ev.target.checked);
    }
});
JS;

page([
    'title'   => 'Settings',
    'scripts' => $tab === 'appearance' ? [$script] : [],
]);
$cfg = (array) config('security', []);
?>
<div class="card">
    <div class="card-header">
        <?= tabs([
            'business'   => ['label' => 'Business', 'url' => url('admin/settings', ['tab' => 'business']), 'icon' => 'building-store'],
            'appearance' => ['label' => 'Appearance', 'url' => url('admin/settings', ['tab' => 'appearance']), 'icon' => 'palette'],
            'security'   => ['label' => 'Security', 'url' => url('admin/settings', ['tab' => 'security']), 'icon' => 'lock'],
        ] + (is_admin() ? [
            'danger' => ['label' => 'Danger zone', 'url' => url('admin/settings', ['tab' => 'danger']), 'icon' => 'alert-triangle'],
        ] : []), $tab) ?>
    </div>

<?php if ($tab === 'business'): ?>
    <form method="post" action="<?= e(url('admin/settings', ['tab' => 'business'])) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="section" value="business">
        <div class="card-body">
            <div class="row">
                <div class="col-md-6">
                    <?= form_input('business_name', 'Business name', setting('business.name', ''), ['required' => true, 'maxlength' => 120, 'icon' => 'building-store', 'hint' => 'Shown in the navigation bar, page titles and sign-in page.']) ?>
                    <?= form_input('business_production_contact_label', 'Production contact label', setting('business.production_contact_label', 'Production Electrician'), ['maxlength' => 120, 'hint' => 'Company-preferred label for the free-text show contact. Leave blank for Production Electrician.']) ?>
                    <?= form_switch('business_values_enabled', 'Enable financial prices and asset values', values_enabled(), ['hint' => 'Disable to hide financial fields, reports and documents across this instance. Existing amounts are preserved.']) ?>
                    <?php if (values_enabled()): ?>
                    <div class="row">
                        <div class="col-8"><?= form_select('business_currency', 'Currency', $currencies, setting('business.currency', 'GBP')) ?></div>
                        <div class="col-4"><?= form_input('business_currency_symbol', 'Symbol', setting('business.currency_symbol', '£'), ['required' => true, 'maxlength' => 5]) ?></div>
                    </div>
                    <?php endif; ?>
                    <?= form_select('business_timezone', 'Time zone', array_combine($timezones, $timezones), setting('business.timezone', 'UTC'), ['hint' => 'Used for all dates and times. Current server time: ' . date('H:i')]) ?>
                    <?= form_select('business_date_format', 'Date format', $dateFormats, setting('business.date_format', 'd M Y')) ?>
                </div>
                <div class="col-md-6">
                    <?= form_input('business_email', 'Email', setting('business.email', ''), ['type' => 'email', 'icon' => 'mail', 'maxlength' => 190]) ?>
                    <?= form_input('business_phone', 'Phone', setting('business.phone', ''), ['icon' => 'phone', 'maxlength' => 50]) ?>
                    <?= form_textarea('business_address', 'Address', setting('business.address', ''), ['rows' => 4, 'maxlength' => 500]) ?>
                    <?= form_select('assets_barcode_format', 'Universal product barcode format', assets_barcode_types(), assets_barcode_format(), ['hint' => 'Applied to newly generated stock barcodes. Existing stock labels retain their format; show labels always use PDF417.']) ?>
                </div>
            </div>
        </div>
        <div class="card-footer text-end">
            <button type="submit" class="btn btn-primary"><?= icon('device-floppy') ?> Save business settings</button>
        </div>
    </form>

    <div class="card-body border-top" id="production-calendar">
        <h3 class="card-title">Production calendar</h3>
        <?php $calendarPath = ProductionCalendar::path(); ?>
        <?php if ($calendarPath): ?>
            <p class="mb-2"><?= icon(ProductionCalendar::isPdf($calendarPath) ? 'file-type-pdf' : 'photo', 'me-1') ?>A <?= ProductionCalendar::isPdf($calendarPath) ? 'PDF' : 'image' ?> is shown on the dashboard. <a href="<?= e(url('', ['production_calendar' => 1])) ?>" target="_blank" rel="noopener">Open current file</a></p>
        <?php else: ?>
            <p class="text-secondary mb-2">No production calendar uploaded. When set, it is previewed on everyone's dashboard.</p>
        <?php endif; ?>
        <form method="post" action="<?= e(url('admin/settings', ['tab' => 'business'])) ?>" enctype="multipart/form-data">
            <?= csrf_field() ?>
            <input type="hidden" name="section" value="production_calendar">
            <?php $calendarErr = error_for('production_calendar'); ?>
            <div class="input-group">
                <input type="file" name="production_calendar" id="f_production_calendar" class="form-control<?= $calendarErr ? ' is-invalid' : '' ?>" accept="application/pdf,image/png,image/jpeg,image/webp" required aria-label="Production calendar file">
                <button type="submit" class="btn btn-primary"><?= icon('upload', 'me-1') ?><?= $calendarPath ? 'Replace' : 'Upload' ?></button>
            </div>
            <?php if ($calendarErr): ?><div class="invalid-feedback d-block"><?= e($calendarErr) ?></div><?php endif; ?>
            <small class="form-hint">PDF, PNG, JPG or WebP up to 10 MB. Only signed-in users can view it.</small>
        </form>
        <?php if ($calendarPath): ?>
            <div class="mt-2"><?= post_button(url('admin/settings', ['tab' => 'business']), 'Remove production calendar', 'trash', 'btn-outline-danger', ['section' => 'production_calendar_remove'], 'Remove the production calendar from the dashboard?') ?></div>
        <?php endif; ?>
    </div>

    <div class="card-body border-top">
        <h3 class="card-title">Regenerate stock tags and barcodes</h3>
        <p>Back up the database first. This changes every stock tag and barcode, including archived and deleted stock. All existing stock labels must be reprinted; old labels may no longer scan. Manufacturer serials and historical receipts are not changed.</p>
        <p>Set numeric tags on the product and every category in its hierarchy first. Their digits are concatenated; serial units append a sequence starting at 1. Bulk and untracked stock of the same product share a code. Any collision, missing tag, incompatible barcode format or duplicate symbology blocks the entire operation.</p>
        <form method="post" action="<?= e(url('admin/settings', ['tab' => 'business'])) ?>" data-confirm="Regenerate all stock tags and barcodes? Back up first and reprint all stock labels.">
            <?= csrf_field() ?>
            <input type="hidden" name="section" value="rebuild_tags">
            <label class="form-label" for="confirm-rebuild">Type REBUILD to confirm</label>
            <input class="form-control mb-2" id="confirm-rebuild" name="confirm_rebuild" required autocomplete="off" pattern="REBUILD">
            <button type="submit" class="btn btn-danger">Regenerate all stock tags and barcodes</button>
        </form>
    </div>

<?php elseif ($tab === 'appearance'): ?>
    <div class="card-body border-bottom">
        <h3 class="card-title">Logo</h3>
        <div class="row align-items-center g-3">
            <div class="col-auto">
                <div class="app-logo-preview"><?= brand_mark('xl') ?></div>
            </div>
            <div class="col">
                <form method="post" action="<?= e(url('admin/settings', ['tab' => 'appearance'])) ?>" enctype="multipart/form-data">
                    <?= csrf_field() ?>
                    <input type="hidden" name="section" value="logo">
                    <?php $logoErr = error_for('logo'); ?>
                    <div class="input-group">
                        <input type="file" name="logo" id="f_logo" class="form-control<?= $logoErr ? ' is-invalid' : '' ?>" accept="image/png,image/jpeg,image/webp,image/gif" required aria-label="Logo image">
                        <button type="submit" class="btn btn-primary"><?= icon('upload', 'me-1') ?>Upload logo</button>
                    </div>
                    <?php if ($logoErr): ?><div class="invalid-feedback d-block"><?= e($logoErr) ?></div><?php endif; ?>
                    <small class="form-hint">PNG, JPG, WebP or GIF up to 2 MB. A square or wide image with a transparent background works best. Shown in the navigation bar and on the sign-in page instead of the icon.</small>
                </form>
            </div>
            <?php if (brand_logo_path()): ?>
                <div class="col-auto">
                    <?= post_button(url('admin/settings', ['tab' => 'appearance']), 'Remove logo', 'trash', 'btn-outline-danger', ['section' => 'logo_remove'], 'Remove the logo and go back to the icon?') ?>
                </div>
            <?php endif; ?>
        </div>
    </div>
    <div class="card-body border-bottom">
        <h3 class="card-title">Sign-in background photo</h3>
        <form method="post" action="<?= e(url('admin/settings', ['tab' => 'appearance'])) ?>" enctype="multipart/form-data">
            <?= csrf_field() ?>
            <input type="hidden" name="section" value="background">
            <div class="input-group">
                <input type="file" name="background" class="form-control" accept="image/png,image/jpeg,image/webp,image/gif" required aria-label="Sign-in background photo">
                <button type="submit" class="btn btn-outline-primary"><?= icon('upload') ?> Upload background</button>
            </div>
            <?php if (error_for('background')): ?><div class="text-danger small mt-2"><?= e(error_for('background')) ?></div><?php endif; ?>
            <p class="form-hint">Raster images up to 2 MB and 4000 × 4000 pixels. A subtle overlay keeps the sign-in form readable.</p>
        </form>
        <?php if (brand_logo_path('background')): ?>
            <?= post_button(url('admin/settings', ['tab' => 'appearance']), 'Remove background', 'trash', 'btn-outline-danger', ['section' => 'background_remove'], 'Remove the sign-in background?') ?>
        <?php endif; ?>
    </div>
    <form method="post" action="<?= e(url('admin/settings', ['tab' => 'appearance'])) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="section" value="appearance">
        <div class="card-body">
            <h3 class="card-title">General</h3>
            <div class="row">
                <div class="col-md-3"><?= form_color('appearance_primary', 'Primary colour', setting('appearance.primary', '#066fd1'), ['hint' => 'Used on pages outside a module (dashboard, account).']) ?></div>
                <div class="col-md-3"><?= form_icon('appearance_logo_icon', 'Logo icon', setting('appearance.logo_icon', 'box-seam')) ?></div>
                <div class="col-md-3"><?= form_select('appearance_font', 'Font', $fonts, setting('appearance.font', 'sans-serif')) ?></div>
                <div class="col-md-3"><?= form_selectgroup('appearance_navbar', 'Navigation bar', ['light' => ['label' => 'Light', 'icon' => 'sun'], 'dark' => ['label' => 'Dark', 'icon' => 'moon']], setting('appearance.navbar', 'light')) ?></div>
            </div>
            <div class="row">
                <div class="col-md-6"><?= form_select('appearance_theme_base', 'Background colour', THEME_BASES, setting('appearance.theme_base', 'slate'), ['hint' => 'Tabler theme base – tints the page background, borders and greys.']) ?></div>
                <div class="col-md-6"><?= form_selectgroup('appearance_radius', 'Corner radius', [
                    '0'   => ['label' => '0px', 'icon' => 'square', 'sub' => 'Square'],
                    '0.5' => ['label' => '3px', 'icon' => 'square-rounded', 'sub' => 'Subtle'],
                    '1'   => ['label' => '6px', 'icon' => 'circle-square', 'sub' => 'Default'],
                ], (string) setting('appearance.radius', '1'), ['boxes' => true]) ?></div>
            </div>
            <h3 class="card-title mt-3">Modules</h3>
            <?= form_switch('appearance_module_colors', 'Colour-code modules', (string) setting('appearance.module_colors', '1') === '1') ?>
            <?= form_input('appearance_footer', 'Footer text', setting('appearance.footer', 'Shop inventory & shows'), ['maxlength' => 250, 'hint' => 'Plain text shown across the application.']) ?>
            <p class="text-secondary">Rename, recolour or hide modules. Leave a field at its default to follow future updates. The Admin module cannot be disabled.</p>
        </div>
        <div class="list-group list-group-flush">
            <?php foreach (modules() as $key => $m): if (!empty($m['hidden'])) { continue; } $def = $defaults[$key]; ?>
                <div class="list-group-item" data-module-row data-default-label="<?= e($def['label']) ?>">
                    <div class="row align-items-start">
                        <div class="col-lg-3 mb-3">
                            <div class="card card-gradient<?= $m['enabled'] ? '' : ' opacity-50' ?>" data-preview style="--tblr-card-gradient:<?= e($m['color']) ?>, <?= e($m['color']) ?>99">
                                <div class="card-body d-flex align-items-center">
                                    <span class="avatar me-3" style="background-color:<?= e($m['color']) ?>22;color:<?= e($m['color']) ?>"><?= icon($m['icon'], 'icon') ?></span>
                                    <div>
                                        <div class="h3 m-0" data-preview-label><?= e($m['label']) ?></div>
                                        <div class="text-secondary small font-monospace"><?= e($key) ?></div>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <div class="col-lg-3"><?= form_input("module_{$key}_label", 'Label', $m['label'], ['maxlength' => 40, 'placeholder' => $def['label']]) ?></div>
                        <div class="col-lg-2"><?= form_color("module_{$key}_color", 'Colour', $m['color']) ?></div>
                        <div class="col-lg-2"><?= form_icon("module_{$key}_icon", 'Icon', $m['icon'], ['hint' => 'Default: ' . $def['icon']]) ?></div>
                        <div class="col-lg-2 pt-lg-4">
                            <?php if ($key === 'admin'): ?>
                                <div class="text-secondary small pt-2"><?= icon('lock') ?> Always enabled</div>
                            <?php else: ?>
                                <?= form_switch("module_{$key}_enabled", 'Enabled', $m['enabled']) ?>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
        <div class="card-footer text-end">
            <button type="submit" class="btn btn-primary"><?= icon('device-floppy') ?> Save appearance</button>
        </div>
    </form>

<?php elseif ($tab === 'danger'): ?>
    <div class="card-body">
        <h3 class="text-danger">Permanently delete all products</h3>
        <div class="alert alert-danger">
            <div>
                <strong>Irreversible. Back up the database first. This affects every show, not just the current show.</strong>
                <p class="mt-2">Deletes every product in every category and all stock (including archived and deleted stock), stock barcodes,
                    component recipes, package contents, maintenance-to-stock links, show allocations and stock counters,
                    order lines and all revision snapshots, scan/operation history and session receipts including retry keys.
                    All show orders become empty drafts; their existing barcodes are kept. Product hire totals become zero.</p>
                <p class="mb-0">Keeps shows (including dates, status and notes), payments, users, roles, settings, categories, manufacturers,
                    locations and their barcodes, empty packages, maintenance jobs/messages, files, audit history, workflows, report definitions and templates.
                    This is an inventory reset, not a full database wipe. Current-session import previews will be cleared.
                    Stop other testing/import activity and reload open order editors afterwards.</p>
            </div>
        </div>
        <form method="post" action="<?= e(url('admin/settings', ['tab' => 'danger'])) ?>" data-confirm="Permanently erase ALL products and their history from EVERY show? This cannot be undone.">
            <?= csrf_field() ?>
            <input type="hidden" name="section" value="reset_products">
            <?= form_input('confirm_reset', 'Type DELETE ALL PRODUCTS exactly', '', ['required' => true, 'autocomplete' => 'off']) ?>
            <label class="form-check mb-3">
                <input type="checkbox" class="form-check-input" name="acknowledge_reset" value="1" required>
                <span class="form-check-label">I understand that all inventory and show product history will be permanently deleted and cannot be recovered without a backup.</span>
            </label>
            <button type="submit" class="btn btn-danger"><?= icon('trash') ?> Permanently delete all products</button>
        </form>
    </div>
<?php else: ?>
    <div class="card-body">
        <div class="alert alert-info">
            <?= icon('info-circle', 'me-2') ?>Security settings are read from <code>app/config/config.php</code> so they cannot be weakened from the browser. Ask your server administrator to change them.
        </div>
        <div class="datagrid">
            <div class="datagrid-item"><div class="datagrid-title">Minimum password length</div><div class="datagrid-content"><?= (int) ($cfg['password_min_length'] ?? 10) ?> characters</div></div>
            <div class="datagrid-item"><div class="datagrid-title">Sign out after inactivity</div><div class="datagrid-content"><?= (int) ($cfg['session_idle_mins'] ?? 120) ?> minutes</div></div>
            <div class="datagrid-item"><div class="datagrid-title">Failed sign-ins before lock-out</div><div class="datagrid-content"><?= (int) ($cfg['login_max_attempts'] ?? 5) ?></div></div>
            <div class="datagrid-item"><div class="datagrid-title">Lock-out window</div><div class="datagrid-content"><?= (int) ($cfg['login_window_mins'] ?? 15) ?> minutes</div></div>
            <div class="datagrid-item"><div class="datagrid-title">Force HTTPS</div><div class="datagrid-content"><?= !empty($cfg['force_https']) ? badge('On', '#2fb344') : badge('Off', '#868e96') ?></div></div>
            <div class="datagrid-item"><div class="datagrid-title">Session cookie</div><div class="datagrid-content font-monospace"><?= e((string) ($cfg['session_name'] ?? '')) ?></div></div>
            <div class="datagrid-item"><div class="datagrid-title">Connection</div><div class="datagrid-content"><?= is_https() ? badge('HTTPS', '#2fb344') : badge('HTTP', '#f59f00') ?></div></div>
        </div>
    </div>
    <?php
    $since = date('Y-m-d H:i:s', time() - 86400);
    $failed = (int) DB::value('SELECT COUNT(*) FROM login_attempts WHERE success = 0 AND created_at >= ?', [$since]);
    $ok = (int) DB::value('SELECT COUNT(*) FROM login_attempts WHERE success = 1 AND created_at >= ?', [$since]);
    $mustChange = (int) DB::value('SELECT COUNT(*) FROM users WHERE must_change_password = 1 AND deleted_at IS NULL AND is_active = 1');
    ?>
    <div class="card-body border-top">
        <div class="row row-cards">
            <div class="col-sm-4"><?= stat_card('Successful sign-ins (24h)', $ok, 'login', '#2fb344') ?></div>
            <div class="col-sm-4"><?= stat_card('Failed sign-ins (24h)', $failed, 'alert-triangle', '#d63939') ?></div>
            <div class="col-sm-4"><?= stat_card('Users awaiting password change', $mustChange, 'key', '#4299e1', can('admin.users') ? url('admin/users') : '') ?></div>
        </div>
    </div>
    <?php
    $auditRows = (int) DB::value('SELECT COUNT(*) FROM audit_log');
    $lastPruned = (int) setting('audit.last_pruned_at', 0);
    ?>
    <div class="card-body border-top">
        <h3 class="card-title"><?= icon('history', 'me-1') ?> Audit log retention</h3>
        <p class="text-secondary">
            Audit history older than the retention period is deleted automatically about once a day to keep the database small.
            Show activity, stock history and maintenance log tabs only show the retained history.
        </p>
        <div class="row g-3 align-items-end">
            <div class="col-md-5">
                <form method="post" action="<?= e(url('admin/settings', ['tab' => 'security'])) ?>" class="d-flex gap-2 align-items-end">
                    <?= csrf_field() ?>
                    <input type="hidden" name="section" value="audit_retention">
                    <div class="flex-fill"><?= form_input('audit_retention_days', 'Keep audit history for (days)', audit_retention_days(), ['type' => 'number', 'min' => 1, 'max' => 3650, 'required' => true, 'hint' => '1–3650 days. Default: 7.']) ?></div>
                    <div class="mb-3"><button type="submit" class="btn btn-primary"><?= icon('device-floppy') ?> Save</button></div>
                </form>
            </div>
            <div class="col-md-7">
                <form method="post" action="<?= e(url('admin/settings', ['tab' => 'security'])) ?>" class="d-flex gap-3 align-items-center mb-3" data-confirm="Delete audit history older than <?= audit_retention_days() ?> days now?">
                    <?= csrf_field() ?>
                    <input type="hidden" name="section" value="audit_prune">
                    <div class="text-secondary">
                        <strong class="text-body"><?= number_format($auditRows) ?></strong> audit log entr<?= $auditRows === 1 ? 'y' : 'ies' ?> stored.
                        Last pruned: <?= $lastPruned > 0 ? e(fmt_date(date('Y-m-d H:i:s', $lastPruned), true)) : 'never' ?>.
                    </div>
                    <button type="submit" class="btn btn-outline-danger ms-auto"><?= icon('trash') ?> Prune now</button>
                </form>
            </div>
        </div>
    </div>
<?php endif; ?>
</div>
