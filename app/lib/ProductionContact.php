<?php
defined('APP_ROOT') || exit;

final class ProductionContact
{
    public const DEFAULT_LABEL = 'Production Electrician';

    public static function label(): string
    {
        $label = trim((string) setting('business.production_contact_label', self::DEFAULT_LABEL));
        return $label !== '' ? $label : self::DEFAULT_LABEL;
    }
}
