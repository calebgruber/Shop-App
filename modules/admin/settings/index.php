<?php
defined('APP_ROOT') || exit;
require_perm('admin.settings');
require_once __DIR__ . '/../_lib.php';

$tab = enum_in('tab', ['business', 'appearance', 'security'], 'business', 'get');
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
    $section = enum_in('section', ['business', 'appearance'], '');
    $errors = [];
    $values = [];
    if ($section === 'business') {
        $values = [
            'business.name'            => str_in('business_name', 120),
            'business.currency'        => enum_in('business_currency', array_keys($currencies), 'GBP'),
            'business.currency_symbol' => str_in('business_currency_symbol', 5),
            'business.timezone'        => enum_in('business_timezone', $timezones, 'UTC'),
            'business.date_format'     => enum_in('business_date_format', array_keys($dateFormats), 'd M Y'),
            'business.email'           => email_in('business_email'),
            'business.phone'           => str_in('business_phone', 50),
            'business.address'         => str_in('business_address', 500),
        ];
        if ($values['business.name'] === '') {
            $errors['business_name'] = 'Please enter the business name.';
        }
        if ($values['business.currency_symbol'] === '') {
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
        ];
        foreach (['appearance.primary' => '#066fd1', 'appearance.logo_icon' => 'box-seam', 'appearance.font' => 'sans-serif', 'appearance.navbar' => 'light'] as $k => $default) {
            if (strtolower((string) $values[$k]) === $default) {
                $values[$k] = null;
            }
        }
        foreach ($defaults as $key => $def) {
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
    $changed = $save($values);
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
        ], $tab) ?>
    </div>

<?php if ($tab === 'business'): ?>
    <form method="post" action="<?= e(url('admin/settings', ['tab' => 'business'])) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="section" value="business">
        <div class="card-body">
            <div class="row">
                <div class="col-md-6">
                    <?= form_input('business_name', 'Business name', setting('business.name', ''), ['required' => true, 'maxlength' => 120, 'icon' => 'building-store', 'hint' => 'Shown in the navigation bar, page titles and sign-in page.']) ?>
                    <div class="row">
                        <div class="col-8"><?= form_select('business_currency', 'Currency', $currencies, setting('business.currency', 'GBP')) ?></div>
                        <div class="col-4"><?= form_input('business_currency_symbol', 'Symbol', setting('business.currency_symbol', '£'), ['required' => true, 'maxlength' => 5]) ?></div>
                    </div>
                    <?= form_select('business_timezone', 'Time zone', array_combine($timezones, $timezones), setting('business.timezone', 'UTC'), ['hint' => 'Used for all dates and times. Current server time: ' . date('H:i')]) ?>
                    <?= form_select('business_date_format', 'Date format', $dateFormats, setting('business.date_format', 'd M Y')) ?>
                </div>
                <div class="col-md-6">
                    <?= form_input('business_email', 'Email', setting('business.email', ''), ['type' => 'email', 'icon' => 'mail', 'maxlength' => 190]) ?>
                    <?= form_input('business_phone', 'Phone', setting('business.phone', ''), ['icon' => 'phone', 'maxlength' => 50]) ?>
                    <?= form_textarea('business_address', 'Address', setting('business.address', ''), ['rows' => 4, 'maxlength' => 500]) ?>
                </div>
            </div>
        </div>
        <div class="card-footer text-end">
            <button type="submit" class="btn btn-primary"><?= icon('device-floppy') ?> Save business settings</button>
        </div>
    </form>

<?php elseif ($tab === 'appearance'): ?>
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
            <h3 class="card-title mt-3">Modules</h3>
            <p class="text-secondary">Rename, recolour or hide modules. Leave a field at its default to follow future updates. The Admin module cannot be disabled.</p>
        </div>
        <div class="list-group list-group-flush">
            <?php foreach (modules() as $key => $m): $def = $defaults[$key]; ?>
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
<?php endif; ?>
</div>
