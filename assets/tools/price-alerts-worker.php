<?php
declare(strict_types=1);

use function CenoAlerts\{alertMailSettings, checkPrices, deliverAlertMail, open, run, settings, smtpSend};

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('CENO_ALERTS', true);
require dirname(__DIR__) . '/alerts/store.php';
require dirname(__DIR__) . '/alerts/mail.php';
define('CENO_SEARCH', true);
require dirname(__DIR__) . '/search/guard.php';
define('CENO_SITE', true);
require dirname(__DIR__) . '/site.php';

try {
    $config = settings();
    if (!$config) {
        throw new RuntimeException('Alerty są wyłączone.');
    }

    $db = open($config);
    $action = $argv[1] ?? '';
    if ($action === 'check') {
        $budget = (int) ($config['daily_budget'] ?? 0);
        $lock = fopen(sys_get_temp_dir() . '/cenoszukacz-worker.lock', 'c');
        if ($lock === false) {
            throw new RuntimeException('Nie można otworzyć blokady procesu.');
        }
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            exit(0);
        }
        $guard = \CenoSearch\Guard::configured();
        if (\CenoSite\settings()['pause'] || $guard?->down()) {
            $budget = 0; // Podczas przerwy alerty czekają i nie tracą dzisiejszego sprawdzenia.
        }
        $summary = checkPrices($db, max(0, $budget), static function (string $query) use ($config): array {
            $endpoint = $config['search_url'] ?? '';
            if (!preg_match('~^http://127\.0\.0\.1(?::\d+)?/[a-zA-Z0-9/_-]*search\.php$~D', $endpoint)) {
                throw new RuntimeException('Nieprawidłowy lokalny adres wyszukiwarki.');
            }
            $curl = curl_init($endpoint);
            curl_setopt_array($curl, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPHEADER => ['Accept: application/json'],
                CURLOPT_POSTFIELDS => http_build_query(['q' => $query]),
                CURLOPT_CONNECTTIMEOUT => 3,
                CURLOPT_TIMEOUT => 35,
                CURLOPT_PROXY => '',
            ]);
            $body = curl_exec($curl);
            $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            if (!is_string($body) || $status !== 200) {
                throw new RuntimeException('Wyszukiwarka nie zwróciła ofert.');
            }
            $data = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($data['results'] ?? null)) {
                throw new RuntimeException('Brak listy ofert w odpowiedzi.');
            }
            return $data['results'];
        });
        if ($summary['failed'] > 0) {
            fwrite(STDERR, 'CenoSzukacz: nieudane sprawdzenia ofert: ' . $summary['failed'] . PHP_EOL);
            $guard?->logError('Alerty: nieudane sprawdzenia: ' . $summary['failed']);
        }
        $mail = alertMailSettings($config);
        if ($mail) {
            $summary += deliverAlertMail($db, static fn (...$args) => smtpSend($mail, ...$args), $config['host']);
        }
        $guard?->prune();
        echo json_encode($summary, JSON_THROW_ON_ERROR) . PHP_EOL;
        exit($summary['failed'] > 0 || ($summary['mail_failed'] ?? 0) > 0 ? 1 : 0);
    }

    if ($action === 'backup') {
        $dir = $config['directory'] . '/backups';
        if (!is_dir($dir) && !mkdir($dir, 0700)) {
            throw new RuntimeException('Nie można utworzyć katalogu kopii.');
        }
        $file = $dir . '/alerts-' . gmdate('Ymd-His') . '.sqlite';
        $db->exec('VACUUM INTO ' . $db->quote($file));
        $copies = glob($dir . '/alerts-*.sqlite') ?: [];
        sort($copies);
        foreach (array_slice($copies, 0, -1) as $old) {
            unlink($old);
        }
        echo 'Kopia: ' . basename($file) . PHP_EOL;
        exit;
    }

    if ($action === 'usage') {
        $guard = \CenoSearch\Guard::configured();
        if (!$guard) {
            throw new RuntimeException('Brak konfiguracji wyszukiwania.');
        }
        $usage = $guard->usage();
        echo 'SerpAPI: ' . $usage['used'] . '/' . $usage['limit'] . ', odnowienie ' . gmdate('Y-m-d', $usage['ends']) . ' (UTC).' . PHP_EOL;
        exit;
    }

    if ($action === 'smtp-test') {
        $mail = alertMailSettings($config);
        if (!$mail) {
            throw new RuntimeException('Brak konfiguracji SMTP.');
        }
        smtpSend($mail, $mail['SMTP_USERNAME'], 'Test SMTP CenoSzukacza', 'Test wysyłki do własnej skrzynki SMTP.', 'smtp-test-' . bin2hex(random_bytes(6)));
        echo "SMTP zaakceptował wiadomość.\n";
        exit;
    }
    fwrite(STDERR, "Użycie: php price-alerts-worker.php check | backup | usage | smtp-test\n");
    exit(2);
} catch (RuntimeException $e) {
    fwrite(STDERR, ($e instanceof PDOException ? 'Błąd bazy alertów.' : $e->getMessage()) . PHP_EOL);
    exit(1);
}
