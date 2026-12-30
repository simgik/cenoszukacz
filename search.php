<?php
// Maksymalna liczba dodatkowych zapytan o sklepy dla jednego wyszukiwania nazwy.
const SERPAPI_DETAIL_LIMIT = 6;

ob_start();
define('CENO_SEARCH', true);
define('CENO_SITE', true);
require __DIR__ . '/assets/search/guard.php';
require __DIR__ . '/assets/site.php';
ini_set('display_errors', '0');
ini_set('html_errors', '0');
error_reporting(E_ALL);

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store, max-age=0');
header('Referrer-Policy: no-referrer');

function serpapi_key(): string {
    $key = getenv('SERPAPI_KEY');
    if ($key !== false) {
        return $key;
    }

    $path = dirname(__DIR__) . '/.cenoszukacz-private/serpapi.php';
    if (!is_file($path)) {
        $path = __DIR__ . '/.private/serpapi.php';
    }

    return is_readable($path) ? (string) require $path : '';
}

function json_response($payload, $code = 200) {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    http_response_code($code);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

register_shutdown_function(function () {
    $error = error_get_last();

    if (!$error || !in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        return;
    }

    fail_json('Wyszukiwanie jest chwilowo niedostępne. Spróbuj ponownie.', 500);
});

function fail_json($message, $code = 502) {
    json_response(['error' => $message], $code);
}

function send_rate_limit(\CenoSearch\RateLimit $limit): void {
    header('Retry-After: ' . $limit->retryAfter);
    json_response([
        'error' => $limit->getMessage(),
        'reason' => $limit->reason,
        'retry_after' => $limit->retryAfter,
    ], 429);
}

/** Zapisuje awarię w panelu administratora; bez fraz i danych odwiedzającego. */
function log_problem(string $message): void {
    global $searchGuard;
    error_log('CenoSzukacz ' . $message);
    try {
        $searchGuard?->logError($message);
    } catch (Throwable) {
    }
}

/** Powód przerwy: wariant strony przerwa.php i opis albo null, gdy wyszukiwarka działa. */
function site_down(?\CenoSearch\Guard $guard): ?array {
    return \CenoSite\settings()['pause'] ? ['przerwa', ''] : $guard?->down();
}

function build_query($params) {
    return http_build_query($params, '', '&', PHP_QUERY_RFC3986);
}

function append_query_params($url, $params) {
    $separator = strpos($url, '?') === false ? '?' : '&';
    return $url . $separator . build_query($params);
}

function is_valid_url($url) {
    if (!is_string($url) || $url === '' || !filter_var($url, FILTER_VALIDATE_URL)) {
        return false;
    }

    $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
    return in_array($scheme, ['http', 'https'], true);
}

function source_from_link($link) {
    $host = parse_url($link, PHP_URL_HOST);
    return $host ? preg_replace('/^www\./', '', $host) : '';
}

function fetch_url($url, $headers = [], $timeout = 15) {
    if (!is_valid_url($url)) {
        return ['ok' => false, 'status' => 0, 'body' => ''];
    }

    $curl = curl_init($url);
    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => min(5, $timeout),
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_HTTPHEADER     => $headers,
    ];
    $caFile = __DIR__ . '/assets/certs/cacert.pem';
    if (is_file($caFile)) {
        $options[CURLOPT_CAINFO] = $caFile;
    }
    curl_setopt_array($curl, $options);
    $body = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    return [
        'ok' => is_string($body) && $status >= 200 && $status < 300,
        'status' => $status,
        'body' => is_string($body) ? $body : '',
    ];
}

function fetch_json($url): ?array {
    $response = fetch_url($url, ['Accept: application/json']);
    $GLOBALS['serpapiStatus'] = $response['status'];
    $data = $response['ok'] ? json_decode($response['body'], true) : null;
    if (!is_array($data)) {
        log_problem('SerpAPI: HTTP ' . $response['status'] . ', brak odpowiedzi JSON');
        return null;
    }
    return $data;
}

