<?php
declare(strict_types=1);

/** Public courier entry point, using the configured Wi-Fi HTTPS gateway when available. */
function repairCourierEntryUrl(): string
{
    $relative = 'courier_track.php';
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
        return $relative;
    }
    $config = dirname(__DIR__, 2) . '/repairpro-courier-origin.txt';
    $origin = is_file($config) ? trim((string) @file_get_contents($config)) : '';
    if (!preg_match('~^https://(\d{1,3}(?:\.\d{1,3}){3}):8444$~D', $origin, $match)
        || !filter_var($match[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        return $relative;
    }
    $ip = array_map('intval', explode('.', $match[1]));
    if ($ip[0] !== 10 && !($ip[0] === 172 && $ip[1] >= 16 && $ip[1] <= 31)
        && !($ip[0] === 192 && $ip[1] === 168)) {
        return $relative;
    }
    return $origin . '/RepairPro/' . $relative;
}

function repairCourierUrl(string $token): string
{
    return repairCourierEntryUrl() . '?t=' . rawurlencode($token);
}
