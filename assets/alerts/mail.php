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

function mailAddress(string $address): ?string
{
    $address = strtolower(trim($address));
    if (strlen($address) > 254 || !filter_var($address, FILTER_VALIDATE_EMAIL)
        || !preg_match('/^[a-z0-9.!#$%&\x27*+\/=?^_\x60{|}~-]+@[a-z0-9.-]+$/D', $address)) {
        return null;
    }
    return $address;
}

function alertMailSettings(array $config): ?array
{
    $path = $config['directory'] . '/mail.env';
    if (!is_readable($path)) {
        return null;
    }
    $mail = parse_ini_file($path, false, INI_SCANNER_RAW);
    if (!is_array($mail) || !mailAddress($mail['SMTP_USERNAME'] ?? '')
        || !is_string($mail['SMTP_PASSWORD'] ?? null) || strlen($mail['SMTP_PASSWORD']) < 12) {
        return null;
    }
    return $mail;
}

function smtpSend(array $mail, string $recipient, string $subject, string $text, string $messageId): void
{
    $from = mailAddress($mail['SMTP_USERNAME']);
    $to = mailAddress($recipient);
    if (!$from || !$to || !preg_match('/^[a-z0-9.-]{1,100}$/D', $messageId)) {
        throw new RuntimeException('Nieprawidłowe dane pocztowe.');
    }
    $domain = substr(strrchr($from, '@'), 1);
    $text = str_replace(["\r\n", "\r"], "\n", $text);
    $headers = [
        'Date: ' . gmdate('D, d M Y H:i:s') . ' +0000',
        'From: CenoSzukacz <' . $from . '>',
        'To: <' . $to . '>',
        'Subject: =?UTF-8?B?' . base64_encode($subject) . '?=',
        'Message-ID: <' . $messageId . '@' . $domain . '>',
        'MIME-Version: 1.0',
        'Content-Type: text/plain; charset=UTF-8',
        'Content-Transfer-Encoding: quoted-printable',
    ];
    $payload = implode("\r\n", $headers) . "\r\n\r\n"
        . quoted_printable_encode(str_replace("\n", "\r\n", $text)) . "\r\n";
    $offset = 0;
    $curl = curl_init('smtp://smtp.dpoczta.pl:587');
    curl_setopt_array($curl, [
        CURLOPT_USE_SSL => CURLUSESSL_ALL,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_USERNAME => $from,
        CURLOPT_PASSWORD => $mail['SMTP_PASSWORD'],
        CURLOPT_MAIL_FROM => '<' . $from . '>',
        CURLOPT_MAIL_RCPT => ['<' . $to . '>'],
        CURLOPT_UPLOAD => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_READFUNCTION => static function ($handle, $stream, int $length) use ($payload, &$offset): string {
            $part = substr($payload, $offset, $length);
            $offset += strlen($part);
            return $part;
        },
    ]);
    $result = curl_exec($curl);
    $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    if ($result === false || $status < 200 || $status >= 300) {
        throw new RuntimeException('SMTP ' . $status . ', cURL ' . curl_errno($curl));
    }
}

function requestMailCode(PDO $db, int $id, string $email, callable $send): bool
{
    if (!useLimit($db, 'mail-code:global', 3600, 15)
        || !useLimit($db, 'mail-code:account:' . $id, 900, 2)) {
        return false;
    }
    $code = (string) random_int(10000000, 99999999);
    $expires = time() + 900;
    $hash = password_hash($code, PASSWORD_DEFAULT);
    run($db, '
        INSERT INTO alert_mail (account_id, pending_email, code_hash, expires, attempts) VALUES (?, ?, ?, ?, 0)
        ON CONFLICT(account_id) DO UPDATE SET pending_email=excluded.pending_email,
            code_hash=excluded.code_hash, expires=excluded.expires, attempts=0
    ', [$id, $email, $hash, $expires]);
    try {
        $send($email, 'Kod potwierdzenia e-mail', "Kod potwierdzenia CenoSzukacza: $code\n\nKod jest ważny 15 minut. Jeśli nie dodajesz alertów, zignoruj tę wiadomość.", 'verify-' . bin2hex(random_bytes(12)));
    } catch (Throwable $e) {
        run($db, 'UPDATE alert_mail SET pending_email = NULL, code_hash = NULL, expires = 0 WHERE account_id = ? AND code_hash = ?', [$id, $hash]);
        throw $e;
    }
    return true;
}

function verifyMailCode(PDO $db, int $id, string $code): bool
{
    if (!preg_match('/^\d{8}$/D', $code)) {
        return false;
    }
    return atomic($db, static function () use ($db, $id, $code): bool {
        $row = run($db, 'SELECT * FROM alert_mail WHERE account_id = ?', [$id])->fetch(PDO::FETCH_ASSOC);
        if (!$row || !$row['code_hash'] || $row['expires'] <= time() || $row['attempts'] >= 5) {
            return false;
        }
        if (!password_verify($code, $row['code_hash'])) {
            run($db, 'UPDATE alert_mail SET attempts = attempts + 1 WHERE account_id = ?', [$id]);
            return false;
        }
        run($db, '
            UPDATE alert_mail SET verified_email = pending_email, pending_email = NULL, code_hash = NULL,
                expires = 0, attempts = 0 WHERE account_id = ?
        ', [$id]);
        return true;
    });
}

function deliverAlertMail(PDO $db, callable $send, string $host): array
{
    $now = time();
    $sent = 0;
    $failed = 0;
    $pending = run($db, '
        SELECT o.alert_id, o.attempts, a.title, a.latest
        FROM alert_outbox o JOIN alerts a ON a.id = o.alert_id
        WHERE o.sent_at IS NULL AND o.attempts < 3 AND o.next_at <= ?
        ORDER BY o.next_at LIMIT 10
    ', [$now])->fetchAll(PDO::FETCH_ASSOC);
    foreach ($pending as $item) {
        $id = (int) $item['alert_id'];
        $email = run($db, '
            SELECT m.verified_email FROM alert_mail m JOIN alerts a ON a.account_id = m.account_id WHERE a.id = ?
        ', [$id])->fetchColumn();
        if (!$email) {
            run($db, 'DELETE FROM alert_outbox WHERE alert_id = ?', [$id]);
            continue;
        }
        $price = number_format((int) $item['latest'] / 100, 2, ',', ' ') . ' zł';
        try {
            $send($email, 'Twoja oferta osiągnęła cenę docelową', $item['title'] . "\nAktualna cena: $price"
                . "\n\nSprawdź alert: https://$host/premium", 'alert-' . $id);
            run($db, 'UPDATE alert_outbox SET sent_at = ? WHERE alert_id = ?', [time(), $id]);
            ++$sent;
        } catch (Throwable) {
            run($db, 'UPDATE alert_outbox SET attempts = attempts + 1, next_at = ? WHERE alert_id = ?',
                [$now + 1200 * (1 + (int) $item['attempts']), $id]);
            ++$failed;
        }
    }
    run($db, 'UPDATE alert_mail SET pending_email = NULL, code_hash = NULL WHERE code_hash IS NOT NULL AND expires < ?', [$now]);
    return ['mail_sent' => $sent, 'mail_failed' => $failed];
}
