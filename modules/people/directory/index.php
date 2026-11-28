<?php
defined('APP_ROOT') || exit;
require_once __DIR__ . '/../_lib.php';

$users = DB::all(
    'SELECT u.id, u.first_name, u.last_name, u.email, u.phone, u.job_title, u.color, u.last_login_at,
            r.name AS role_name, r.color AS role_color
       FROM users u LEFT JOIN roles r ON r.id = u.role_id
      WHERE u.deleted_at IS NULL AND u.is_active = 1
      ORDER BY u.first_name, u.last_name'
);

page([
    'title'    => 'Directory',
    'subtitle' => count($users) . ' ' . (count($users) === 1 ? 'person' : 'people'),
    'menu'     => 'directory',
]);
?>
<div class="card mb-3">
    <div class="card-body">
        <div class="row g-2 align-items-center">
            <div class="col-md">
                <div class="input-icon">
                    <span class="input-icon-addon"><?= icon('search') ?></span>
                    <input type="search" class="form-control" placeholder="Search name, title, phone, email…" data-filter="[data-person]" aria-label="Search people" autofocus>
                </div>
            </div>
        </div>
    </div>
</div>

<?php if (!$users): ?>
    <div class="card"><div class="card-body">
        <?= empty_state('Nobody here', 'There are no active users.', 'users') ?>
    </div></div>
<?php else: ?>
<div class="row row-cards">
    <?php foreach ($users as $u): $c = hex_color($u['color']); ?>
        <div class="col-sm-6 col-lg-4 col-xl-3" data-person>
            <div class="card card-link-pop h-100">
                <div class="card-status-top" style="background-color:<?= $c ?>"></div>
                <div class="card-body p-4 text-center">
                    <a href="<?= e(url('people/directory/' . $u['id'])) ?>" class="text-reset text-decoration-none">
                        <?= str_replace('avatar-xl rounded', 'avatar-xl rounded-circle mb-3', avatar($u, 'xl')) ?>
                        <h3 class="m-0 mb-1"><?= e(full_name($u)) ?></h3>
                    </a>
                    <div class="text-secondary"><?= e($u['job_title'] ?: '—') ?></div>
                    <div class="mt-3">
                        <?= $u['role_name'] ? badge($u['role_name'], $u['role_color'], false) : '' ?>
                    </div>
                </div>
                <div class="d-flex">
                    <?php if ($u['email']): ?>
                        <a href="mailto:<?= e($u['email']) ?>" class="card-btn" title="<?= e($u['email']) ?>"><?= icon('mail', 'me-2 text-muted') ?>Email</a>
                    <?php endif; ?>
                    <?php if ($u['phone']): ?>
                        <a href="tel:<?= e(preg_replace('/[^0-9+]/', '', $u['phone'])) ?>" class="card-btn" title="<?= e($u['phone']) ?>"><?= icon('phone', 'me-2 text-muted') ?>Call</a>
                    <?php endif; ?>
                    <a href="<?= e(url('people/directory/' . $u['id'])) ?>" class="card-btn"><?= icon('user', 'me-2 text-muted') ?>Profile</a>
                </div>
                <span class="d-none"><?= e($u['email'] . ' ' . $u['phone']) ?></span>
            </div>
        </div>
    <?php endforeach; ?>
</div>
<?php endif; ?>
