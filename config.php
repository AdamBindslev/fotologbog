<?php
/**
 * Konfiguration for Logbog
 */

// Applikationsversion & GitHub-repository (bruges til manuelt opdateringstjek i /app/)
define('APP_VERSION', '1.0.1');
define('APP_GITHUB_REPO', 'AdamBindslev/fotologbog');

// Sæt tidszone til København
date_default_timezone_set('Europe/Copenhagen');

// Stier på serveren (defineres først, så database-indstillinger kan indlæses)
define('BASE_DIR', __DIR__);
define('DATA_DIR', BASE_DIR . '/data');
define('UPLOADS_DIR', BASE_DIR . '/uploads');
define('DB_PATH', DATA_DIR . '/logbog.db');

// Indlæs brugerindstillinger fra SQLite (settings-tabellen), hvis databasen allerede findes
$LOGBOG_DB_CONFIG = [];
if (file_exists(DB_PATH) && filesize(DB_PATH) > 0 && extension_loaded('pdo_sqlite')) {
    try {
        $cfgPdo = new PDO('sqlite:' . DB_PATH);
        $cfgPdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $cfgStmt = $cfgPdo->query("SELECT key, value FROM settings WHERE key LIKE 'cfg_%' OR key = 'site_texts_json'");
        if ($cfgStmt) {
            while ($cfgRow = $cfgStmt->fetch(PDO::FETCH_ASSOC)) {
                $LOGBOG_DB_CONFIG[$cfgRow['key']] = (string)$cfgRow['value'];
            }
        }
        $cfgPdo = null;
    } catch (Throwable $e) {
        // Ignorer fejl ved første kørsel før tabeller er oprettet
    }
}

$hasLocalConfigFile = file_exists(__DIR__ . '/config.local.php');
$hasDbSiteConfig = (($LOGBOG_DB_CONFIG['cfg_saved'] ?? '') === '1');

define('LOGBOG_HAS_LOCAL_CONFIG_FILE', $hasLocalConfigFile);
define('LOGBOG_DB_CONFIG_SAVED', $hasDbSiteConfig);

if ($hasDbSiteConfig) {
    // Indstillinger gemt i administrationsfladen har prioritet (config.local.php kan derefter slettes)
    if (array_key_exists('cfg_site_title', $LOGBOG_DB_CONFIG) && trim($LOGBOG_DB_CONFIG['cfg_site_title']) !== '') {
        define('SITE_TITLE', $LOGBOG_DB_CONFIG['cfg_site_title']);
    }
    if (array_key_exists('cfg_site_subtitle', $LOGBOG_DB_CONFIG)) {
        define('SITE_SUBTITLE', $LOGBOG_DB_CONFIG['cfg_site_subtitle']);
    }
    if (array_key_exists('cfg_site_author', $LOGBOG_DB_CONFIG) && trim($LOGBOG_DB_CONFIG['cfg_site_author']) !== '') {
        define('SITE_AUTHOR', $LOGBOG_DB_CONFIG['cfg_site_author']);
    }
    if (array_key_exists('cfg_site_description', $LOGBOG_DB_CONFIG)) {
        define('SITE_DESCRIPTION', $LOGBOG_DB_CONFIG['cfg_site_description']);
    }
    if (array_key_exists('cfg_counter_dev_id', $LOGBOG_DB_CONFIG)) {
        define('COUNTER_DEV_ID', $LOGBOG_DB_CONFIG['cfg_counter_dev_id']);
    }
    if (array_key_exists('cfg_colophon_repo_url', $LOGBOG_DB_CONFIG)) {
        define('COLOPHON_REPO_URL', $LOGBOG_DB_CONFIG['cfg_colophon_repo_url']);
    }
    if (array_key_exists('cfg_posts_per_page', $LOGBOG_DB_CONFIG)) {
        $ppp = (int)$LOGBOG_DB_CONFIG['cfg_posts_per_page'];
        if ($ppp >= 1 && $ppp <= 100) {
            define('POSTS_PER_PAGE', $ppp);
        }
    }
    if (!empty($LOGBOG_DB_CONFIG['cfg_site_url'])) {
        define('SITE_URL', trim($LOGBOG_DB_CONFIG['cfg_site_url']));
    }
    if (($LOGBOG_DB_CONFIG['cfg_trust_proxy_headers'] ?? '') === '1') {
        define('TRUST_PROXY_HEADERS', true);
    }
} elseif ($hasLocalConfigFile) {
    // Indlæs lokale indstillinger fra fil som udgangspunkt/fallback indtil der gemmes i Indstillinger
    require_once __DIR__ . '/config.local.php';
}

