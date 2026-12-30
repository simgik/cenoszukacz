<?php
declare(strict_types=1);

use CenoSearch\Guard;
use function CenoSite\{addCode, back, codes, cookieOptions, field, flash, h, localDate, pageHeaders, removeCode, sameOrigin, saveSettings};

define('CENO_ALERTS', true);
define('CENO_SEARCH', true);
define('CENO_SITE', true);
require __DIR__ . '/assets/alerts/store.php';
require __DIR__ . '/assets/search/guard.php';
require __DIR__ . '/assets/site.php';

const ADMIN_COOKIE = '__Host-ceno_admin';
const ADMIN_HOURS = 12;
const SHOPS = ['pl' => 'Allegro, OLX i Ceneo', 'intl' => 'AliExpress i Temu'];

$nonce = pageHeaders();
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if (!in_array($method, ['GET', 'POST'], true)) {
    http_response_code(405);
    exit;
}

/** Podpis ważności logowania. Zmiana hasła unieważnia wszystkie logowania. */
function adminToken(int $expires, string $hash): string
{
    return $expires . '.' . hash_hmac('sha256', 'admin|' . $expires, $hash);
}

try {
    $config = \CenoAlerts\settings();
    $hashFile = CenoSite\directory() . '/admin.hash';
    $hash = is_readable($hashFile) ? trim((string) file_get_contents($hashFile)) : '';
    if (!$config || $hash === '' || !hash_equals($config['host'], strtolower($_SERVER['HTTP_HOST'] ?? ''))) {
        http_response_code(404);
        exit;
    }
    $guard = Guard::configured() ?? throw new RuntimeException('Brak konfiguracji wyszukiwania.');
    $cookie = is_string($_COOKIE[ADMIN_COOKIE] ?? null) ? $_COOKIE[ADMIN_COOKIE] : '';
    $expires = (int) $cookie;
    $admin = $expires > time() && hash_equals(adminToken($expires, $hash), $cookie);

    if ($method === 'POST') {
        if (!sameOrigin($config['host'])) {
            http_response_code(403);
            exit('Odśwież stronę i spróbuj ponownie.');
        }
        $action = field('action');
        if ($action === 'login') {
            if (!$guard->attempt($_SERVER, 'admin')) {
                back('/admin', 'Za dużo prób. Spróbuj ponownie za 15 minut.', true);
            }
            if (!password_verify(substr(field('password'), 0, 200), $hash)) {
                back('/admin', 'Niepoprawne hasło.', true);
            }
            $expires = time() + ADMIN_HOURS * 3600;
            setcookie(ADMIN_COOKIE, adminToken($expires, $hash), cookieOptions($expires, 'Strict'));
            back('/admin', 'Zalogowano.');
        }
        if (!$admin) {
            back('/admin', 'Zaloguj się ponownie.', true);
        }
        if ($action === 'logout') {
            setcookie(ADMIN_COOKIE, '', cookieOptions(1, 'Strict'));
            back('/admin', 'Wylogowano.');
        }
        if ($action === 'pause') {
            $pause = field('on') === '1';
            saveSettings(['pause' => $pause]);
            back('/admin', $pause ? 'Przerwa włączona. Odwiedzający widzą stronę przerwy.' : 'Przerwa wyłączona. Strona działa.');
        }
        if ($action === 'code_add') {
            $added = addCode(field('code'));
            back('/admin', $added ? 'Kod dodany.' : 'Nie dodano kodu. Ma mieć co najmniej 4 litery lub cyfry i nie może się powtarzać.', !$added);
        }
        if ($action === 'code_remove') {
            removeCode(field('code'));
            back('/admin', 'Kod usunięty. Osoby z tym kodem straciły Premium.');
        }
        if ($action === 'shops') {
            saveSettings(['pl' => field('pl') === '1', 'intl' => field('intl') === '1']);
            back('/admin', 'Sklepy zapisane.');
        }
        if ($action === 'ads') {
            $texts = static fn (string $name): array => array_map(
                static fn (int $i): string => mb_substr(trim((string) (is_array($_POST[$name] ?? null) && is_string($_POST[$name][$i] ?? null) ? $_POST[$name][$i] : '')), 0, 300),
                [0, 1, 2]);
            saveSettings(['ads' => $texts('ads'), 'ads_premium' => $texts('ads_premium')]);
            back('/admin', 'Teksty zapisane.');
        }
        http_response_code(400);
        exit('Nieznana operacja.');
    }

    $flash = flash();
    if ($admin) {
        $site = CenoSite\settings();
        $usage = $guard->usage();
        $down = $guard->down();
        $errors = $guard->errors();
        $codes = codes();
    }
} catch (Throwable $e) {
    error_log('CenoSzukacz admin: ' . get_class($e));
    http_response_code(503);
    exit('Panel jest chwilowo niedostępny.');
}
?>
<!doctype html>
<html lang="pl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Panel administratora | CenoSzukacz</title>
<link rel="stylesheet" href="/assets/panel.css">
</head>
<body>
<main>
<a href="/">Wróć do wyszukiwarki</a>
<h1>Panel administratora</h1>
<?php if ($flash): ?>
<p class="notice<?= $flash[1] ? ' error' : '' ?>" role="status"><?= h($flash[0]) ?></p>
<?php endif; ?>
<?php if (!$admin): ?>
<section>
  <form method="post" action="/admin">
    <label>Hasło <input type="password" name="password" autocomplete="current-password" required maxlength="200"></label>
    <button name="action" value="login">Zaloguj się</button>
  </form>
