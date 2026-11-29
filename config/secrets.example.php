<?php
/**
 * AtmosSense — Secrets Configuration Template (config/secrets.example.php)
 * Copy to config/secrets.php and fill in your local keys.
 */

declare(strict_types=1);

if (!defined('GEMINI_API_KEY')) {
    define('GEMINI_API_KEY', '');
}
if (!defined('DEVICE_API_KEY')) {
    define('DEVICE_API_KEY', 'change_me_esp32_secret');
}
