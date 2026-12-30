<?php
declare(strict_types=1);

namespace CenoSite;

use RuntimeException;

if (!defined('CENO_SITE')) {
    http_response_code(404);
    exit;
}

/** Kod Premium zapamiętany w przeglądarce: losowy identyfikator przeglądarki i kod. */
const COOKIE = '__Host-ceno_vip';
const CONTACT = 'marcin@maszmnie.pl';
const DEFAULTS = ['pause' => false, 'intl' => true, 'pl' => true, 'ads' => ['', '', ''], 'ads_premium' => ['', '', '']];

function directory(): string
{
    return dirname(getenv('CENOSZUKACZ_SEARCH_CONFIG') ?: dirname(__DIR__, 2) . '/.cenoszukacz-private/search.php');
}

/** Wielkość liter, spacje i polskie znaki nie mają znaczenia. */
function normalize(string $code): string
{
    $code = strtr($code, [
        'ą' => 'a', 'ć' => 'c', 'ę' => 'e', 'ł' => 'l', 'ń' => 'n', 'ó' => 'o', 'ś' => 's', 'ź' => 'z', 'ż' => 'z',
        'Ą' => 'a', 'Ć' => 'c', 'Ę' => 'e', 'Ł' => 'l', 'Ń' => 'n', 'Ó' => 'o', 'Ś' => 's', 'Ź' => 'z', 'Ż' => 'z',
    ]);
    return strtolower(preg_replace('/[\p{Z}\p{C}\s]+/u', '', $code) ?? '');
}

/** Kody z pliku: postać do porównania => zapis z pliku. Puste linie i linie z # są pomijane. */
function codes(): array
{
    $path = directory() . '/kody.txt';
    $codes = [];
    foreach (is_readable($path) ? file($path, FILE_IGNORE_NEW_LINES) : [] as $line) {
        $line = trim($line);
        $code = normalize($line);
        if ($code !== '' && !str_starts_with($line, '#')) {
            $codes[$code] = $line;
        }
    }
    return $codes;
}

function changeCodes(callable $change): void
{
    $path = directory() . '/kody.txt';
    $file = fopen($path, 'c+');
    if ($file === false || !flock($file, LOCK_EX)) {
        throw new RuntimeException('Nie można zapisać kodów.');
    }
    $lines = preg_split('/\R/', (string) stream_get_contents($file), -1, PREG_SPLIT_NO_EMPTY);
    $text = implode("\n", $change($lines));
    ftruncate($file, 0);
    rewind($file);
    fwrite($file, $text === '' ? '' : $text . "\n");
    fclose($file);
}

function addCode(string $code): bool
{
    $code = trim(preg_replace('/[\p{Z}\p{C}\s]+/u', ' ', $code) ?? '');
    if ($code === '' || $code[0] === '#' || strlen(normalize($code)) < 4 || strlen($code) > 100 || isset(codes()[normalize($code)])) {
        return false;
    }
    changeCodes(static fn (array $lines): array => [...$lines, $code]);
    return true;
}

function removeCode(string $code): void
{
    $code = normalize($code);
    changeCodes(static fn (array $lines): array => array_values(array_filter($lines,
        static fn (string $line): bool => str_starts_with(trim($line), '#') || normalize($line) !== $code)));
}

function settings(): array
{
    $path = directory() . '/ustawienia.json';
    $saved = is_readable($path) ? json_decode((string) file_get_contents($path), true) : null;
    return array_intersect_key(is_array($saved) ? $saved : [], DEFAULTS) + DEFAULTS;
}

function saveSettings(array $changes): void
{
    $json = json_encode($changes + settings(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    $path = directory() . '/ustawienia.json';
    if (file_put_contents($path . '.tmp', $json, LOCK_EX) === false || !rename($path . '.tmp', $path)) {
        throw new RuntimeException('Nie można zapisać ustawień.');
    }
}

/** @return array{device: string, valid: bool}|null null, gdy przeglądarka nie ma zapisanego kodu */
function visitor(): ?array
{
    $cookie = $_COOKIE[COOKIE] ?? '';
    if (!is_string($cookie) || !preg_match('/^([a-f0-9]{32})\.([A-Za-z0-9_-]{1,200})$/D', $cookie, $parts)) {
        return null;
    }
    $code = (string) base64_decode(strtr($parts[2], '-_', '+/'), true);
    return ['device' => $parts[1], 'valid' => $code !== '' && isset(codes()[$code])];
}

function isPremium(): bool
{
    return visitor()['valid'] ?? false;
}

function rememberCode(string $code): void
{
    $device = visitor()['device'] ?? bin2hex(random_bytes(16));
    $value = $device . '.' . rtrim(strtr(base64_encode(normalize($code)), '+/', '-_'), '=');
    setcookie(COOKIE, $value, cookieOptions(time() + 365 * 86400));
}

function forgetCode(): void
{
    setcookie(COOKIE, '', cookieOptions(1));
}

function cookieOptions(int $expires, string $sameSite = 'Lax'): array
{
    return ['expires' => $expires, 'path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => $sameSite];
}

/** Formularz wysłany z innej strony jest odrzucany. Przy polityce no-referrer przeglądarka wysyła Origin: null. */
function sameOrigin(string $host): bool
{
    $site = $_SERVER['HTTP_SEC_FETCH_SITE'] ?? '';
    return $site !== '' ? $site === 'same-origin'
        : in_array($_SERVER['HTTP_ORIGIN'] ?? '', ['', 'null', 'https://' . $host], true);
}

function h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function localDate(int $time): string
{
    return (new \DateTimeImmutable('@' . $time))->setTimezone(new \DateTimeZone('Europe/Warsaw'))->format('d.m.Y H:i');
}

/** Komunikat po wysłaniu formularza: krótkie ciasteczko odczytywane raz. */
function back(string $path, string $message, bool $error = false): never
{
    setcookie('__Host-ceno_info', ($error ? '1' : '0') . $message, cookieOptions(time() + 60, 'Strict'));
    header('Location: ' . $path, true, 303);
    exit;
}

/** @return array{0: string, 1: bool}|null */
function flash(): ?array
{
    $value = $_COOKIE['__Host-ceno_info'] ?? '';
    if (!is_string($value) || strlen($value) < 2) {
        return null;
    }
    setcookie('__Host-ceno_info', '', cookieOptions(1, 'Strict'));
    return [substr($value, 1), $value[0] === '1'];
}

function field(string $name): string
{
    return is_string($_POST[$name] ?? null) ? trim($_POST[$name]) : '';
}

/** Wspólne nagłówki stron /premium i /admin. Zwraca nonce dla skryptu. */
function pageHeaders(): string
{
    header('Cache-Control: no-store, private');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
    $nonce = base64_encode(random_bytes(18));
    header("Content-Security-Policy: default-src 'self'; script-src 'nonce-$nonce'; style-src 'self'; object-src 'none'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'");
    return $nonce;
}