// Indlæs brugerdefinerede tekster fra databasen hvis de findes
if (!empty($LOGBOG_DB_CONFIG['site_texts_json'])) {
    $decodedTexts = json_decode($LOGBOG_DB_CONFIG['site_texts_json'], true);
    if (is_array($decodedTexts)) {
        if (!isset($GLOBALS['SITE_TEXTS']) || !is_array($GLOBALS['SITE_TEXTS'])) {
            $GLOBALS['SITE_TEXTS'] = [];
        }
        $GLOBALS['SITE_TEXTS'] = array_merge($GLOBALS['SITE_TEXTS'], $decodedTexts);
    }
}

// Generelle indstillinger (standardværdier for det offentlige arkiv)
if (!defined('SITE_TITLE')) define('SITE_TITLE', 'FOTOLOGBOG // SYS.LOG');
if (!defined('SITE_SUBTITLE')) define('SITE_SUBTITLE', '');
if (!defined('SITE_AUTHOR')) define('SITE_AUTHOR', 'Fotograf');
if (!defined('SITE_DESCRIPTION')) define('SITE_DESCRIPTION', 'Daglig visuel fotologbog med fotografier, lokationer og korte refleksioner.');

// Valgfri statistik (f.eks. Counter.dev data-id – lad stå tom for ingen tracking)
if (!defined('COUNTER_DEV_ID')) define('COUNTER_DEV_ID', '');

// Link til projektets kildekode i sidens diskrete kolofon (lad stå tom for at skjule)
if (!defined('COLOPHON_REPO_URL')) define('COLOPHON_REPO_URL', 'https://github.com/AdamBindslev/fotologbog');

// Sikkerhedsheaders mod MIME-sniffing og Clickjacking
if (!headers_sent()) {
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=(self)');
}

// URLs (brug fast SITE_URL fra config.local.php hvis defineret – beskytter mod Host Header Injection)
if (defined('SITE_URL') && SITE_URL !== '') {
    $parsedSite = parse_url(rtrim(SITE_URL, '/'));
    $basePath = rtrim($parsedSite['path'] ?? '', '/');
    define('BASE_URL', rtrim(SITE_URL, '/'));
} else {
    $trustProxy = defined('TRUST_PROXY_HEADERS') && TRUST_PROXY_HEADERS === true;
    $isHttps = (
        (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ||
        (isset($_SERVER['SERVER_PORT']) && $_SERVER['SERVER_PORT'] == 443) ||
        ($trustProxy && !empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower($_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https') ||
        ($trustProxy && !empty($_SERVER['HTTP_X_FORWARDED_SSL']) && strtolower($_SERVER['HTTP_X_FORWARDED_SSL']) === 'on')
    );
    $protocol = $isHttps ? "https://" : "http://";
    $rawHost = $_SERVER['HTTP_HOST'] ?? 'localhost';
    // Beskyt mod Host Header Injection – tillad kun gyldige domænetegn og evt. portnummer
    $host = preg_match('/^[a-zA-Z0-9.-]+(?::\d+)?$/', $rawHost) ? $rawHost : 'localhost';
    $scriptDir = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? ''));
    $basePath = rtrim($scriptDir, '/');
    if (substr($basePath, -4) === '/app') {
        $basePath = substr($basePath, 0, -4);
    }
    define('BASE_URL', $protocol . $host . $basePath);
}
// UPLOADS_URL som rod-relativ URL (/uploads) så den aldrig blokeres af Mixed Content på HTTPS
define('UPLOADS_URL', ($basePath ?: '') . '/uploads');

// Sikkerhed & PIN-kode
// Standard PIN-kode "1234" bruges KUN første gang databasen oprettes.
define('DEFAULT_PIN', '1234');

// Fallback nøgle (den primære kryptografiske nøgle genereres med random_bytes(32) og gemmes i SQLite settings)
define('AUTH_SECRET', 'logbog_fallback_secret_' . hash('sha256', __DIR__));

// Antal indlæg pr. side i feedet
if (!defined('POSTS_PER_PAGE')) define('POSTS_PER_PAGE', 10);

// Tekst-oversættelse & tilpasning (overskrives via Indstillinger i /app/ eller $SITE_TEXTS i config.local.php)
require_once __DIR__ . '/includes/texts.php';
