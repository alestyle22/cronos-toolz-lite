<?php
/**
 * social/ads_lib.php — Publicidad para los informes (Social Studio › Anuncios): Meta Ads y Google Ads.
 *  - Las credenciales viven en Admin › Integraciones ('meta_ads' con el token de un usuario del sistema con ads_read;
 *    'google_ads' con OAuth + developer token). Acá solo se usan por int_http (simulable en las pruebas con INT_HTTP_MOCK).
 *  - Cuentas publicitarias (g7_ads_accounts): se buscan en la API, se activan y se atan a un cliente o una marca.
 *  - Métricas por día (g7_ads_daily): inversión, impresiones, alcance (solo Meta), clics y resultados. Se traen los últimos
 *    días cada vez (Meta y Google corrigen las cifras hasta 3 días después), sin duplicar: (cuenta, día) es la clave.
 *  - ads_report() junta lo del alcance de un informe (cliente, marca o todo) en un período, por moneda y con el período anterior.
 * Doc: toolz/INFORMES.md
 */
require_once dirname(__DIR__) . '/integraciones/lib.php';

const ADS_NETWORKS = ['meta' => ['Meta Ads', 'fa-brands fa-meta', '#0866ff'], 'google' => ['Google Ads', 'fa-brands fa-google', '#4285f4']];
const ADS_GRAPH = 'https://graph.facebook.com/';
const ADS_GOOGLE_API = 'https://googleads.googleapis.com/v18/';
const ADS_GOOGLE_TOKEN = 'https://oauth2.googleapis.com/token';
const ADS_GOOGLE_AUTH = 'https://accounts.google.com/o/oauth2/v2/auth';
const ADS_GOOGLE_SCOPE = 'openid email https://www.googleapis.com/auth/adwords';
/** Acciones de Meta que cuentan como "resultado" (mensajes, leads, compras, registros). */
const ADS_META_RESULTS = ['lead', 'onsite_conversion.lead_grouped', 'purchase', 'omni_purchase', 'onsite_conversion.messaging_conversation_started_7d', 'complete_registration', 'offsite_conversion.fb_pixel_lead'];
const ADS_BACKFILL_DAYS = 3;   // días hacia atrás que se vuelven a pedir en cada sincronización

function ads_install(PDO $db): void {
    if ((string)g7_cfg('ads_schema', '') === '1') return;
    $T = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    $db->exec("CREATE TABLE IF NOT EXISTS g7_ads_accounts (
        id INT AUTO_INCREMENT PRIMARY KEY, network VARCHAR(8) NOT NULL, ext_id VARCHAR(40) NOT NULL, name VARCHAR(160) NOT NULL DEFAULT '',
        currency CHAR(3) NOT NULL DEFAULT 'USD', client_id INT NULL, brand_id INT NULL, active TINYINT(1) NOT NULL DEFAULT 0,
        synced_from DATE NULL, last_sync DATETIME NULL, last_error VARCHAR(300) NOT NULL DEFAULT '', created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL,
        UNIQUE KEY net_ext (network, ext_id), KEY client (client_id), KEY brand (brand_id)
    ) $T");
    $db->exec("CREATE TABLE IF NOT EXISTS g7_ads_daily (
        account_id INT NOT NULL, day DATE NOT NULL, spend DECIMAL(14,2) NOT NULL DEFAULT 0, impressions BIGINT NOT NULL DEFAULT 0, reach BIGINT NULL,
        clicks BIGINT NOT NULL DEFAULT 0, results DECIMAL(14,2) NOT NULL DEFAULT 0, updated_at DATETIME NOT NULL, PRIMARY KEY (account_id, day)
    ) $T");
    g7_cfg_set('ads_schema', '1');
}

function ads_now(): string { return date('Y-m-d H:i:s'); }
function ads_ready(string $net): bool {
    if ($net === 'meta') return int_ready('meta_ads');
    if ($net === 'google') return int_ready('google_ads') && ads_google_conn() !== null;
    return false;
}
function ads_any_ready(): bool { return ads_ready('meta') || ads_ready('google'); }