function normalize_offer($title, $price, $source, $link, $thumbnail = '', $rating = null, $reviews = null) {
    $title = trim((string) $title);
    $price = trim((string) $price);
    $source = trim((string) $source);
    $link = trim((string) $link);
    $thumbnail = trim((string) $thumbnail);

    if ($title === '' || $price === '' || !is_valid_url($link)) {
        return null;
    }

    if ($source === '') {
        $source = source_from_link($link);
    }

    return [
        'title' => $title,
        'price' => $price,
        'source' => $source,
        'link' => $link,
        'thumbnail' => is_valid_url($thumbnail) ? $thumbnail : '',
        'rating' => $rating,
        'reviews' => $reviews,
    ];
}

function dedupe_results($results) {
    $seen = [];
    $unique = [];

    foreach ($results as $result) {
        $key = strtolower(($result['link'] ?? '') . '|' . ($result['title'] ?? '') . '|' . ($result['price'] ?? ''));

        if (isset($seen[$key])) {
            continue;
        }

        $seen[$key] = true;
        $unique[] = $result;
    }

    return $unique;
}

function barcode_from_query(string $query): ?string {
    $digits = preg_replace('/\h+/u', '', $query);
    return $digits !== null && preg_match('/^(?:[0-9]{8}|[0-9]{12,14})$/D', $digits) ? $digits : null;
}

function barcode_checksum_valid(string $barcode): bool {
    $sum = 0;
    for ($i = strlen($barcode) - 1, $weight = 1; $i >= 0; --$i, $weight = 4 - $weight) {
        $sum += (int) $barcode[$i] * $weight;
    }
    return $sum % 10 === 0;
}

function barcode_in_text(string $text, string $barcode): bool {
    preg_match_all('/(?<![0-9])(?:[0-9]{12,14}|[0-9]{8})(?![0-9])/', $text, $matches);
    foreach ($matches[0] as $match) {
        if (ltrim($match, '0') === ltrim($barcode, '0')) {
            return true;
        }
    }
    return false;
}

function barcode_offer_matches(string $title, string $link, string $snippet, string $barcode): bool {
    $pack = preg_match('/(?<![\d.,])(?:[2-9]|[1-9]\d+)\h*(?:szt(?:uki|uk)?\b|[- ]?pak\b|[x×]\h*\d+(?:[,.]\d+)?\h*(?:ml|l|g|kg)\b)|\b(?:wielopak|multipak|multipack|zgrzewka)\b/iu', $title);
    if (!$pack) {
        return barcode_in_text($title . ' ' . $snippet . ' ' . $link, $barcode);
    }

    preg_match_all('/\b(?:EAN|GTIN)(?:-?(?:8|12|13|14))?\h+(?:opakowania(?:\h+zbiorczego)?|kartonu|wielopaku|zgrzewki)\h*[:=]?\h*([0-9]{8}|[0-9]{12,14})(?![0-9])/iu', $snippet, $packCodes);
    return barcode_in_text(implode(' ', $packCodes[1]), $barcode);
}

function organic_offer_price(array $item): string {
    foreach (['top', 'bottom'] as $side) {
        $snippet = $item['rich_snippet'][$side] ?? [];
        if (!isset($snippet['detected_extensions']['price'])) {
            continue;
        }
        foreach ($snippet['extensions'] ?? [] as $extension) {
            if (is_string($extension) && preg_match('/^\h*(\d+(?:[.,\h]\d{3})*(?:[.,]\d{1,2})?)\h*(?:zł|PLN)\h*$/iuD', $extension, $match)
                && preg_match('/[1-9]/', $match[1])) {
                return $match[1] . ' zł';
            }
        }
    }
    return '';
}

