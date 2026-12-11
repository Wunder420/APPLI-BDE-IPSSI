<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function newsResponse(int $status, array $data): void
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

$category = (string) ($_GET['category'] ?? 'all');
$query = trim((string) ($_GET['q'] ?? ''));
if (!in_array($category, ['all', 'cyber', 'data'], true)) {
    newsResponse(400, ['error' => 'Catégorie de veille invalide.']);
}
if (strlen($query) > 100) {
    newsResponse(400, ['error' => 'La recherche est limitée à 100 caractères.']);
}

$siteQuery = match ($category) {
    'cyber' => 'site:www.usine-digitale.fr/cybersecurite/',
    'data' => 'site:www.usine-digitale.fr (data OR données OR datacenter OR "data center")',
    default => 'site:www.usine-digitale.fr',
};
$searchQuery = trim($siteQuery . ' ' . $query);
$feedUrl = 'https://news.google.com/rss/search?' . http_build_query([
    'q' => $searchQuery,
    'hl' => 'fr',
    'gl' => 'FR',
    'ceid' => 'FR:fr',
]);

$cachePath = sys_get_temp_dir() . '/bde-news-v2-' . hash('sha256', $category . "\0" . $query) . '.json';
$cachedPayload = null;
if (is_file($cachePath)) {
    $cachedJson = file_get_contents($cachePath);
    $cachedPayload = is_string($cachedJson) ? json_decode($cachedJson, true) : null;
    if (is_array($cachedPayload) && (time() - (int) ($cachedPayload['_cachedAt'] ?? 0)) <= 60) {
        unset($cachedPayload['_cachedAt']);
        $cachedPayload['cached'] = true;
        newsResponse(200, $cachedPayload);
    }
}

$xmlBody = false;
$httpStatus = 0;
$curlError = '';
for ($attempt = 0; $attempt < 2; $attempt++) {
    $curl = curl_init($feedUrl);
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 3,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_USERAGENT => 'BDE-IPSSI-News/1.0 (campus reading list)',
        CURLOPT_HTTPHEADER => ['Accept: application/rss+xml, application/xml;q=0.9'],
    ]);
    $xmlBody = curl_exec($curl);
    $httpStatus = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $curlError = curl_error($curl);
    curl_close($curl);
    if (is_string($xmlBody) && $httpStatus >= 200 && $httpStatus < 300) {
        break;
    }
    if ($attempt === 0) {
        usleep(250000);
    }
}

if (!is_string($xmlBody) || $httpStatus < 200 || $httpStatus >= 300) {
    error_log('BDE veille RSS indisponible: HTTP ' . $httpStatus . ' ' . $curlError);
    if (is_array($cachedPayload) && isset($cachedPayload['articles'])) {
        unset($cachedPayload['_cachedAt']);
        $cachedPayload['cached'] = true;
        $cachedPayload['stale'] = true;
        newsResponse(200, $cachedPayload);
    }
    newsResponse(502, ['error' => 'La recherche d’articles est temporairement indisponible. Réessaie dans un instant.']);
}

libxml_use_internal_errors(true);
$feed = simplexml_load_string($xmlBody, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
if (!$feed instanceof SimpleXMLElement) {
    libxml_clear_errors();
    newsResponse(502, ['error' => 'Le flux d’actualités a renvoyé un format invalide.']);
}

$cutoff = new DateTimeImmutable('-180 days');
$articles = [];
foreach ($feed->channel->item as $item) {
    $title = trim((string) $item->title);
    $source = $item->source;
    $sourceUrl = (string) ($source['url'] ?? '');
    $sourceHost = strtolower((string) parse_url($sourceUrl, PHP_URL_HOST));
    if ($sourceHost !== 'www.usine-digitale.fr' || $title === '') {
        continue;
    }

    try {
        $published = new DateTimeImmutable((string) $item->pubDate);
    } catch (Throwable) {
        continue;
    }
    if ($published < $cutoff) {
        continue;
    }

    $displayTitle = preg_replace('/\s+-\s+L[’\']Usine Digitale$/u', '', $title) ?? $title;
    $description = html_entity_decode(strip_tags((string) $item->description), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $description = preg_replace('/\s+/u', ' ', trim($description)) ?? '';
    $description = preg_replace('/^' . preg_quote($displayTitle, '/') . '\s*/iu', '', $description) ?? $description;
    $description = preg_replace('/\s*L[’\']Usine Digitale\s*$/iu', '', $description) ?? $description;
    $description = trim($description, " \t\n\r\0\x0B-–—|·");
    if (strcasecmp($description, $displayTitle) === 0) {
        $description = '';
    }
    $articleUrl = trim((string) $item->link);
    if (!filter_var($articleUrl, FILTER_VALIDATE_URL)) {
        continue;
    }

    $articles[] = [
        'id' => sha1($articleUrl),
        'title' => $displayTitle,
        'summary' => $description,
        'url' => $articleUrl,
        'publishedAt' => $published->format(DateTimeInterface::ATOM),
        'source' => 'L’Usine Digitale',
        'category' => $category === 'all' ? 'tech' : $category,
    ];
}

usort($articles, static fn (array $left, array $right): int => strcmp($right['publishedAt'], $left['publishedAt']));
$response = [
    'articles' => array_slice($articles, 0, 30),
    'category' => $category,
    'query' => $query,
    'updatedAt' => (new DateTimeImmutable())->format(DateTimeInterface::ATOM),
    'sourceLabel' => 'Résultats RSS Google Actualités · source vérifiée L’Usine Digitale',
    'cached' => false,
    'stale' => false,
];
$cachePayload = $response;
$cachePayload['_cachedAt'] = time();
file_put_contents($cachePath, json_encode($cachePayload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), LOCK_EX);
newsResponse(200, $response);