// ═══════════════════════════════════════════════════════════
// META ADS (Marketing API, token de usuario del sistema)
// ═══════════════════════════════════════════════════════════
function ads_meta_ver(): string { $v = trim((string)(int_cfg('meta_ads')['api_version'] ?? '')); return preg_match('/^v\d{2}\.\d$/', $v) ? $v : 'v24.0'; }
function ads_meta_get(string $path, array $q): array {
    $tok = (string)int_cfg('meta_ads')['access_token']; $q['access_token'] = $tok;
    $r = int_http('GET', ADS_GRAPH . ads_meta_ver() . '/' . ltrim($path, '/') . '?' . http_build_query($q));
    $clean = fn(string $m) => int_scrub($tok !== '' ? str_replace($tok, '***', $m) : $m);   // Meta a veces repite el token en el error
    if ($r['error'] !== '') throw new RuntimeException($clean($r['error']));
    if ($r['status'] !== 200 || !is_array($r['json'])) throw new RuntimeException('Meta respondió: ' . $clean((string)($r['json']['error']['message'] ?? ('HTTP ' . $r['status']))));
    return $r['json'];
}
/** Sigue los links "next" de Meta (con tope, para no quedar en un bucle). */
function ads_meta_pages(array $first, int $max = 20): array {
    $rows = (array)($first['data'] ?? []); $next = (string)($first['paging']['next'] ?? '');
    while ($next !== '' && --$max > 0) {
        if (!str_starts_with($next, ADS_GRAPH)) break;   // solo se sigue a Meta
        $r = int_http('GET', $next);
        if ($r['status'] !== 200 || !is_array($r['json'])) break;
        $rows = array_merge($rows, (array)($r['json']['data'] ?? [])); $next = (string)($r['json']['paging']['next'] ?? '');
    }
    return $rows;
}
function ads_meta_accounts(): array {
    $rows = ads_meta_pages(ads_meta_get('me/adaccounts', ['fields' => 'account_id,name,currency,account_status', 'limit' => 100]));
    return array_map(fn($a) => ['ext_id' => (string)($a['account_id'] ?? preg_replace('/^act_/', '', (string)($a['id'] ?? ''))), 'name' => (string)($a['name'] ?? ''), 'currency' => strtoupper((string)($a['currency'] ?? 'USD'))], $rows);
}
function ads_meta_days(string $ext, string $from, string $to): array {
    $rows = ads_meta_pages(ads_meta_get('act_' . preg_replace('/\D/', '', $ext) . '/insights', ['fields' => 'spend,impressions,reach,clicks,actions', 'level' => 'account',
        'time_increment' => 1, 'time_range' => json_encode(['since' => $from, 'until' => $to]), 'limit' => 100]));
    $out = [];
    foreach ($rows as $r) {
        $d = (string)($r['date_start'] ?? ''); if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) continue;
        $res = 0.0; foreach ((array)($r['actions'] ?? []) as $a) if (in_array($a['action_type'] ?? '', ADS_META_RESULTS, true)) $res += (float)($a['value'] ?? 0);
        $out[$d] = ['spend' => round((float)($r['spend'] ?? 0), 2), 'impressions' => (int)($r['impressions'] ?? 0), 'reach' => isset($r['reach']) ? (int)$r['reach'] : null, 'clicks' => (int)($r['clicks'] ?? 0), 'results' => $res];
    }
    return $out;
}
function ads_meta_test(): array {
    $n = count(ads_meta_accounts());
    return [true, $n ? "Conectado: el token ve $n cuenta" . ($n === 1 ? '' : 's') . ' publicitaria' . ($n === 1 ? '' : 's') . '.' : 'Conectado, pero el token no ve ninguna cuenta publicitaria. Asignale las cuentas al usuario del sistema en el Business Manager.'];
}