function serpapi_search(string $engine, string $query, string $apiKey): ?array {
    global $searchGuard;
    if ($apiKey === '' || $apiKey === 'WKLEJ_TUTAJ_SWOJ_KLUCZ_API') {
        log_problem('SerpAPI: brak klucza w konfiguracji');
        $searchGuard?->markDown(1);
        return null;
    }

    $searchGuard?->upstream();
    $data = fetch_json('https://serpapi.com/search.json?' . build_query([
        'engine' => $engine,
        'q' => $query,
        'gl' => 'pl',
        'hl' => 'pl',
        'api_key' => $apiKey,
    ]));
    $status = $GLOBALS['serpapiStatus'] ?? 0;
    if ($status === 401 || $status === 403) {
        $searchGuard?->markDown(1);
    } elseif ($status === 429) {
        $searchGuard?->markDown(2);
    }
    if (!empty($data['error'])) {
        if (is_string($data['error']) && stripos($data['error'], "hasn't returned any results") !== false) {
            return [];
        }
        log_problem('SerpAPI: dostawca zgłosił błąd wyszukiwania');
        return null;
    }
    return $data;
}

function search_serpapi_barcode(string $barcode): array {
    $data = serpapi_search('google', '"' . $barcode . '"', serpapi_key());
    if ($data === null) {
        return ['results' => [], 'failed' => true];
    }

    $results = [];
    foreach ($data['organic_results'] ?? [] as $item) {
        $title = $item['title'] ?? '';
        $link = $item['link'] ?? '';
        if (!barcode_offer_matches($title, $link, $item['snippet'] ?? '', $barcode)) {
            continue;
        }
        $offer = normalize_offer($title, organic_offer_price($item), $item['source'] ?? '',
            $link, $item['thumbnail'] ?? '');
        if ($offer) {
            $results[] = $offer;
        }
    }
    return ['results' => $results];
}

function search_serpapi($query) {
    global $searchGuard;
    $apiKey = serpapi_key();
    $data = serpapi_search('google_shopping', $query, $apiKey);
    if ($data === null) {
        return ['results' => [], 'failed' => true];
    }

    $results = [];
    $detailRequests = 0;
    $detailLimitError = null;
    $partial = false;

    foreach (($data['shopping_results'] ?? []) as $item) {
        // Tylko bezposredni link oferty. product_link/serpapi_product_api nie sa linkami sklepu.
        $offer = normalize_offer(
            $item['title'] ?? '',
            $item['price'] ?? '',
            $item['source'] ?? '',
            $item['link'] ?? '',
            $item['thumbnail'] ?? '',
            $item['rating'] ?? null,
            $item['reviews'] ?? null
        );

        if ($offer) {
            $results[] = $offer;
            continue;
        }

        if (empty($item['serpapi_immersive_product_api']) || $detailRequests >= SERPAPI_DETAIL_LIMIT || $detailLimitError) {
            continue;
        }

        $detailsUrl = $item['serpapi_immersive_product_api'];
        $parts = parse_url($detailsUrl);
        if (($parts['scheme'] ?? '') !== 'https' || ($parts['host'] ?? '') !== 'serpapi.com'
            || isset($parts['user']) || isset($parts['port'])) {
            continue;
        }

        if (strpos($detailsUrl, 'api_key=') === false) {
            $detailsUrl = append_query_params($detailsUrl, ['api_key' => $apiKey]);
        }

        try {
            $searchGuard?->upstream();
        } catch (\CenoSearch\RateLimit $e) {
            $detailLimitError = $e;
            $partial = true;
            continue;
        }
        ++$detailRequests;
        $details = fetch_json($detailsUrl);

        if ($details === null) {
            $partial = true;
            continue;
        }

        $stores = $details['product_results']['stores'] ?? [];

        foreach ($stores as $store) {
            $storeOffer = normalize_offer(
                $store['title'] ?? ($item['title'] ?? ''),
                $store['price'] ?? $store['total'] ?? ($item['price'] ?? ''),
                $store['name'] ?? ($item['source'] ?? ''),
                $store['link'] ?? '',
                $item['thumbnail'] ?? '',
                $store['rating'] ?? ($item['rating'] ?? null),
                $store['reviews'] ?? ($item['reviews'] ?? null)
            );

            if ($storeOffer) {
                $results[] = $storeOffer;
            }
        }
    }

    if (!$results && $detailLimitError) {
        throw $detailLimitError;
    }
    return ['results' => $results, 'partial' => $partial];
}

