<?php
declare(strict_types=1);

use function CenoAlerts\{addAlert, alertMailSettings, cents, device, mailAddress, offerUrl, open, requestMailCode, run, settings, smtpSend, verifyMailCode};
use function CenoSite\{back, field, flash, forgetCode, h, localDate, normalize, pageHeaders, rememberCode, sameOrigin, visitor};

define('CENO_ALERTS', true);
define('CENO_SEARCH', true);
define('CENO_SITE', true);
require __DIR__ . '/assets/alerts/store.php';
require __DIR__ . '/assets/alerts/mail.php';
require __DIR__ . '/assets/search/guard.php';
require __DIR__ . '/assets/site.php';

$nonce = pageHeaders();
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if (!in_array($method, ['GET', 'POST'], true)) {
    http_response_code(405);
    exit;
}

function money(int $value): string
{
    return number_format($value / 100, 2, ',', ' ') . ' zł';
}

try {
    $config = settings();
    if (!$config || !hash_equals($config['host'], strtolower($_SERVER['HTTP_HOST'] ?? ''))) {
        http_response_code(404);
        exit;
    }
    $visitor = visitor();
    $premium = $visitor['valid'] ?? false;
    $db = $visitor ? open($config) : null;
    $id = $visitor ? device($db, $visitor['device'], $premium) : null;

    if ($method === 'GET' && isset($_GET['status'])) {
        $unread = $premium && $id ? (int) run($db, 'SELECT COUNT(*) FROM alerts WHERE account_id = ? AND triggered_at IS NOT NULL AND read_at IS NULL', [$id])->fetchColumn() : 0;
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['premium' => $premium, 'unread' => $unread,
            'ads' => CenoSite\settings()[$premium ? 'ads_premium' : 'ads']], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        exit;
    }

    $mail = $premium ? alertMailSettings($config) : null;
    if ($method === 'POST') {
        if (!sameOrigin($config['host'])) {
            http_response_code(403);
            exit('Odśwież stronę i spróbuj ponownie.');
        }
        $action = field('action');
        if ($action === 'code') {
            $guard = \CenoSearch\Guard::configured();
            if ($guard && !$guard->attempt($_SERVER, 'kod')) {
                back('/premium', 'Za dużo prób. Spróbuj ponownie za 15 minut.', true);
            }
            if (!isset(\CenoSite\codes()[normalize(field('code'))])) {
                back('/premium', 'Nie ma takiego kodu. Sprawdź, czy jest wpisany bez literówki.', true);
            }
            rememberCode(field('code'));
            back('/premium', 'Premium włączone w tej przeglądarce.');
        }
        if (!$premium) {
            back('/premium', 'Najpierw wpisz kod.', true);
        }
        if ($action === 'leave') {
            if ($id) {
                run($db, 'DELETE FROM accounts WHERE id = ?', [$id]);
            }
            forgetCode();
            back('/premium', 'Premium wyłączone. Alerty i historia usunięte.');
        }
        if ($action === 'add') {
            $query = field('query');
            $title = field('title');
            $link = offerUrl(field('offer_url'));
            $target = cents(field('target'));
            if ($query === '' || strlen($query) > 200 || $title === '' || strlen($title) > 400 || !$link || !$target) {
                back('/premium', 'Wybierz ofertę z wyszukiwarki i podaj cenę w złotych, np. 149,99.', true);
            }
            $id ??= device($db, $visitor['device'], true, true);
            try {
                addAlert($db, $id, $query, $link, $title, $target);
            } catch (RuntimeException $e) {
                if ($e instanceof PDOException) {
                    throw $e;
                }
                back('/premium', $e->getMessage(), true);
            }
            back('/premium?zapisano=1', 'Alert zapisany.');
        }
        if ($action === 'remove') {
            run($db, 'DELETE FROM alerts WHERE id = ? AND account_id = ?', [(int) field('id'), $id]);
            back('/premium', 'Alert usunięty.');
        }
        if ($action === 'read') {
            run($db, 'UPDATE alerts SET read_at = ? WHERE id = ? AND account_id = ? AND triggered_at IS NOT NULL',
                [time(), (int) field('id'), $id]);
            back('/premium', 'Oznaczono jako przeczytany.');
        }
        if ($action === 'mail_request' && $mail) {
            $email = mailAddress(field('email'));
            if (!$email) {
                back('/premium', 'Podaj prawidłowy adres e-mail.', true);
            }
            $id ??= device($db, $visitor['device'], true, true);
            try {
                $sent = requestMailCode($db, $id, $email, static fn (...$args) => smtpSend($mail, ...$args));
            } catch (Throwable $e) {
                error_log('CenoSzukacz mail confirmation: ' . get_class($e));
                back('/premium', 'Nie udało się wysłać kodu. Spróbuj później.', true);
            }
            back('/premium', $sent ? 'Kod został wysłany.' : 'Limit wysyłki kodów. Spróbuj później.', !$sent);
        }
        if ($action === 'mail_verify' && $mail && $id) {
            $verified = verifyMailCode($db, $id, field('code'));
            back('/premium', $verified ? 'Alerty e-mail są włączone.' : 'Kod jest nieprawidłowy lub wygasł.', !$verified);
        }
        if ($action === 'mail_remove' && $id) {
            run($db, 'DELETE FROM alert_mail WHERE account_id = ?', [$id]);
            back('/premium', 'Alerty e-mail zostały wyłączone.');
        }
        http_response_code(400);
        exit('Nieznana operacja.');
    }

    $flash = flash();
    if ($visitor && !$premium) {
        // Ciasteczko zostaje: po wpisaniu nowego kodu wrócą alerty tej przeglądarki.
        $flash ??= ['Twój kod już nie działa. Wpisz nowy.', true];
    }
    $alerts = $premium && $id ? run($db, 'SELECT * FROM alerts WHERE account_id = ? ORDER BY (triggered_at IS NOT NULL), id', [$id])->fetchAll(PDO::FETCH_ASSOC) : [];
    $active = count(array_filter($alerts, static fn (array $alert): bool => $alert['triggered_at'] === null));
    $prices = [];
    foreach ($alerts ? run($db, 'SELECT prices.* FROM prices JOIN alerts ON alerts.id = prices.alert_id WHERE alerts.account_id = ? ORDER BY day DESC', [$id]) : [] as $sample) {
        $prices[$sample['alert_id']][] = $sample;
    }
    $mailProfile = $premium && $id ? run($db, 'SELECT verified_email, pending_email, expires FROM alert_mail WHERE account_id = ?', [$id])->fetch(PDO::FETCH_ASSOC) : null;
} catch (Throwable $e) {
    error_log('CenoSzukacz premium: ' . get_class($e));
    http_response_code(503);
    exit('Premium jest chwilowo niedostępne.');
}
?>
<!doctype html>
<html lang="pl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title><?= $premium ? 'Twoje Premium' : 'Wersja premium' ?> | CenoSzukacz</title>
<link rel="stylesheet" href="/assets/panel.css">
</head>
<body>
<main>
<a href="/">Wróć do wyszukiwarki</a>
<h1><?= $premium ? 'Twoje Premium' : 'Wersja premium' ?></h1>
<?php if ($flash): ?>
<p class="notice<?= $flash[1] ? ' error' : '' ?>" role="status"><?= h($flash[0]) ?></p>
<?php endif; ?>
<?php if (!$premium): ?>
<p class="lead">Wpisz kod raz, a ta przeglądarka go zapamięta. Nie zakładasz konta i nic nie płacisz.</p>
<div class="coupon">
  <div class="coupon-stub" aria-hidden="true">VIP</div>
  <form class="coupon-body" method="post" action="/premium">
    <label>Twój kod <input name="code" autocomplete="off" autocapitalize="off" spellcheck="false" required maxlength="100"></label>
    <button name="action" value="code">Włącz Premium</button>
  </form>