// ═══════════════════════════════════════════════════════════
// GOOGLE ADS (OAuth del administrador + developer token)
// ═══════════════════════════════════════════════════════════
function ads_google_redirect(): string { return int_site_url() . '/toolz/integraciones/google_ads_oauth.php'; }
function ads_google_conn(): ?array { $c = int_cfg('google_ads')['conn'] ?? null; return is_array($c) && !empty($c['refresh_token']) ? $c : null; }
function ads_google_conn_set(?array $c): void { int_store_update(function ($d) use ($c) { if ($c === null) unset($d['google_ads']['conn']); else $d['google_ads']['conn'] = $c; return $d; }); }
function ads_google_auth_url(int $uid, ?string &$nonceOut = null): string {
    $c = int_cfg('google_ads');
    $nonce = bin2hex(random_bytes(8)); $nonceOut = $nonce; $exp = time() + 900; $data = "$uid.$exp.$nonce";
    return ADS_GOOGLE_AUTH . '?' . http_build_query(['client_id' => $c['client_id'], 'redirect_uri' => ads_google_redirect(), 'response_type' => 'code', 'scope' => ADS_GOOGLE_SCOPE,
        'access_type' => 'offline', 'prompt' => 'consent', 'state' => $data . '.' . int_sign('gads|' . $data)]);
}
/** Valida el state firmado (una sola vez, 15 minutos). Devuelve la persona o 0. */
function ads_google_state_uid(string $state): int {
    $p = explode('.', $state); if (count($p) !== 4) return 0;
    [$uid, $exp, $nonce, $sig] = $p;
    if (!ctype_digit($uid) || !ctype_digit($exp) || (int)$exp < time() || !hash_equals(int_sign("gads|$uid.$exp.$nonce"), $sig)) return 0;
    if (isset(((array)(int_cfg('google_ads')['used_states'] ?? []))[$nonce])) return 0;
    int_store_update(function ($d) use ($nonce) {
        $u = array_filter((array)($d['google_ads']['used_states'] ?? []), fn($t) => $t > time() - 3600);
        $u[$nonce] = time(); $d['google_ads']['used_states'] = $u; return $d;
    });
    return (int)$uid;
}
function ads_google_err(array $r): string {
    $j = $r['json'] ?? []; if (isset($j[0]) && is_array($j[0])) $j = $j[0];
    $m = (string)($j['error']['details'][0]['errors'][0]['message'] ?? $j['error']['message'] ?? $j['error_description'] ?? $j['error'] ?? '');
    return int_scrub($m !== '' && !is_array($m) ? $m : ($r['error'] ?: 'HTTP ' . $r['status']));
}
function ads_google_exchange(int $uid, string $code): array {
    $c = int_cfg('google_ads');
    $r = int_http('POST', ADS_GOOGLE_TOKEN, ['Content-Type: application/x-www-form-urlencoded'], http_build_query(['code' => $code, 'client_id' => $c['client_id'], 'client_secret' => $c['client_secret'],
        'redirect_uri' => ads_google_redirect(), 'grant_type' => 'authorization_code']));
    $j = $r['json'] ?? [];
    if ($r['status'] !== 200 || empty($j['access_token'])) { $m = ads_google_err($r); int_log('google_ads', 'connect', false, $m); throw new RuntimeException('Google no aceptó la conexión: ' . $m); }
    if (empty($j['refresh_token'])) { int_log('google_ads', 'connect', false, 'Google no mandó el refresh token'); throw new RuntimeException('Google no dio permiso permanente. Quitá el acceso de la app en tu cuenta de Google y volvé a conectar.'); }
    $email = '';
    if (!empty($j['id_token']) && count($parts = explode('.', $j['id_token'])) === 3) { $pl = json_decode((string)base64_decode(strtr($parts[1], '-_', '+/')), true); $email = (string)($pl['email'] ?? ''); }
    $conn = ['refresh_token' => $j['refresh_token'], 'access_token' => $j['access_token'], 'expires_at' => time() + (int)($j['expires_in'] ?? 3600) - 60, 'email' => $email, 'by' => $uid, 'connected_at' => ads_now()];
    ads_google_conn_set($conn);
    int_log('google_ads', 'connect', true, 'Conectada ' . ($email ?: 'la cuenta de Google'));
    return $conn;
}
function ads_google_token(): string {
    $conn = ads_google_conn(); if (!$conn) throw new RuntimeException('Falta conectar la cuenta de Google en Admin › Integraciones › Google Ads.');
    if (!empty($conn['access_token']) && (int)($conn['expires_at'] ?? 0) > time()) return (string)$conn['access_token'];
    $c = int_cfg('google_ads');
    $r = int_http('POST', ADS_GOOGLE_TOKEN, ['Content-Type: application/x-www-form-urlencoded'], http_build_query(['client_id' => $c['client_id'], 'client_secret' => $c['client_secret'],
        'refresh_token' => $conn['refresh_token'], 'grant_type' => 'refresh_token']));
    if ($r['status'] !== 200 || empty($r['json']['access_token'])) throw new RuntimeException('Google no renovó el acceso: ' . ads_google_err($r) . '. Volvé a conectar la cuenta.');
    $conn['access_token'] = (string)$r['json']['access_token']; $conn['expires_at'] = time() + (int)($r['json']['expires_in'] ?? 3600) - 60;
    ads_google_conn_set($conn);
    return $conn['access_token'];
}
function ads_google_headers(): array {
    $c = int_cfg('google_ads');
    $h = ['Authorization: Bearer ' . ads_google_token(), 'developer-token: ' . $c['developer_token'], 'Content-Type: application/json'];
    $mcc = preg_replace('/\D/', '', (string)$c['login_customer_id']); if ($mcc !== '') $h[] = 'login-customer-id: ' . $mcc;
    return $h;
}
/** Consulta GAQL (searchStream): devuelve todas las filas. */
function ads_google_query(string $cid, string $gaql): array {
    $r = int_http('POST', ADS_GOOGLE_API . 'customers/' . preg_replace('/\D/', '', $cid) . '/googleAds:searchStream', ads_google_headers(), json_encode(['query' => $gaql]));
    if ($r['error'] !== '') throw new RuntimeException($r['error']);
    if ($r['status'] !== 200 || !is_array($r['json'])) throw new RuntimeException('Google Ads respondió: ' . ads_google_err($r));
    $rows = []; foreach ($r['json'] as $batch) foreach ((array)($batch['results'] ?? []) as $row) $rows[] = $row;
    return $rows;
}
function ads_google_accounts(): array {
    $r = int_http('GET', ADS_GOOGLE_API . 'customers:listAccessibleCustomers', ads_google_headers());
    if ($r['status'] !== 200 || !is_array($r['json'])) throw new RuntimeException('Google Ads respondió: ' . ads_google_err($r));
    $out = [];
    foreach (array_slice((array)($r['json']['resourceNames'] ?? []), 0, 50) as $rn) {
        $cid = preg_replace('/\D/', '', (string)$rn); if ($cid === '') continue;
        $name = ''; $cur = 'USD'; $manager = false;
        try {
            $row = ads_google_query($cid, 'SELECT customer.descriptive_name, customer.currency_code, customer.manager FROM customer LIMIT 1')[0] ?? [];
            $name = (string)($row['customer']['descriptiveName'] ?? ''); $cur = strtoupper((string)($row['customer']['currencyCode'] ?? 'USD')); $manager = !empty($row['customer']['manager']);
        } catch (RuntimeException $e) { /* sin permiso para leerla: queda con el número */ }
        if ($manager) continue;   // las cuentas de administrador (MCC) no tienen métricas propias
        $out[] = ['ext_id' => $cid, 'name' => $name !== '' ? $name : 'Cuenta ' . $cid, 'currency' => $cur];
    }
    return $out;
}
function ads_google_days(string $ext, string $from, string $to): array {
    $rows = ads_google_query($ext, "SELECT segments.date, metrics.cost_micros, metrics.impressions, metrics.clicks, metrics.conversions FROM customer WHERE segments.date BETWEEN '$from' AND '$to'");
    $out = [];
    foreach ($rows as $r) {
        $d = (string)($r['segments']['date'] ?? ''); if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) continue;
        $m = (array)($r['metrics'] ?? []);
        $out[$d] = ['spend' => round((float)($m['costMicros'] ?? 0) / 1e6, 2), 'impressions' => (int)($m['impressions'] ?? 0), 'reach' => null, 'clicks' => (int)($m['clicks'] ?? 0), 'results' => (float)($m['conversions'] ?? 0)];
    }
    return $out;
}
function ads_google_test(): array {
    if (!ads_google_conn()) return [false, 'Datos guardados. Falta tocar "Conectar con Google" con la cuenta que administra los anuncios.'];
    $n = count(ads_google_accounts());
    return [true, $n ? "Conectado: ve $n cuenta" . ($n === 1 ? '' : 's') . ' de anuncios.' : 'Conectado, pero esa cuenta de Google no administra ninguna cuenta de anuncios.'];
}