/** @param array{0: string, 1: string} $down wariant strony przerwa.php i powód */
function down_response(array $down): never {
    json_response(['down' => $down[0], 'reason' => $down[1]], 503);
}

/** Pobiera kilka adresów naraz. $requests: nazwa => [url, treść POST albo null, timeout]. Zwraca nazwa => tablica z JSON albo null. */
function fetch_parallel(array $requests): array {
    $multi = curl_multi_init();
    $handles = [];
    $caFile = __DIR__ . '/assets/certs/cacert.pem';
    foreach ($requests as $name => [$url, $body, $timeout]) {
        $curl = curl_init($url);
        curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => $timeout,
            CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; CenoSzukacz)',
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'Content-Type: application/json']]);
        if ($body !== null) {
            curl_setopt($curl, CURLOPT_POSTFIELDS, $body);
        }
        if (is_file($caFile)) {
            curl_setopt($curl, CURLOPT_CAINFO, $caFile);
        }
        curl_multi_add_handle($multi, $curl);
        $handles[$name] = $curl;
    }
    do {
        $status = curl_multi_exec($multi, $running);
        if ($running) {
            curl_multi_select($multi, 1);
        }
    } while ($running && $status === CURLM_OK);
    $out = [];
    foreach ($handles as $name => $curl) {
        $data = json_decode((string) curl_multi_getcontent($curl), true);
        $out[$name] = is_array($data) ? $data : null;
        curl_multi_remove_handle($multi, $curl);
    }
    curl_multi_close($multi);
    return $out;
}

function title_has_words(string $title, string $query): bool {
    $lower = mb_strtolower($title, 'UTF-8');
    foreach (preg_split('/\s+/u', mb_strtolower($query, 'UTF-8'), -1, PREG_SPLIT_NO_EMPTY) as $word) {
        if (mb_strpos($lower, $word) === false) {
            return false;
        }
    }
    return true;
}

function pln($value): string {
    return number_format((float) $value, 2, ',', ' ') . ' zł';
}

function private_key(string $file): string {
    $path = dirname(__DIR__) . '/.cenoszukacz-private/' . $file;
    if (!is_file($path)) {
        $path = __DIR__ . '/.private/' . $file;
    }
    $key = is_readable($path) ? (string) require $path : '';
    return str_starts_with($key, 'WKLEJ') ? '' : $key;
}

/** Temu i AliExpress przez SearchAPI. Błąd lub brak kredytów = brak ofert z tego sklepu. */
function search_searchapi(string $query): array {
    $apiKey = private_key('searchapi.php');
    if ($apiKey === '') {
        return ['results' => [], 'failed' => true];
    }
    $requests = [];
    foreach (['Temu' => ['temu_search', 'pl'], 'AliExpress' => ['aliexpress_search', 'pl_PL']] as $shop => [$engine, $language]) {
        $requests[$shop] = ['https://www.searchapi.io/api/v1/search?' . build_query([
            'engine' => $engine, 'q' => $query, 'delivery_country' => 'PL', 'currency' => 'PLN',
            'language' => $language, 'api_key' => $apiKey,
        ]), null, 25];
    }
    $results = [];
    $failed = false;
    foreach (fetch_parallel($requests) as $shop => $data) {
        if (!$data || !empty($data['error'])) {
            $failed = true;
            log_problem('SearchAPI ' . $shop . ': ' . mb_substr((string) ($data['error'] ?? 'brak odpowiedzi'), 0, 120));
            continue;
        }
        $currency = $data['search_information']['currency'] ?? null;
        $count = 0;
        foreach ($data['organic_results'] ?? [] as $item) {
            $title = (string) ($item['title'] ?? '');
            if (($item['currency'] ?? $currency) !== 'PLN' || !is_numeric($item['extracted_price'] ?? null)
                || !title_has_words($title, $query)) {
                continue;
            }
            $offer = normalize_offer($title, pln($item['extracted_price']), $shop, $item['link'] ?? '',
                $item['thumbnail'] ?? '', $item['rating'] ?? null, $item['reviews'] ?? null);
            if ($offer && ++$count <= 10) {
                $results[] = $offer;
            }
        }
    }
    return ['results' => $results, 'failed' => $failed];
}

