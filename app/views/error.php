<?php
/** @var int $status @var string $message */
defined('APP_ROOT') || exit;
$titles = [403 => 'Access denied', 404 => 'Page not found', 419 => 'Page expired', 429 => 'Too many requests', 500 => 'Something went wrong'];
$heading = $titles[$status] ?? 'Error';
?>
<div class="empty">
    <div class="empty-header"><?= (int) $status ?></div>
    <p class="empty-title"><?= e($heading) ?></p>
    <p class="empty-subtitle text-secondary"><?= e($message !== '' ? $message : 'We could not complete your request.') ?></p>
    <div class="empty-action">
        <a href="<?= e(url()) ?>" class="btn btn-primary"><?= icon('home') ?> Back to dashboard</a>
    </div>
</div>