// ═══════════════════════════════════════════════════════════
// CUENTAS
// ═══════════════════════════════════════════════════════════
/** Busca las cuentas en las redes conectadas y suma las nuevas (apagadas, hasta que alguien las active). */
function ads_discover(PDO $db): array {
    ads_install($db); $new = 0; $errors = [];
    foreach (['meta', 'google'] as $net) {
        if (!ads_ready($net)) continue;
        try { $list = $net === 'meta' ? ads_meta_accounts() : ads_google_accounts(); }
        catch (RuntimeException $e) { $errors[$net] = $e->getMessage(); continue; }
        $ins = $db->prepare('INSERT INTO g7_ads_accounts (network, ext_id, name, currency, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE name = VALUES(name), currency = VALUES(currency), updated_at = VALUES(updated_at)');
        foreach ($list as $a) {
            if ($a['ext_id'] === '') continue;
            $ins->execute([$net, mb_substr($a['ext_id'], 0, 40), mb_substr($a['name'], 0, 160), preg_match('/^[A-Z]{3}$/', $a['currency']) ? $a['currency'] : 'USD', ads_now(), ads_now()]);
            if ($ins->rowCount() === 1) $new++;
        }
    }
    return ['new' => $new, 'errors' => $errors];
}
function ads_accounts(PDO $db, ?array $brands = null): array {
    ads_install($db);
    $rows = $db->query('SELECT a.*, c.name AS client_name FROM g7_ads_accounts a LEFT JOIN g7_clients c ON c.id = a.client_id ORDER BY a.active DESC, a.network, a.name')->fetchAll(PDO::FETCH_ASSOC);
    $bn = function_exists('g7_brands') ? g7_brands(true) : [];
    $out = [];
    foreach ($rows as $r) {
        if ($brands !== null && $r['brand_id'] && !in_array((int)$r['brand_id'], $brands, true)) continue;   // de una marca que no ve
        $out[] = ['id' => (int)$r['id'], 'network' => $r['network'], 'network_name' => ADS_NETWORKS[$r['network']][0] ?? $r['network'], 'ext_id' => $r['ext_id'], 'name' => $r['name'], 'currency' => $r['currency'],
            'client_id' => $r['client_id'] ? (int)$r['client_id'] : null, 'client_name' => (string)($r['client_name'] ?? ''), 'brand_id' => $r['brand_id'] ? (int)$r['brand_id'] : null,
            'brand_name' => $r['brand_id'] ? (string)($bn[(int)$r['brand_id']]['name'] ?? '') : '', 'active' => (bool)$r['active'], 'last_sync' => $r['last_sync'], 'last_error' => $r['last_error']];
    }
    return $out;
}
function ads_account(PDO $db, int $id): array {
    ads_install($db);
    $q = $db->prepare('SELECT * FROM g7_ads_accounts WHERE id = ?'); $q->execute([$id]);
    $r = $q->fetch(PDO::FETCH_ASSOC); if (!$r) throw new RuntimeException('Esa cuenta publicitaria no existe.');
    return $r;
}
/** Activa o apaga, y la ata a un cliente y/o una marca. */
function ads_account_update(PDO $db, int $id, array $in, ?array $brands = null): void {
    $a = ads_account($db, $id);
    if ($brands !== null && $a['brand_id'] && !in_array((int)$a['brand_id'], $brands, true)) throw new RuntimeException('Esa cuenta es de una marca que no ves.');
    $cid = array_key_exists('client_id', $in) ? ((int)$in['client_id'] ?: null) : ($a['client_id'] ? (int)$a['client_id'] : null);
    $bid = array_key_exists('brand_id', $in) ? ((int)$in['brand_id'] ?: null) : ($a['brand_id'] ? (int)$a['brand_id'] : null);
    if ($cid) { $q = $db->prepare('SELECT 1 FROM g7_clients WHERE id = ?'); $q->execute([$cid]); if (!$q->fetchColumn()) throw new RuntimeException('Ese cliente no existe.'); }
    if ($bid) {
        if (function_exists('g7_brands') && !isset(g7_brands(true)[$bid])) throw new RuntimeException('Esa marca no existe.');
        if ($brands !== null && !in_array($bid, $brands, true)) throw new RuntimeException('No tenés acceso a esa marca.');
    }
    $active = array_key_exists('active', $in) ? (int)!empty($in['active']) : (int)$a['active'];
    $db->prepare('UPDATE g7_ads_accounts SET client_id = ?, brand_id = ?, active = ?, updated_at = ? WHERE id = ?')->execute([$cid, $bid, $active, ads_now(), $id]);
    if (function_exists('g7_audit')) g7_audit('social.ads_account', '#' . $id, ['active' => $active, 'client' => $cid, 'brand' => $bid]);
}