</div>
<p>Nie masz kodu? Kody rozdaje autor strony. <a href="mailto:<?= CenoSite\CONTACT ?>?subject=Kod%20VIP%20do%20CenoSzukacza">Skontaktuj się z nami</a></p>
<section>
  <h2>Co daje kod</h2>
  <ul class="gains">
    <li><?= \CenoSearch\Guard::DAILY_PREMIUM ?> nowych wyszukań dziennie zamiast <?= \CenoSearch\Guard::DAILY ?></li>
    <li><?= CenoAlerts\PREMIUM_LIMIT ?> alerty cenowe: podajesz cenę, a my sprawdzamy, czy oferta do niej spadła</li>
    <li>Historia cen ofert z alertem z ostatnich 90 dni</li>
    <li>Historia Twoich wyszukiwań z 30 dni, zapisana tylko w tej przeglądarce</li>
  </ul>
</section>
<?php else: ?>
<p class="lead">Masz <?= \CenoSearch\Guard::DAILY_PREMIUM ?> nowych wyszukań dziennie. Aktywne alerty: <?= $active ?> z <?= CenoAlerts\PREMIUM_LIMIT ?>.</p>
<section id="create" hidden>
  <h2>Nowy alert</h2>
  <form method="post" action="/premium">
    <input type="hidden" name="query"><input type="hidden" name="offer_url"><input type="hidden" name="title">
    <strong id="selected"></strong>
    <label>Powiadom, gdy cena spadnie do (zł) <input name="target" inputmode="decimal" required maxlength="12" placeholder="149,99"></label>
    <button name="action" value="add">Zapisz alert</button>
  </form>
