<?php
declare(strict_types=1);

namespace CenoAlerts;

use PDO;
use RuntimeException;
use Throwable;

if (!defined('CENO_ALERTS')) {
    http_response_code(404);
    exit;
}

const PREMIUM_LIMIT = 3;
const PREMIUM_DAYS = 30;

function settings(): ?array
{
    $path = getenv('CENOSZUKACZ_ALERTS_CONFIG') ?: dirname(__DIR__, 3) . '/.cenoszukacz-private/alerts.php';
    if (!is_file($path)) {
        return null;
    }

    $config = require $path;
    if (!is_array($config) || empty($config['enabled'])) {
        return null;
    }

    $config['directory'] = dirname($path);
    return $config;
}

function open(array $config): PDO
{
    $db = new PDO('sqlite:' . $config['directory'] . '/alerts.sqlite');
    $db->exec('PRAGMA foreign_keys = ON; PRAGMA busy_timeout = 5000;');
    if ((int) $db->query('PRAGMA user_version')->fetchColumn() === 0) {
        $db->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS accounts (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                username TEXT NOT NULL UNIQUE,
                password_hash TEXT NOT NULL,
                premium_until INTEGER NOT NULL DEFAULT 0
            );
            CREATE TABLE IF NOT EXISTS alerts (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                account_id INTEGER NOT NULL REFERENCES accounts(id) ON DELETE CASCADE,
                query TEXT NOT NULL,
                lookup_key TEXT NOT NULL,
                offer_url TEXT NOT NULL,
                title TEXT NOT NULL,
                target INTEGER NOT NULL,
                latest INTEGER,
                checked_at INTEGER,
                found INTEGER NOT NULL DEFAULT 0,
                triggered_at INTEGER,
                read_at INTEGER
            );
            CREATE INDEX IF NOT EXISTS alerts_account ON alerts(account_id, id);
            CREATE TABLE IF NOT EXISTS prices (
                alert_id INTEGER NOT NULL REFERENCES alerts(id) ON DELETE CASCADE,
                day TEXT NOT NULL,
                amount INTEGER NOT NULL,
                PRIMARY KEY (alert_id, day)
            );
            CREATE TABLE IF NOT EXISTS checks (
                day TEXT NOT NULL,
                lookup_key TEXT NOT NULL,
                PRIMARY KEY (day, lookup_key)
            );
            CREATE TABLE IF NOT EXISTS limits (
                bucket TEXT NOT NULL,
                window INTEGER NOT NULL,
                attempts INTEGER NOT NULL,
                PRIMARY KEY (bucket, window)
            );
            PRAGMA user_version = 1;
            SQL);
    }
    if ((int) $db->query('PRAGMA user_version')->fetchColumn() < 2) {
        atomic($db, function () use ($db): void {
            $db->exec(<<<'SQL'
                CREATE TABLE IF NOT EXISTS stripe_checkouts (
                    token TEXT PRIMARY KEY,
                    account_id INTEGER NOT NULL REFERENCES accounts(id) ON DELETE CASCADE,
                    expires_at INTEGER NOT NULL,
                    session_id TEXT UNIQUE
                );
                CREATE INDEX IF NOT EXISTS stripe_checkouts_account ON stripe_checkouts(account_id);
                CREATE TABLE IF NOT EXISTS stripe_subscriptions (
                    id TEXT PRIMARY KEY,
                    account_id INTEGER NOT NULL REFERENCES accounts(id) ON DELETE CASCADE,
                    checkout_token TEXT NOT NULL UNIQUE REFERENCES stripe_checkouts(token) ON DELETE CASCADE,
                    customer_id TEXT NOT NULL,
                    paid_until INTEGER NOT NULL DEFAULT 0,
                    ended INTEGER NOT NULL DEFAULT 0
                );
                CREATE INDEX IF NOT EXISTS stripe_subscriptions_account ON stripe_subscriptions(account_id, ended);
                PRAGMA user_version = 2;
                SQL);
        });
    }
    if ((int) $db->query('PRAGMA user_version')->fetchColumn() < 3) {
        atomic($db, function () use ($db): void {
            $db->exec(<<<'SQL'
                CREATE TABLE IF NOT EXISTS alert_mail (
                    account_id INTEGER PRIMARY KEY REFERENCES accounts(id) ON DELETE CASCADE,
                    verified_email TEXT,
                    pending_email TEXT,
                    code_hash TEXT,
                    expires INTEGER NOT NULL DEFAULT 0,
                    attempts INTEGER NOT NULL DEFAULT 0
                );
                CREATE TABLE IF NOT EXISTS alert_outbox (
                    alert_id INTEGER PRIMARY KEY REFERENCES alerts(id) ON DELETE CASCADE,
                    next_at INTEGER NOT NULL,
                    sent_at INTEGER,
                    attempts INTEGER NOT NULL DEFAULT 0
                );
                PRAGMA user_version = 3;
                SQL);
        });
    }
    if ((int) $db->query('PRAGMA user_version')->fetchColumn() < 4) {
        atomic($db, function () use ($db): void {
            $db->exec(<<<'SQL'
                CREATE TABLE IF NOT EXISTS searches (
                    account_id INTEGER NOT NULL REFERENCES accounts(id) ON DELETE CASCADE,
                    query TEXT NOT NULL,
                    searched_at INTEGER NOT NULL,
                    PRIMARY KEY (account_id, query)
                );
                CREATE INDEX IF NOT EXISTS searches_time ON searches(searched_at);
                PRAGMA user_version = 4;
                SQL);
        });
    }
    return $db;
}