// ═══════════════════════════════════════════════════════════
// SINCRONIZACIÓN
// ═══════════════════════════════════════════════════════════
/** Trae los días de una cuenta (por defecto: desde la última sincronización menos unos días, o los últimos 90 la primera vez). */
function ads_sync_account(PDO $db, array $a, ?string $from = null, ?string $to = null): int {
    $to = $to ?: date('Y-m-d');
    if (!$from) $from = $a['last_sync'] ? date('Y-m-d', strtotime(substr((string)$a['last_sync'], 0, 10) . ' -' . ADS_BACKFILL_DAYS . ' days')) : date('Y-m-d', strtotime('-90 days'));
    if ($from > $to) [$from, $to] = [$to, $from];
    if (!ads_ready($a['network'])) throw new RuntimeException((ADS_NETWORKS[$a['network']][0] ?? $a['network']) . ' no está configurado en Admin › Integraciones.');
    try {
        $days = $a['network'] === 'meta' ? ads_meta_days($a['ext_id'], $from, $to) : ads_google_days($a['ext_id'], $from, $to);
    } catch (RuntimeException $e) {
        $db->prepare('UPDATE g7_ads_accounts SET last_error = ?, updated_at = ? WHERE id = ?')->execute([mb_substr($e->getMessage(), 0, 300), ads_now(), (int)$a['id']]);
        throw $e;
    }
    $db->beginTransaction();
    try {
        // Lo que la red ya no devuelve en el rango (días sin gasto) queda en cero: se borra el rango y se vuelve a escribir
        $db->prepare('DELETE FROM g7_ads_daily WHERE account_id = ? AND day BETWEEN ? AND ?')->execute([(int)$a['id'], $from, $to]);
        $ins = $db->prepare('INSERT INTO g7_ads_daily (account_id, day, spend, impressions, reach, clicks, results, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
        foreach ($days as $d => $m) if ($d >= $from && $d <= $to) $ins->execute([(int)$a['id'], $d, $m['spend'], $m['impressions'], $m['reach'], $m['clicks'], $m['results'], ads_now()]);
        $sf = $a['synced_from'] && $a['synced_from'] < $from ? $a['synced_from'] : $from;
        $db->prepare("UPDATE g7_ads_accounts SET last_sync = ?, synced_from = ?, last_error = '', updated_at = ? WHERE id = ?")->execute([ads_now(), $sf, ads_now(), (int)$a['id']]);
        $db->commit();
    } catch (Throwable $e) { $db->rollBack(); throw $e; }
    return count($days);
}
/** Todas las activas (cron, una vez por día, y el botón "Sincronizar ahora"). */
function ads_sync_all(PDO $db, bool $auto = false): array {
    ads_install($db); $ok = 0; $err = 0; $by = [];
    foreach ($db->query('SELECT * FROM g7_ads_accounts WHERE active = 1')->fetchAll(PDO::FETCH_ASSOC) as $a) {
        if (!ads_ready($a['network'])) continue;
        $intId = $a['network'] === 'meta' ? 'meta_ads' : 'google_ads';
        if ($auto && empty(int_cfg($intId)['auto'])) continue;   // "Actualizar solas una vez por día" apagado: solo a mano
        $by[$intId] ??= [0, 0];
        try { ads_sync_account($db, $a); $ok++; $by[$intId][0]++; } catch (Throwable $e) { $err++; $by[$intId][1]++; }
    }
    foreach ($by as $intId => [$o, $e]) int_log($intId, 'sync', $e === 0, "$o cuenta" . ($o === 1 ? '' : 's') . ' sincronizada' . ($o === 1 ? '' : 's') . ($e ? ", $e con error" : ''));
    return ['ok' => $ok, 'errors' => $err];
}
/** Para el cron de Social Studio: una vez por día, de madrugada. */
function ads_cron(PDO $db): int {
    if (!ads_any_ready()) return 0;
    if (date('Y-m-d') === (string)g7_cfg('ads_sync_day', '') || (int)date('G') < 5) return 0;
    g7_cfg_set('ads_sync_day', date('Y-m-d'));
    return ads_sync_all($db, true)['ok'];
}
/** Si un informe se arma sin datos frescos, sincroniza antes las cuentas de su alcance (como mucho cada hora). */
function ads_refresh_scope(PDO $db, string $scope, int $sid): void {
    foreach (ads_scope_accounts($db, $scope, $sid) as $a) {
        if ($a['last_sync'] && strtotime((string)$a['last_sync']) > time() - 3600) continue;
        try { if (ads_ready($a['network'])) ads_sync_account($db, $a); } catch (Throwable $e) { /* el informe sale con lo que hay; el error queda en la cuenta */ }
    }
}

// ═══════════════════════════════════════════════════════════
// INFORME
// ═══════════════════════════════════════════════════════════
function ads_scope_accounts(PDO $db, string $scope, int $sid): array {
    ads_install($db);
    if ($scope === 'client' && $sid) { $q = $db->prepare('SELECT * FROM g7_ads_accounts WHERE active = 1 AND client_id = ?'); $q->execute([$sid]); }
    elseif ($scope === 'brand' && $sid) { $q = $db->prepare('SELECT * FROM g7_ads_accounts WHERE active = 1 AND brand_id = ?'); $q->execute([$sid]); }
    else $q = $db->query('SELECT * FROM g7_ads_accounts WHERE active = 1');
    return $q->fetchAll(PDO::FETCH_ASSOC);
}
/** Derivadas: CTR %, CPC, costo por resultado, CPM. */
function ads_ratios(array $t): array {
    $t['ctr'] = $t['impressions'] > 0 ? round($t['clicks'] / $t['impressions'] * 100, 2) : null;
    $t['cpc'] = $t['clicks'] > 0 ? round($t['spend'] / $t['clicks'], 2) : null;
    $t['cpr'] = $t['results'] > 0 ? round($t['spend'] / $t['results'], 2) : null;
    $t['cpm'] = $t['impressions'] > 0 ? round($t['spend'] / $t['impressions'] * 1000, 2) : null;
    return $t;
}
function ads_delta($cur, $prev): ?float { return $prev === null || $cur === null || (float)$prev == 0.0 ? null : round(((float)$cur - (float)$prev) / (float)$prev * 100, 1); }
/**
 * Publicidad de un alcance en un período: por cuenta y totales por moneda (no se suman monedas distintas), con el período
 * de comparación ('prev', 'year' o 'none'). Vacío (accounts = []) si no hay cuentas activas.
 */
function ads_report(PDO $db, string $scope, int $sid, string $from, string $to, string $compare = 'prev'): array {
    $accs = ads_scope_accounts($db, $scope, $sid);
    $out = ['accounts' => [], 'currencies' => [], 'from' => $from, 'to' => $to, 'last_sync' => null, 'networks' => []];
    if (!$accs) return $out;
    $days = (int)round((strtotime($to) - strtotime($from)) / 86400) + 1;
    [$pf, $pt] = $compare === 'year' ? [date('Y-m-d', strtotime("$from -1 year")), date('Y-m-d', strtotime("$to -1 year"))]
        : ($compare === 'none' ? [null, null] : [date('Y-m-d', strtotime("$from -$days days")), date('Y-m-d', strtotime("$from -1 day"))]);
    $sum = $db->prepare('SELECT COALESCE(SUM(spend),0) spend, COALESCE(SUM(impressions),0) impressions, SUM(reach) reach, COALESCE(SUM(clicks),0) clicks, COALESCE(SUM(results),0) results, COUNT(*) n FROM g7_ads_daily WHERE account_id = ? AND day BETWEEN ? AND ?');
    $get = function (int $id, ?string $f, ?string $t) use ($sum) {
        if (!$f) return null;
        $sum->execute([$id, $f, $t]); $r = $sum->fetch(PDO::FETCH_ASSOC);
        return (int)$r['n'] ? ['spend' => round((float)$r['spend'], 2), 'impressions' => (int)$r['impressions'], 'reach' => $r['reach'] === null ? null : (int)$r['reach'], 'clicks' => (int)$r['clicks'], 'results' => round((float)$r['results'], 2)] : null;
    };
    $zero = ['spend' => 0.0, 'impressions' => 0, 'reach' => null, 'clicks' => 0, 'results' => 0.0];
    $tot = []; $ptot = [];
    foreach ($accs as $a) {
        $cur = $get((int)$a['id'], $from, $to); $prev = $get((int)$a['id'], $pf, $pt);
        if ($a['last_sync'] && (!$out['last_sync'] || $a['last_sync'] > $out['last_sync'])) $out['last_sync'] = $a['last_sync'];
        $c = ads_ratios($cur ?? $zero);
        $out['accounts'][] = ['network' => $a['network'], 'name' => $a['name'], 'currency' => $a['currency']] + $c + ['delta_spend' => $prev ? ads_delta($c['spend'], $prev['spend']) : null, 'delta_results' => $prev ? ads_delta($c['results'], $prev['results']) : null];
        $out['networks'][$a['network']] = true;
        $k = $a['currency']; $tot[$k] ??= $zero; $tot[$k]['reach'] ??= null;
        foreach (['spend', 'impressions', 'clicks', 'results'] as $f) $tot[$k][$f] += $c[$f];
        if ($c['reach'] !== null) $tot[$k]['reach'] = (int)$tot[$k]['reach'] + $c['reach'];   // alcance sumado entre cuentas: aproximado (la gente se repite)
        if ($prev) { $ptot[$k] ??= $zero; foreach (['spend', 'impressions', 'clicks', 'results'] as $f) $ptot[$k][$f] += $prev[$f]; }
    }
    foreach ($tot as $k => $t) {
        $t = ads_ratios($t); $p = isset($ptot[$k]) ? ads_ratios($ptot[$k]) : null;
        $t['spend'] = round($t['spend'], 2); $t['results'] = round($t['results'], 2);
        $t['delta'] = []; foreach (['spend', 'impressions', 'clicks', 'results', 'ctr', 'cpc', 'cpr'] as $f) $t['delta'][$f] = $p ? ads_delta($t[$f], $p[$f]) : null;
        $t['prev'] = $p ? ['spend' => round($p['spend'], 2), 'results' => round($p['results'], 2)] : null;
        $out['currencies'][$k] = $t;
    }
    $out['networks'] = array_keys($out['networks']);
    usort($out['accounts'], fn($x, $y) => $y['spend'] <=> $x['spend']);
    $out['daily'] = ads_daily($db, $accs, $out['currencies'], $from, $to);
    return $out;
}
/** Inversión por día en la moneda con más gasto (para el gráfico del informe; con más de una moneda no se mezclan). */
function ads_daily(PDO $db, array $accs, array $currencies, string $from, string $to): ?array {
    if (!$currencies || (strtotime($to) - strtotime($from)) / 86400 > 400) return null;
    uasort($currencies, fn($a, $b) => $b['spend'] <=> $a['spend']); $cur = array_key_first($currencies);
    if ($currencies[$cur]['spend'] <= 0) return null;
    $ids = array_map(fn($a) => (int)$a['id'], array_filter($accs, fn($a) => $a['currency'] === $cur));
    $q = $db->prepare('SELECT day, SUM(spend) s, SUM(results) r FROM g7_ads_daily WHERE account_id IN (' . implode(',', $ids) . ') AND day BETWEEN ? AND ? GROUP BY day');
    $q->execute([$from, $to]); $by = []; foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $by[$r['day']] = [(float)$r['s'], (float)$r['r']];
    $labels = []; $spend = []; $res = [];
    for ($d = strtotime($from); $d <= strtotime($to); $d += 86400) { $k = date('Y-m-d', $d); $labels[] = $k; $spend[] = round($by[$k][0] ?? 0, 2); $res[] = $by[$k][1] ?? 0; }
    return ['currency' => $cur, 'labels' => $labels, 'spend' => $spend, 'results' => $res];
}
/** Líneas para el resumen automático del informe (solo lo que dicen los datos). */
function ads_summary_lines(array $ads): array {
    $L = []; $nf = fn($v, $d = 0) => number_format((float)$v, $d, ',', '.');
    foreach ($ads['currencies'] ?? [] as $cur => $t) {
        if ($t['spend'] <= 0 && $t['impressions'] <= 0) continue;
        $L[] = 'Publicidad: se invirtieron ' . $cur . ' ' . $nf($t['spend'], 2) . ($t['delta']['spend'] !== null ? ' (' . ($t['delta']['spend'] >= 0 ? '+' : '') . str_replace('.', ',', (string)$t['delta']['spend']) . '%)' : '')
            . ', con ' . $nf($t['impressions']) . ' impresiones y ' . $nf($t['clicks']) . ' clics' . ($t['ctr'] !== null ? ' (CTR ' . str_replace('.', ',', (string)$t['ctr']) . '%)' : '') . '.';
        if ($t['results'] > 0) $L[] = 'Los anuncios dieron ' . $nf($t['results'], $t['results'] == floor($t['results']) ? 0 : 1) . ' resultados, a ' . $cur . ' ' . $nf($t['cpr'], 2) . ' cada uno.';
    }
    return $L;
}
/** Resumen corto para el portal: últimos N días del cliente, por moneda. */
function ads_client_kpis(PDO $db, int $clientId, int $days = 30): array {
    return ads_report($db, 'client', $clientId, date('Y-m-d', strtotime('-' . ($days - 1) . ' days')), date('Y-m-d'), 'prev');
}