</section>
<section>
  <h2>Alerty cenowe</h2>
  <?php if (!$alerts): ?><p>Nie masz jeszcze alertów. <a href="/">Wyszukaj produkt</a> i przy ofercie kliknij „Ustaw alert”.</p><?php endif; ?>
<?php foreach ($alerts as $alert):
    $triggered = $alert['triggered_at'] !== null;
    $unread = $triggered && $alert['read_at'] === null;
?>
  <article<?= $unread ? ' class="hit"' : '' ?>>
    <h3><?php if (offerUrl($alert['offer_url'])): ?><a href="<?= h($alert['offer_url']) ?>" rel="noreferrer"><?= h($alert['title']) ?></a><?php else: ?><?= h($alert['title']) ?><?php endif; ?></h3>
    <p>Cel: <strong><?= money((int) $alert['target']) ?></strong><?php if ($alert['latest'] !== null): ?>, ostatnia znana cena: <strong><?= money((int) $alert['latest']) ?></strong><?php endif; ?></p>
    <?php if ($triggered): ?>
    <p><strong>Cena spadła do celu</strong> <?= localDate((int) $alert['triggered_at']) ?></p>
    <?php elseif ($alert['checked_at'] === null): ?>
    <p class="muted">Czeka na pierwsze sprawdzenie.</p>
    <?php else: ?>
    <p class="muted">Sprawdzono <?= localDate((int) $alert['checked_at']) ?><?= $alert['found'] ? '' : ', oferta nie miała wtedy ceny' ?></p>
    <?php endif; ?>
    <?php if (!empty($prices[$alert['id']])): ?>
    <details>
      <summary>Historia cen</summary>
      <table><thead><tr><th scope="col">Data</th><th scope="col">Cena</th></tr></thead><tbody>
      <?php foreach ($prices[$alert['id']] as $point): ?>
        <tr><td><?= h($point['day']) ?></td><td><?= money((int) $point['amount']) ?></td></tr>
      <?php endforeach; ?>
      </tbody></table>
    </details>
    <?php endif; ?>
    <form class="row" method="post" action="/premium">
      <input type="hidden" name="id" value="<?= (int) $alert['id'] ?>">
      <?php if ($unread): ?><button class="secondary" name="action" value="read">Oznacz jako przeczytany</button><?php endif; ?>
      <button class="secondary" name="action" value="remove">Usuń alert</button>
    </form>
  </article>
