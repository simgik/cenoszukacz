<?php
declare(strict_types=1);

namespace CenoSearch;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use RuntimeException;

if (!defined('CENO_SEARCH')) {
    http_response_code(404);
    exit;
}

final class RateLimit extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $retryAfter,
        public readonly string $reason = 'search_in_progress',
    ) {
        parent::__construct($message);
    }
}

final class Guard
{
    public const TTL = 3600;
    /** Nowe wyszukania jednej osoby na dobę (do północy w Polsce). */
    public const DAILY = 3;
    public const DAILY_PREMIUM = 10;

    private PDO $db;

    public static function configured(): ?self
    {
        $path = getenv('CENOSZUKACZ_SEARCH_CONFIG') ?: dirname(__DIR__, 3) . '/.cenoszukacz-private/search.php';
        if (!is_file($path)) {
            return null;
        }
        $config = require $path;
        if (!is_array($config)) {
            throw new RuntimeException('Invalid search configuration');
        }
        return new self(dirname($path), $config);
    }

    public function __construct(string $dir, private array $config)
    {
        if (!is_string($config['hash_key'] ?? null) || strlen($config['hash_key']) < 32
            || (int) ($config['monthly_upstream'] ?? 0) < 1
            || !in_array((int) ($config['renewal_day'] ?? 0), range(1, 28), true)) {
            throw new RuntimeException('Invalid search guard limits');
        }
        $this->db = new PDO('sqlite:' . $dir . '/search.sqlite');
        $this->db->exec('PRAGMA busy_timeout = 2500');
        if ((int) $this->db->query('PRAGMA user_version')->fetchColumn() === 0) {
            $this->db->exec(<<<'SQL'
                CREATE TABLE IF NOT EXISTS cache (
                    cache_key TEXT PRIMARY KEY, expires INTEGER NOT NULL, payload TEXT NOT NULL
                );
                CREATE INDEX IF NOT EXISTS search_cache_expiry ON cache(expires);
                CREATE TABLE IF NOT EXISTS quota (
                    bucket TEXT NOT NULL, ends INTEGER NOT NULL, used INTEGER NOT NULL,
                    PRIMARY KEY (bucket, ends)
                );
                CREATE INDEX IF NOT EXISTS search_quota_expiry ON quota(ends);
                PRAGMA user_version = 1;
                SQL);
        }
        if ((int) $this->db->query('PRAGMA user_version')->fetchColumn() < 3) {
            $this->db->exec(<<<'SQL'
                DROP TABLE IF EXISTS search_clients;
                CREATE TABLE IF NOT EXISTS errors (at INTEGER NOT NULL, message TEXT NOT NULL);
                PRAGMA user_version = 3;
                SQL);
        }
    }

    public function cacheKey(string $query, array $providers, int $detailLimit, bool $barcode = false): string
    {
        $query = function_exists('mb_strtolower') ? mb_strtolower($query, 'UTF-8') : strtolower($query);
        $query = preg_replace('/\s+/u', ' ', $query) ?? $query;
        return $this->hash('results', json_encode([$barcode ? 3 : 1, $query, $providers, $detailLimit], JSON_THROW_ON_ERROR));
    }

    public function cached(string $key): ?array
    {
        $value = $this->sql('SELECT payload FROM cache WHERE cache_key = ? AND expires > ?', [$key, time()])->fetchColumn();
        return $value === false ? null : json_decode($value, true, 512, JSON_THROW_ON_ERROR);
    }