function run(PDO $db, string $sql, array $params = []): \PDOStatement
{
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    return $stmt;
}

function atomic(PDO $db, callable $body): mixed
{
    $db->exec('BEGIN IMMEDIATE');
    try {
        $result = $body();
        $db->exec('COMMIT');
        return $result;
    } catch (Throwable $e) {
        $db->exec('ROLLBACK');
        throw $e;
    }
}

function useLimit(PDO $db, string $bucket, int $seconds, int $max): bool
{
    $window = intdiv(time(), $seconds) * $seconds;
    return run($db, '
        INSERT INTO limits (bucket, window, attempts) VALUES (?, ?, 1)
        ON CONFLICT (bucket, window) DO UPDATE SET attempts = attempts + 1
        WHERE attempts < ?
        RETURNING attempts
    ', [$bucket, $window, $max])->fetchColumn() !== false;
}

/**
 * Przeglądarka z Premium. W bazie jest tylko skrót jej losowego identyfikatora, bez informacji o kodzie.
 * Worker nie widzi ciasteczka, więc Premium zapisujemy na 30 dni od ostatniego wejścia z ważnym kodem.
 */
function device(PDO $db, string $token, bool $premium, bool $create = false): ?int
{
    $hash = hash('sha256', $token);
    $now = time();
    if ($create && $premium) {
        run($db, "INSERT INTO accounts (username, password_hash) VALUES (?, '') ON CONFLICT(username) DO NOTHING", [$hash]);
    }
    if ($premium) {
        run($db, 'UPDATE accounts SET premium_until = ? WHERE username = ? AND premium_until < ?',
            [$now + PREMIUM_DAYS * 86400, $hash, $now + (PREMIUM_DAYS - 1) * 86400]);
    } else {
        run($db, 'UPDATE accounts SET premium_until = ? WHERE username = ? AND premium_until > ?', [$now, $hash, $now]);
    }
    $id = run($db, 'SELECT id FROM accounts WHERE username = ?', [$hash])->fetchColumn();
    return $id === false ? null : (int) $id;
}

function offerUrl(string $value): ?string
{
    $value = explode('#', trim($value), 2)[0];
    if (strlen($value) > 2048 || !filter_var($value, FILTER_VALIDATE_URL)) {
        return null;
    }
    $url = parse_url($value);
    if (!in_array(strtolower($url['scheme'] ?? ''), ['http', 'https'], true) || isset($url['user']) || isset($url['pass'])) {
        return null;
    }
    return $value;
}

function offerIdentity(string $url): string
{
    [$base, $query] = array_pad(explode('?', $url, 2), 2, '');
    $identifiers = [];
    foreach (explode('&', $query) as $parameter) {
        $name = strtolower(rawurldecode(explode('=', $parameter, 2)[0]));
        if ($name !== '' && !str_starts_with($name, 'utm_') &&
            !in_array($name, ['srsltid', 'gclid', 'gclsrc', 'fbclid'], true)) {
            $identifiers[] = $parameter;
        }
    }
    return $base . ($identifiers ? '?' . implode('&', $identifiers) : '');
}

function cents(string $value, bool $requireCurrency = false): ?int
{
    $number = preg_replace('/[\p{Z}\s]+/u', '', trim($value));
    if ($number === null || ($requireCurrency && !preg_match('/(?:zł|PLN)$/iu', $number))) {
        return null;
    }
    $number = preg_replace('/(?:zł|PLN)$/iu', '', $number);
    if (preg_match('/^\d{1,3}(?:\.\d{3})+(?:,\d{1,2})?$/D', $number)) {
        $number = str_replace('.', '', $number);
    } elseif (preg_match('/^\d{1,3}(?:,\d{3})+(?:\.\d{1,2})?$/D', $number)) {
        $number = str_replace(',', '', $number);
    }
    if (!preg_match('/^(\d{1,7})(?:[,.](\d{1,2}))?$/D', $number, $parts)) {
        return null;
    }
    $amount = (int) $parts[1] * 100 + (int) str_pad($parts[2] ?? '', 2, '0', STR_PAD_RIGHT);
    return $amount > 0 ? $amount : null;
}

function addAlert(PDO $db, int $userId, string $query, string $link, string $title, int $target): void
{
    $key = function_exists('mb_strtolower') ? mb_strtolower($query, 'UTF-8') : strtolower($query);
    atomic($db, function () use ($db, $userId, $query, $key, $link, $title, $target): void {
        $limit = PREMIUM_LIMIT;
        $total = (int) run($db, 'SELECT COUNT(*) FROM alerts WHERE account_id = ? AND triggered_at IS NULL', [$userId])->fetchColumn();
        if ($total >= $limit) {
            throw new RuntimeException("Masz już maksymalną liczbę aktywnych alertów ($limit).");
        }
        $saved = (int) run($db, 'SELECT COUNT(*) FROM alerts WHERE account_id = ?', [$userId])->fetchColumn();
        if ($saved >= 100) {
            throw new RuntimeException('Usuń zakończony alert, żeby zrobić miejsce na kolejny.');
        }
        $identity = offerIdentity($link);
        $urls = run($db, 'SELECT offer_url FROM alerts WHERE account_id = ? AND triggered_at IS NULL', [$userId]);
        foreach ($urls as $row) {
            if (offerIdentity($row['offer_url']) === $identity) {
                throw new RuntimeException('Ta oferta ma już aktywny alert.');
            }
        }
        run($db, 'INSERT INTO alerts (account_id, query, lookup_key, offer_url, title, target) VALUES (?, ?, ?, ?, ?, ?)',
            [$userId, $query, $key, $link, $title, $target]);
    });
}

function eligible(PDO $db, int $now): array
{
    return run($db, '
        SELECT * FROM (
            SELECT alerts.*, accounts.premium_until,
                ROW_NUMBER() OVER (PARTITION BY account_id ORDER BY alerts.id) AS slot
            FROM alerts JOIN accounts ON accounts.id = alerts.account_id
            WHERE triggered_at IS NULL AND accounts.premium_until > ?
        )
        WHERE slot <= ' . PREMIUM_LIMIT . '
        ORDER BY COALESCE(checked_at, 0), id
    ', [$now])->fetchAll(PDO::FETCH_ASSOC);
}

function checkPrices(PDO $db, int $dailyBudget, callable $lookup): array
{
    $today = new \DateTimeImmutable('today', new \DateTimeZone('Europe/Warsaw'));
    $day = $today->format('Y-m-d');
    $now = time();
    $groups = [];
    foreach (eligible($db, $now) as $alert) {
        $groups[$alert['lookup_key']][] = $alert;
    }
    $summary = ['queries' => 0, 'triggered' => 0, 'failed' => 0];
    foreach ($groups as $group) {
        $key = $group[0]['lookup_key'];
        $reserved = atomic($db, function () use ($db, $dailyBudget, $day, $key): bool {
            $used = (int) run($db, 'SELECT COUNT(*) FROM checks WHERE day = ?', [$day])->fetchColumn();
            return $used < $dailyBudget && run($db, 'INSERT OR IGNORE INTO checks (day, lookup_key) VALUES (?, ?)', [$day, $key])->rowCount() === 1;
        });
        if (!$reserved) {
            continue;
        }
        ++$summary['queries'];
        try {
            $results = $lookup($group[0]['query']);
        } catch (Throwable) {
            ++$summary['failed'];
            foreach ($group as $alert) {
                run($db, 'UPDATE alerts SET checked_at = ?, found = 0 WHERE id = ? AND triggered_at IS NULL', [$now, $alert['id']]);
            }
            continue;
        }
        $offers = [];
        foreach ($results as $item) {
            if (!is_array($item) || !is_string($item['link'] ?? null) || !is_string($item['price'] ?? null)) {
                continue;
            }
            $url = offerUrl($item['link']);
            $amount = cents($item['price'], true);
            if ($url !== null && $amount !== null) {
                $identity = offerIdentity($url);
                $offers[$identity] = min($offers[$identity] ?? $amount, $amount);
            }
        }
        foreach ($group as $alert) {
            $amount = $offers[offerIdentity($alert['offer_url'])] ?? null;
            $fired = atomic($db, function () use ($db, $alert, $amount, $day, $now): bool {
                $id = (int) $alert['id'];
                if ($amount === null) {
                    run($db, 'UPDATE alerts SET checked_at = ?, found = 0 WHERE id = ? AND triggered_at IS NULL', [$now, $id]);
                    return false;
                }
                $triggered = $amount <= (int) $alert['target'];
                $changed = run($db, 'UPDATE alerts SET latest = ?, checked_at = ?, found = 1, triggered_at = ? WHERE id = ? AND triggered_at IS NULL',
                    [$amount, $now, $triggered ? $now : null, $id])->rowCount();
                if ($changed) {
                    run($db, 'INSERT OR REPLACE INTO prices (alert_id, day, amount) VALUES (?, ?, ?)', [$id, $day, $amount]);
                }
                if ($changed && $triggered) {
                    run($db, '
                        INSERT OR IGNORE INTO alert_outbox (alert_id, next_at)
                        SELECT ?, ? FROM alert_mail WHERE account_id = ? AND verified_email IS NOT NULL
                    ', [$id, $now, $alert['account_id']]);
                }
                return $changed && $triggered;
            });
            $summary['triggered'] += (int) $fired;
        }
    }
    run($db, 'DELETE FROM accounts WHERE premium_until < ?', [$now - 90 * 86400]);
    run($db, 'DELETE FROM limits WHERE window < ?', [$now - 86400 * 2]);
    run($db, 'DELETE FROM checks WHERE day < ?', [$today->modify('-2 days')->format('Y-m-d')]);
    run($db, 'DELETE FROM prices WHERE day < ?', [$today->modify('-89 days')->format('Y-m-d')]);
    return $summary;
}
