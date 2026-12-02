<?php
declare(strict_types=1);
defined('APP_ROOT') || exit;

final class ShowBarcode
{
    public static function svg(string $code): string
    {
        if ($code === '' || strlen($code) > 190 || preg_match('/[\x00-\x1f\x7f]/', $code)) {
            return '';
        }
        $autoload = APP_ROOT . '/vendor/autoload.php';
        if (!is_file($autoload)) {
            return '';
        }
        require_once $autoload;
        try {
            $barcode = (new \Com\Tecnick\Barcode\Barcode())->getBarcodeObj('PDF417', $code, -2, -2, 'black', [8, 8, 8, 8]);
            $size = $barcode->getArray();
            $width = (float) $size['full_width'];
            $height = (float) $size['full_height'];
            $label = htmlspecialchars('PDF417 show barcode ' . $code, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            // Only numeric geometry is taken from the encoder; never embed its arbitrary SVG markup.
            $svg = '<svg xmlns="http://www.w3.org/2000/svg" role="img" aria-label="' . $label . '" width="' . $width . '" height="' . $height . '" viewBox="0 0 ' . $width . ' ' . $height . '"><title>' . $label . '</title><rect width="' . $width . '" height="' . $height . '" fill="white"/>';
            foreach ($barcode->getBarsArrayXYWH() as $bar) {
                $svg .= '<rect x="' . (float) $bar[0] . '" y="' . (float) $bar[1] . '" width="' . (float) $bar[2] . '" height="' . (float) $bar[3] . '" fill="black"/>';
            }
            return $svg . '</svg>';
        } catch (\Throwable $ex) {
            error_log('Show PDF417 generation failed: ' . $ex->getMessage());
            return '';
        }
    }
}
