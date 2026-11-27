<?php

declare(strict_types=1);

use Xentibill\Core\Config;
use Xentibill\Core\Csrf;

/** HTML-escape. */
function e(mixed $value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function config(string $key, ?string $default = null): ?string
{
    return Config::get($key, $default);
}

function url(string $path = ''): string
{
    return rtrim((string) Config::get('APP_URL', ''), '/') . '/' . ltrim($path, '/');
}

function csrf_field(): string
{
    return '<input type="hidden" name="_token" value="' . e(Csrf::token()) . '">';
}

function kes(int|float|string|null $amount): string
{
    return 'KES ' . number_format((float) $amount);
}

function fmt_dt(?string $ts): string
{
    if ($ts === null || $ts === '') {
        return '—';
    }
    return (new DateTimeImmutable($ts))->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('d M Y H:i');
}

function fmt_minutes(int $minutes): string
{
    if ($minutes % 1440 === 0) {
        $d = intdiv($minutes, 1440);
        return $d === 30 ? '1 month' : $d . ' day' . ($d === 1 ? '' : 's');
    }
    if ($minutes % 60 === 0) {
        $h = intdiv($minutes, 60);
        return $h . ' hr' . ($h === 1 ? '' : 's');
    }
    return $minutes . ' min';
}

function fmt_speed(int $kbps): string
{
    return $kbps >= 1024 && $kbps % 1024 === 0 ? ($kbps / 1024) . ' Mbps' : $kbps . ' kbps';
}

function fmt_bytes(int|float|null $bytes): string
{
    $bytes = (float) ($bytes ?? 0);
    $units = ['B', 'KB', 'MB', 'GB', 'TB'];
    $i = 0;
    while ($bytes >= 1024 && $i < count($units) - 1) {
        $bytes /= 1024;
        $i++;
    }
    return round($bytes, 1) . ' ' . $units[$i];
}

/** Normalise Kenyan phone numbers to 2547XXXXXXXX / 2541XXXXXXXX. Returns null if invalid. */
function normalize_phone(?string $phone): ?string
{
    $digits = preg_replace('/\D+/', '', (string) $phone);
    if ($digits === null || $digits === '') {
        return null;
    }
    if (str_starts_with($digits, '0') && strlen($digits) === 10) {
        $digits = '254' . substr($digits, 1);
    } elseif (strlen($digits) === 9 && ($digits[0] === '7' || $digits[0] === '1')) {
        $digits = '254' . $digits;
    }
    return preg_match('/^254[17]\d{8}$/', $digits) ? $digits : null;
}

/** Random string from an alphabet without look-alike characters. */
function random_code(int $length, string $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789'): string
{
    $out = '';
    $max = strlen($alphabet) - 1;
    for ($i = 0; $i < $length; $i++) {
        $out .= $alphabet[random_int(0, $max)];
    }
    return $out;
}