/** Allegro i Ceneo przez aktory Apify (uruchomienie synchroniczne), OLX bezpośrednio z jego listy ogłoszeń (za darmo). */
function search_apify(string $query): array {
    $token = private_key('apify.php');
    if ($token === '') {
        return ['results' => [], 'failed' => true];
    }
    $actors = [
        'Allegro' => ['lentic_clockss~allegro-scraper', ['mode' => 'search', 'query' => $query, 'maxResults' => 10]],
        'Ceneo' => ['noahadler~ceneo-products', ['query' => $query, 'maxItems' => 10, 'proxyConfiguration' => [
            'useApifyProxy' => true, 'apifyProxyGroups' => ['RESIDENTIAL'], 'apifyProxyCountry' => 'PL']]],
    ];
    $requests = [];
    foreach ($actors as $shop => [$actor, $input]) {
        $requests[$shop] = ['https://api.apify.com/v2/acts/' . $actor . '/run-sync-get-dataset-items?'
            . build_query(['token' => $token, 'timeout' => 60, 'clean' => 'true']),
            json_encode($input, JSON_UNESCAPED_UNICODE), 70];
    }
    $requests['OLX'] = ['https://www.olx.pl/api/v1/offers/?' . build_query(['offset' => 0, 'limit' => 20, 'query' => $query]), null, 15];
    $results = [];
    $failed = false;
    foreach (fetch_parallel($requests) as $shop => $items) {
        if ($shop === 'OLX' && is_array($items['data'] ?? null)) {
            $items = array_map(fn ($ad) => [
                'title' => $ad['title'] ?? '',
                'url' => $ad['url'] ?? '',
                'price' => array_column($ad['params'] ?? [], 'value', 'key')['price'] ?? null,
                'imageUrl' => str_replace(['{width}', '{height}'], ['400', '400'], (string) ($ad['photos'][0]['link'] ?? '')),
            ], $items['data']);
            $items = array_map(fn ($ad) => ['price' => $ad['price']['value'] ?? null, 'currency' => $ad['price']['currency'] ?? ''] + $ad, $items);
        }
        if (!is_array($items) || isset($items['error']) || isset($items['data'])) {
            $failed = true;
            log_problem('Apify ' . $shop . ': ' . mb_substr((string) ($items['error']['message'] ?? 'brak odpowiedzi'), 0, 120));
            continue;
        }
        $count = 0;
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $price = $item['price']['amount'] ?? $item['price'] ?? null;
            $currency = $item['price']['currency'] ?? $item['currency'] ?? 'PLN';
            $title = (string) ($item['title'] ?? '');
            if (!is_numeric($price) || $currency !== 'PLN' || !title_has_words($title, $query)) {
                continue;
            }
            $offer = normalize_offer($title, pln($price), $shop, $item['url'] ?? $item['detailUrl'] ?? '',
                $item['imageUrl'] ?? $item['thumbnailUrl'] ?? ($item['photos'][0] ?? ''));
            if ($offer && ++$count <= 10) {
                $results[] = $offer;
            }
        }
    }
    return ['results' => $results, 'failed' => $failed];
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && isset($_GET['status'])) {
    try {
        $searchGuard = \CenoSearch\Guard::configured();
        $down = site_down($searchGuard);
        $site = \CenoSite\settings();
        json_response(['down' => $down[0] ?? null, 'reason' => $down[1] ?? '', 'intl' => $site['intl'], 'pl' => $site['pl']]);
    } catch (Throwable $e) {
        log_problem('status: ' . get_class($e));
        down_response(['awaria', 'Server error']);
    }
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Allow: POST');
    fail_json('Niedozwolona metoda żądania.', 405);
}

$query = is_string($_POST['q'] ?? null) ? trim($_POST['q']) : '';

if ($query === '') {
    fail_json('Brak frazy wyszukiwania.', 400);
}

$queryLength = function_exists('mb_strlen') ? mb_strlen($query, 'UTF-8') : strlen($query);
if ($queryLength > 200 || !preg_match('//u', $query)) {
    fail_json('Fraza wyszukiwania jest za długa.', 400);
}