<?php endforeach; ?>
</section>
<?php if ($mail || !empty($mailProfile['verified_email'])): ?>
<section>
  <h2>Alerty e-mail</h2>
  <?php if (!empty($mailProfile['verified_email'])): ?>
  <p>Powiadomienia przychodzą na <?= h($mailProfile['verified_email']) ?>.</p>
  <form method="post" action="/premium"><button class="secondary" name="action" value="mail_remove">Wyłącz alerty e-mail</button></form>
  <?php endif; ?>
  <?php if ($mail): ?>
  <form method="post" action="/premium">
    <label>Adres do powiadomień <input type="email" name="email" maxlength="254" autocomplete="email" required></label>
    <button name="action" value="mail_request">Wyślij kod</button>
  </form>
  <?php if (!empty($mailProfile['pending_email']) && (int) $mailProfile['expires'] > time()): ?>
  <p>Kod wysłany na <?= h($mailProfile['pending_email']) ?>.</p>
  <form method="post" action="/premium">
    <label>Kod z wiadomości <input name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{8}" maxlength="8" required></label>
    <button name="action" value="mail_verify">Potwierdź adres</button>
  </form>
  <?php endif; ?>
  <?php endif; ?>
</section>
<?php endif; ?>
<section>
  <h2>Historia wyszukiwań</h2>
  <p class="muted" id="history-note">Frazy z 30 dni zapisują się tylko w tej przeglądarce. Teraz jest tu pusto.</p>
  <ul class="list" id="history"></ul>
  <button class="secondary" id="history-clear" type="button" hidden>Wyczyść historię</button>
</section>
<details>
  <summary>Wyłącz Premium w tej przeglądarce</summary>
  <form id="leave" method="post" action="/premium">
    <p>Usuniemy zapamiętany kod, alerty i historię wyszukiwań. Kod możesz potem wpisać jeszcze raz.</p>
    <button class="secondary" name="action" value="leave">Wyłącz Premium</button>
  </form>
</details>
<?php endif; ?>
</main>
<?php if ($premium): ?>
<script nonce="<?= h($nonce) ?>">
  const read = (store, key) => { try { return JSON.parse(store.getItem(key) || 'null'); } catch { return null; } };

  if (location.search === '?zapisano=1') {
    sessionStorage.removeItem('cenoAlertOffer');
    history.replaceState(null, '', '/premium');
  }
  const offer = read(sessionStorage, 'cenoAlertOffer');
  if (offer && ['query', 'offer_url', 'title'].every(key => typeof offer[key] === 'string' && offer[key])) {
    const form = document.querySelector('#create form');
    for (const key of ['query', 'offer_url', 'title']) form.elements[key].value = offer[key];
    document.getElementById('selected').textContent = offer.title;
    document.getElementById('create').hidden = false;
  }

  const list = document.getElementById('history');
  const clear = document.getElementById('history-clear');
  const saved = read(localStorage, 'cenoHistory');
  const entries = (Array.isArray(saved) ? saved : []).filter(item => item?.q && item.t > Date.now() - 30 * 864e5);
  for (const { q, t } of entries) {
    const link = document.createElement('a');
    link.href = '/';
    link.textContent = q;
    link.addEventListener('click', () => sessionStorage.setItem('cenoQuery', q));
    const time = document.createElement('small');
    time.className = 'muted';
    time.textContent = new Date(t).toLocaleString('pl-PL', { dateStyle: 'short', timeStyle: 'short' });
    const row = document.createElement('li');
    row.append(link, time);
    list.append(row);
  }
  if (entries.length) {
    document.getElementById('history-note').textContent = 'Frazy z 30 dni zapisują się tylko w tej przeglądarce.';
    clear.hidden = false;
  }
  clear.addEventListener('click', () => {
    localStorage.removeItem('cenoHistory');
    list.replaceChildren();
    clear.hidden = true;
  });
  document.getElementById('leave').addEventListener('submit', () => localStorage.removeItem('cenoHistory'));
</script>
<?php endif; ?>
</body>
</html>