</section>
<?php else: ?>
<section>
  <h2>Stan strony</h2>
  <?php if ($site['pause']): ?>
  <p><strong>Przerwa włączona ręcznie.</strong> Nikt nie może teraz szukać.</p>
  <?php elseif ($down): ?>
  <p><strong>Strona stoi.</strong> Powód: <?= h($down[1]) ?>.</p>
  <?php else: ?>
  <p>Strona działa.</p>
  <?php endif; ?>
  <form method="post" action="/admin">
    <input type="hidden" name="on" value="<?= $site['pause'] ? '0' : '1' ?>">
    <button<?= $site['pause'] ? '' : ' class="secondary"' ?> name="action" value="pause"><?= $site['pause'] ? 'Wyłącz przerwę' : 'Włącz przerwę' ?></button>
  </form>
</section>
<section>
  <h2>Zużycie SerpAPI</h2>
  <p><strong><?= $usage['used'] ?></strong> z <?= $usage['limit'] ?> zapytań. Strona staje przy <?= $usage['limit'] - Guard::PAUSE_MARGIN ?>.</p>
  <meter min="0" max="<?= $usage['limit'] ?>" high="<?= (int) ($usage['limit'] * .7) ?>" low="<?= (int) ($usage['limit'] * .4) ?>" optimum="0" value="<?= $usage['used'] ?>"><?= $usage['used'] ?> z <?= $usage['limit'] ?></meter>
  <p class="muted">Limit odnowi się <?= gmdate('d.m.Y', $usage['ends']) ?>.</p>
</section>
<section>
  <h2>Kody VIP</h2>
  <?php if (!$codes): ?><p>Nie ma jeszcze żadnego kodu. Dodaj pierwszy, a potem daj go znajomym.</p><?php endif; ?>
  <ul class="list">
  <?php foreach ($codes as $code): ?>
    <li><strong><?= h($code) ?></strong>
      <form method="post" action="/admin" data-confirm="Usunąć kod „<?= h($code) ?>”? Wszyscy z tym kodem stracą Premium.">
        <input type="hidden" name="code" value="<?= h($code) ?>">
        <button class="secondary" name="action" value="code_remove">Usuń</button>
      </form></li>
  <?php endforeach; ?>
  </ul>
  <form method="post" action="/admin">
    <label for="code">Nowy kod</label>
    <div class="row">
      <input id="code" name="code" required maxlength="100" autocomplete="off" autocapitalize="off" spellcheck="false">
      <button name="action" value="code_add">Dodaj kod</button>
    </div>
    <small class="muted">Wielkość liter, spacje i polskie znaki nie mają znaczenia.</small>
  </form>
</section>
<section>
  <h2>Dodatkowe sklepy</h2>
  <form method="post" action="/admin">
    <?php foreach (SHOPS as $key => $label): ?>
    <label class="check"><input type="checkbox" name="<?= $key ?>" value="1"<?= $site[$key] ? ' checked' : '' ?>> <?= $label ?></label>
    <?php endforeach; ?>
    <button name="action" value="shops">Zapisz sklepy</button>
  </form>
</section>
<section>
  <h2>Teksty w miejscach na reklamy</h2>
  <form method="post" action="/admin">
    <?php foreach (['ads' => 'Dla wszystkich', 'ads_premium' => 'Dla osób z kodem'] as $name => $label): ?>
    <h3><?= $label ?></h3>
      <?php foreach (['duże pole na górze', 'lewe pole', 'prawe pole'] as $i => $place): ?>
    <label><?= ucfirst($place) ?> <textarea name="<?= $name ?>[<?= $i ?>]" maxlength="300"><?= h((string) ($site[$name][$i] ?? '')) ?></textarea></label>
      <?php endforeach; ?>
    <?php endforeach; ?>
    <small class="muted">Puste pole: wszyscy widzą „Miejsce na reklamę”, a osoby z kodem nic. Adres z https:// zamieni się w link.</small>
    <button name="action" value="ads">Zapisz teksty</button>
  </form>
</section>
<section>
  <h2>Ostatnie błędy</h2>
  <?php if (!$errors): ?><p>Brak zapisanych błędów.</p><?php endif; ?>
  <ul class="list">
  <?php foreach ($errors as $error): ?>
    <li><span><?= h($error['message']) ?></span> <small class="muted"><?= localDate((int) $error['at']) ?></small></li>
  <?php endforeach; ?>
  </ul>
</section>
<form method="post" action="/admin"><button class="secondary" name="action" value="logout">Wyloguj</button></form>
<script nonce="<?= h($nonce) ?>">
  for (const form of document.querySelectorAll('[data-confirm]')) {
    form.addEventListener('submit', event => { if (!confirm(form.dataset.confirm)) event.preventDefault(); });
  }
</script>
<?php endif; ?>
</main>
</body>
</html>