$barcode = barcode_from_query($query);
if ($barcode !== null && !barcode_checksum_valid($barcode)) {
    fail_json('Kod kreskowy ma nieprawidłową cyfrę kontrolną. Sprawdź wpisany numer.', 400);
}

$premium = \CenoSite\isPremium();

// only=intl (Temu, AliExpress) albo only=pl (Allegro, OLX, Ceneo): strona pyta o nie równolegle z głównym wyszukaniem.
$only = $_POST['only'] ?? '';
if ($only !== '') {
    if (!in_array($only, ['intl', 'pl'], true) || $barcode !== null || !\CenoSite\settings()[$only]) {
        json_response(['query' => $query, 'results' => []]);
    }
    try {
        $searchGuard = \CenoSearch\Guard::configured();
        if ($down = site_down($searchGuard)) {
            down_response($down);
        }
        $extraKey = $searchGuard?->cacheKey($query, [$only], 0);
        $cached = $extraKey ? $searchGuard->cached($extraKey) : null;
        if ($cached !== null) {
            json_response(['query' => $query] + $cached);
        }
        $searchGuard?->enforceDaily($_SERVER, $only, $premium);
        $found = $only === 'intl' ? search_searchapi($query) : search_apify($query);
        if ($extraKey && !$found['failed']) {
            $searchGuard->save($extraKey, ['results' => $found['results']]);
        } elseif (!$found['results']) {
            $searchGuard?->refundDaily($_SERVER, $only);
        }
    } catch (\CenoSearch\RateLimit $e) {
        send_rate_limit($e);
    } catch (Throwable $e) {
        log_problem('dodatkowe sklepy: ' . get_class($e));
        fail_json('Dodatkowe sklepy są chwilowo niedostępne.', 502);
    }
    json_response(['query' => $query, 'results' => dedupe_results($found['results'])]);
}

$searchGuard = null;
$cacheKey = null;
$response = null;
try {
    $searchGuard = \CenoSearch\Guard::configured();
    if ($down = site_down($searchGuard)) {
        down_response($down);
    }
    if ($searchGuard) {
        $cacheKey = $searchGuard->cacheKey($barcode ?? $query, ['serpapi'], SERPAPI_DETAIL_LIMIT, $barcode !== null);
        $response = $searchGuard->cached($cacheKey);
        if ($response === null) {
            $cacheLock = $searchGuard->lock($cacheKey);
            $response = $searchGuard->cached($cacheKey);
        }
        header('X-Cenoszukacz-Cache: ' . ($response === null ? 'MISS' : 'HIT'));
        if ($response === null) {
            $searchGuard->enforceDaily($_SERVER, 'main', $premium);
        }
    }
} catch (\CenoSearch\RateLimit $e) {
    send_rate_limit($e);
} catch (Throwable $e) {
    log_problem('search guard: ' . get_class($e));
    down_response(['awaria', 'Server error']);
}

if ($response === null) {
    try {
        $found = $barcode === null ? search_serpapi($query) : search_serpapi_barcode($barcode);
    } catch (\CenoSearch\RateLimit $e) {
        send_rate_limit($e);
    } catch (Throwable $e) {
        log_problem('search provider: ' . get_class($e));
        $found = ['results' => [], 'failed' => true];
    }

    $results = dedupe_results($found['results']);
    if (!$results && !empty($found['failed'])) {
        $searchGuard?->refundDaily($_SERVER, 'main');
        if ($down = site_down($searchGuard)) {
            down_response($down);
        }
        fail_json('Wyszukiwanie jest chwilowo niedostępne. Spróbuj ponownie.', 502);
    }

    $response = ['results' => $results];
    if ($barcode !== null) {
        $response['barcode'] = $barcode;
    }
    if ($searchGuard && empty($found['partial']) && empty($found['failed'])) {
        try {
            $searchGuard->save($cacheKey, $response);
        } catch (Throwable $e) {
            log_problem('search cache: ' . get_class($e));
        }
    }
}

json_response(['query' => $query] + $response);
