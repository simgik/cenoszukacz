<?php
declare(strict_types=1);

use function CenoSite\{h, isPremium};

define('CENO_SEARCH', true);
define('CENO_SITE', true);
require __DIR__ . '/assets/search/guard.php';
require __DIR__ . '/assets/site.php';

header('Cache-Control: no-store');

/** ?kod= podaje Traefik przy błędach 403 i 404, ?p= strona główna przy limicie, przerwie i awarii. */
$errors = [
    403 => ['Tu nie wejdziesz', 'Ten adres jest zamknięty dla odwiedzających.'],
    404 => ['Nie ma takiej strony', 'Szukacz sprawdził wszystkie półki i nic tu nie znalazł.'],
    503 => ['Mamy awarię', 'Szukacz poszedł po nowe okulary. Bez nich myli promocję z paragonem. Spróbuj później.'],
];
$page = is_string($_GET['p'] ?? null) ? $_GET['p'] : '';
$code = (int) (is_string($_GET['kod'] ?? null) ? $_GET['kod'] : 0);
$receipt = null;

if ($page === 'dzis') {
    $code = 200;
    $premium = isPremium();
    $limit = $premium ? \CenoSearch\Guard::DAILY_PREMIUM : \CenoSearch\Guard::DAILY;
    $title = 'Ale dziś było szaleństwo!';
    $lead = 'Nowe wyszukania czekają jutro.';
    $receipt = [
        [$limit . ' × nowe wyszukanie', '0,00'],
        ['1 × „tylko popatrzę”', '0,00'],
        ['1 × mina na widok ceny', '0,00'],
        ['Rabat za wytrwałość', '−100%'],
    ];
    $total = ['Suma szaleństwa', $limit . ' z ' . $limit];
} elseif ($page === 'miesiac') {
    $code = 200;
    $title = 'Wszyscy zaszaleli i limit padł!';
    $lead = 'Wracamy, gdy tylko się odnowi.';
    $receipt = [
        ['Polowanie na okazje', '0,00'],
        ['Porównywanie do ostatniego grosza', '0,00'],
        ['„To już ostatnie, obiecuję”', '0,00'],
        ['Rabat dla stałych bywalców', '−100%'],
    ];
    $total = ['Suma szaleństwa', 'komplet'];
} elseif ($page === 'przerwa') {
    $code = 503;
    $title = 'Mamy przerwę';
    $lead = 'Autor coś tu poprawia. Zajrzyj później.';
} else {
    $code = isset($errors[$code]) ? $code : ($page === 'awaria' ? 503 : 404);
    [$title, $lead] = $errors[$code];
}
http_response_code($code);
$showCode = !$receipt && $page !== 'przerwa';
?>
<!doctype html>
<html lang="pl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title><?= h(($showCode ? $code . ' ' : '') . $title) ?> | CenoSzukacz</title>
<link rel="stylesheet" href="/assets/panel.css">
<style>
main{min-height:100vh;min-height:100svh;display:flex;flex-direction:column;align-items:center;justify-content:center;text-align:center}
h1{font-size:clamp(2.2rem,9vw,3.4rem);margin:0 0 .4rem;text-wrap:balance}
.lead{font-size:1.15rem;margin:0 0 1.4rem}
.code{font:800 6rem/1 'Barlow Condensed',sans-serif;color:var(--accent);margin:0}
.actions{margin:1.2rem 0 0}
#reason{position:fixed;right:.6rem;bottom:.4rem;color:#777;font-size:.7rem}

/* Drukarka: papier wysuwa się skokami ze szczeliny. */
.printer{width:min(20rem,100%)}
.slot{height:.9rem;border-radius:.45rem;background:linear-gradient(#ffa43e,var(--accent) 45%,#8a4700);position:relative;z-index:1}
.window{overflow:hidden;margin:-.35rem .8rem 0;padding-bottom:.2rem}
.paper{background:#f3f1ec;color:#1b1b1b;padding:1.5rem 1rem 1.6rem;font:500 1rem/1.35 'Barlow',sans-serif;
  -webkit-mask:conic-gradient(from -45deg at bottom,#0000,#000 1deg 89deg,#0000 90deg) 50%/.8rem 100%;
  mask:conic-gradient(from -45deg at bottom,#0000,#000 1deg 89deg,#0000 90deg) 50%/.8rem 100%;
  animation:print 2.6s steps(13) both}
.paper strong{font:800 1.5rem/1.1 'Barlow Condensed',sans-serif}
.paper p{margin:0}
.paper dl{margin:.9rem 0 0;padding-top:.7rem;border-top:2px dashed #1b1b1b;display:grid;grid-template-columns:1fr auto;gap:.3rem .8rem;text-align:left}
.paper dd{margin:0;text-align:right;font-variant-numeric:tabular-nums}
.paper .total{font:800 1.3rem/1.2 'Barlow Condensed',sans-serif}
.bars{height:2.6rem;margin:1.1rem auto 0;width:80%;background:
  repeating-linear-gradient(90deg,#1b1b1b 0 2px,#0000 2px 5px,#1b1b1b 5px 6px,#0000 6px 10px,#1b1b1b 10px 14px,#0000 14px 17px)}
@keyframes print{from{transform:translateY(-100%)}to{transform:none}}
@media(prefers-reduced-motion:reduce){.paper{animation:none}}
</style>
</head>
<body>
<main>
<?php if ($showCode): ?>
<p class="code"><?= $code ?></p>
<?php endif; ?>
<h1><?= h($title) ?></h1>
<p class="lead"><?= h($lead) ?></p>
<?php if ($receipt): ?>
<div class="printer">
  <div class="slot"></div>
  <div class="window">
    <div class="paper">
      <strong>CenoSzukacz</strong>
      <p>Paragon niefiskalny</p>
      <dl>
      <?php foreach ($receipt as [$item, $price]): ?>
        <dt><?= h($item) ?></dt><dd><?= h($price) ?></dd>
      <?php endforeach; ?>
      </dl>
      <dl class="total"><dt><?= h($total[0]) ?></dt><dd><?= h($total[1]) ?></dd></dl>
      <div class="bars" aria-hidden="true"></div>
    </div>
  </div>
</div>
<?php endif; ?>
<?php if ($page === 'dzis'): ?>
<p class="actions"><a href="/">Wróć do wyszukiwarki</a><br><small class="muted">To, czego szukasz drugi raz w ciągu godziny, nie liczy się do limitu.</small></p>
<?php if (!$premium): ?>
<p class="actions">Masz kod VIP? <a href="/premium">Wpisz go i szukaj <?= \CenoSearch\Guard::DAILY_PREMIUM ?> razy dziennie</a></p>
<?php endif; ?>
<?php elseif ($page !== 'miesiac'): ?>
<p class="actions"><a href="/">Przejdź do wyszukiwarki</a></p>
<?php endif; ?>
</main>
<small id="reason"></small>
<script>
  try { document.getElementById('reason').textContent = decodeURIComponent(location.hash.slice(1)).slice(0, 60); } catch {}
</script>
</body>
</html>