    public function save(string $key, array $payload): void
    {
        unset($payload['query']);
        $json = json_encode($payload, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        if (strlen($json) <= 524288) {
            $this->sql('
                INSERT INTO cache VALUES (?, ?, ?)
                ON CONFLICT(cache_key) DO UPDATE SET expires = excluded.expires, payload = excluded.payload
            ', [$key, time() + self::TTL, $json]);
        }
        $this->prune();
    }

    public function prune(): void
    {
        $now = time();
        $this->sql('DELETE FROM cache WHERE expires <= ?', [$now]);
        $this->sql('DELETE FROM quota WHERE ends <= ?', [$now - 86400]);
    }

    public function lock(string $key)
    {
        // A fixed set of files avoids accumulating one file per query.
        $file = fopen(sys_get_temp_dir() . '/cenoszukacz-search-' . substr($key, 0, 2) . '.lock', 'c');
        if ($file === false) {
            throw new RuntimeException('Could not open search lock');
        }
        $until = microtime(true) + 2;
        do {
            if (flock($file, LOCK_EX | LOCK_NB)) {
                return $file;
            }
            usleep(100000);
        } while (microtime(true) < $until);
        fclose($file);
        throw new RateLimit('Wyszukiwanie jest w toku. Spróbuj ponownie za chwilę.', 3);
    }

    /** Dzienny limit nowych wyszukań; każda grupa sklepów ma osobny licznik, bo strona pyta o nie równolegle. */
    public function enforceDaily(array $request, string $source, bool $premium): void
    {
        $client = $this->client($request);
        $ends = (new DateTimeImmutable('tomorrow', new DateTimeZone('Europe/Warsaw')))->getTimestamp();
        if ($client !== null && !$this->reserve('day:' . $source . ':' . $client, $ends, $premium ? self::DAILY_PREMIUM : self::DAILY)) {
            throw new RateLimit('Nowe wyszukania na dziś się skończyły. Wróć jutro.', $ends - time(), 'daily_limit');
        }
    }

    /** Oddaje wyszukanie, które się nie udało z winy dostawcy. */
    public function refundDaily(array $request, string $source): void
    {
        $this->sql('UPDATE quota SET used = MAX(0, used - 1) WHERE bucket = ? AND ends > ?',
            ['day:' . $source . ':' . $this->client($request), time()]);
    }

    /** Hamulec na zgadywanie kodów i hasła. */
    public function attempt(array $request, string $what, int $max = 10, int $seconds = 900): bool
    {
        $ends = (intdiv(time(), $seconds) + 1) * $seconds;
        return $this->reserve('try:' . $what . ':' . ($this->client($request) ?? 'local'), $ends, $max);
    }

    /** Skrót adresu odwiedzającego; null dla zadań uruchamianych na serwerze. */
    private function client(array $request): ?string
    {
        $ip = (string) ($request['REMOTE_ADDR'] ?? '');
        if (in_array($ip, ['127.0.0.1', '::1'], true)) {
            return null; // Local price-alert worker still uses the shared upstream budget.
        }
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            // Adres prywatny to Traefik z sieci Dockera. Jego adres zmienia się po odtworzeniu kontenera.
            $forwarded = explode(',', (string) ($request['HTTP_X_FORWARDED_FOR'] ?? ''));
            $ip = trim(end($forwarded)) ?: $ip;
        }
        $packed = filter_var($ip, FILTER_VALIDATE_IP) ? inet_pton($ip) : $ip;
        // An IPv6 client can rotate the low 64 bits, so rate-limit its prefix.
        return $this->hash('client', strlen($packed) === 16 ? substr($packed, 0, 8) : $packed);
    }

    public function upstream(): void
    {
        $ends = $this->periodEnds();
        if (!$this->reserve('serpapi', $ends, (int) $this->config['monthly_upstream'])) {
            throw new RateLimit('Limit nowych wyszukiwań został wyczerpany. Zapisane wyniki są nadal dostępne.',
                $ends - time(), 'upstream_budget');
        }
    }

    /** Zaślepka, gdy do końca budżetu zostaje tyle kredytów. */
    public const PAUSE_MARGIN = 10;
    private const DOWN = [1 => ['awaria', 'SerpAPI key error'], 2 => ['miesiac', 'SerpAPI credits error']];

    /** @return array{0: string, 1: string}|null [wariant strony przerwa.php, powód] albo null, gdy wyszukiwarka działa */
    public function down(): ?array
    {
        $usage = $this->usage();
        if ($usage['used'] >= $usage['limit'] - self::PAUSE_MARGIN) {
            return ['miesiac', 'SerpAPI limit ' . $usage['used'] . '/' . $usage['limit']];
        }
        $code = $this->sql("SELECT used FROM quota WHERE bucket = 'down' AND ends > ? ORDER BY ends DESC LIMIT 1", [time()])->fetchColumn();
        return $code === false ? null : (self::DOWN[(int) $code] ?? ['awaria', 'SerpAPI error']);
    }

    /** 1 = zły klucz, 2 = brak kredytów u dostawcy. Zaślepka na godzinę. */
    public function markDown(int $code): void
    {
        $this->sql("INSERT OR REPLACE INTO quota VALUES ('down', ?, ?)", [time() + 3600, $code]);
        $this->logError(self::DOWN[$code][1] ?? 'SerpAPI error');
    }

    /** Lista dla panelu administratora, bez fraz wyszukiwania. */
    public function logError(string $message): void
    {
        $this->sql('INSERT INTO errors VALUES (?, ?)', [time(), mb_substr($message, 0, 200)]);
        $this->sql('DELETE FROM errors WHERE rowid NOT IN (SELECT rowid FROM errors ORDER BY rowid DESC LIMIT 50)', []);
    }

    /** @return list<array{at: int, message: string}> */
    public function errors(int $limit = 20): array
    {
        return $this->sql('SELECT at, message FROM errors ORDER BY rowid DESC LIMIT ' . $limit, [])->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array{used: int, limit: int, ends: int} */
    public function usage(): array
    {
        $ends = $this->periodEnds();
        $used = $this->sql('SELECT used FROM quota WHERE bucket = ? AND ends = ?', ['serpapi', $ends])->fetchColumn();
        return ['used' => (int) $used, 'limit' => (int) $this->config['monthly_upstream'], 'ends' => $ends];
    }

    private function periodEnds(): int
    {
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $anchor = $now->setDate((int) $now->format('Y'), (int) $now->format('m'), (int) $this->config['renewal_day'])->setTime(0, 0);
        return ($now < $anchor ? $anchor : $anchor->modify('+1 month'))->getTimestamp();
    }

    private function hash(string $purpose, string $input): string
    {
        return hash_hmac('sha256', $purpose . "\0" . $input, $this->config['hash_key']);
    }

    private function reserve(string $bucket, int $ends, int $limit): bool
    {
        return $this->sql('
            INSERT INTO quota VALUES (?, ?, 1)
            ON CONFLICT(bucket, ends) DO UPDATE SET used = used + 1
            WHERE used < ?
            RETURNING used
        ', [$bucket, $ends, $limit])->fetchColumn() !== false;
    }

    private function sql(string $query, array $params): \PDOStatement
    {
        $statement = $this->db->prepare($query);
        $statement->execute($params);
        return $statement;
    }
}
