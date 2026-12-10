<?php
/**
 * Kontaktní formulář – odešle zprávu e-mailem.
 *
 * Anti-spam (žádný externí API, zero-install, pure PHP):
 *   1. Honeypot `website` – skryté pole; bot ho vyplní, zprávu zahodíme.
 *   2. Time-trap – klient pošle `loaded_at` timestamp (ms, nastaven JS při
 *      načtení formuláře). Rejectneme, pokud chybí nebo delta < 3 s
 *      (lidé neodesílají instantně; boti scraperu vynechávají JS).
 *   3. Rate-limit – per-IP file counter v sys_get_temp_dir, max 5 zpráv
 *      za 5 minut. Nad limit vrátí 429. Nevyžaduje DB ani APCu.
 *
 * Response: pro `Accept: application/json` (AJAX) JSON s `errors`
 * (per-field) a `message` (obecné). Jinak text/plain pro no-JS fallback,
 * při úspěchu + `Accept: text/html` redirect na /odeslano.
 */

declare(strict_types=1);

// Marker, podle kterého config.php pozná, že je načítán legitimně přes
// `require` z tohoto souboru. Kdyby někdo obešel .htaccess a sáhl na
// config přímo přes URL, die() ho zastaví.
define('REDOME_CONTACT_BOOT', true);

define('IS_PRODUCTION', $_SERVER['SERVER_NAME'] === 'www.redome.cz');

$wantsJson = str_contains((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json');

/**
 * Sjednocená odpověď. Pro AJAX (Accept: application/json) vrací JSON,
 * jinak plain text – zachováme tím no-JS fallback.
 *
 * @param array{ok?: bool, message?: string, errors?: array<string, string>} $payload
 */
function respond(int $status, array $payload): void
{
    global $wantsJson;

    http_response_code($status);

    if ($wantsJson) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        exit;
    }

    header('Content-Type: text/plain; charset=utf-8');
    if (!empty($payload['errors'])) {
        // Pro no-JS klienta slijeme per-field chyby do jedné věty.
        echo 'Zkontrolujte prosím pole: ' . implode(', ', array_keys($payload['errors']));
        exit;
    }
    echo $payload['message'] ?? ($payload['ok'] ?? false ? 'OK' : 'Chyba.');
    exit;
}

// --- Načtení konfigurace ---------------------------------------------------
$config = require __DIR__ . '/config.php';

$mailTo = (string)($config['mail']['to'] ?? 'redome@redome.cz');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(405, ['ok' => false, 'message' => 'Tato adresa přijímá pouze POST.']);
}

// Honeypot – pokud robot vyplnil skryté pole, tváříme se OK,
// ale zprávu zahodíme
if (!empty($_POST['website'] ?? '')) {
    respond(200, ['ok' => true]);
}

$remoteIp = (string)($_SERVER['REMOTE_ADDR'] ?? '');

// --- Rate-limit ------------------------------------------------------------
// Per-IP file counter: max 5 submissions per 5 min window. Soubor v
// sys_get_temp_dir() s JSON obsahem {window_start, count}. Flock proti
// race condition. Fail-open na IO chybě – nechceme rozbít formulář kvůli
// zaplněnému /tmp.
/**
 * @return bool true pokud je request pod limitem
 */
function rateLimitAllow(string $ip, int $maxRequests = 5, int $windowSeconds = 300): bool
{
    if ($ip === '') {
        return true;
    }
    $file = sys_get_temp_dir() . '/redome_rl_' . hash('sha256', $ip) . '.json';
    $fp = @fopen($file, 'c+');
    if ($fp === false) {
        return true;
    }
    try {
        if (!flock($fp, LOCK_EX)) {
            return true;
        }
        $raw = stream_get_contents($fp);
        $data = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
        $windowStart = is_array($data) ? (int)($data['window_start'] ?? 0) : 0;
        $count       = is_array($data) ? (int)($data['count']        ?? 0) : 0;
        $now = time();
        if ($now - $windowStart > $windowSeconds) {
            $windowStart = $now;
            $count = 0;
        }
        $count++;
        $allowed = $count <= $maxRequests;
        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, json_encode(['window_start' => $windowStart, 'count' => $count]));
        return $allowed;
    } finally {
        @flock($fp, LOCK_UN);
        @fclose($fp);
    }
}

if (!rateLimitAllow($remoteIp)) {
    respond(429, [
        'ok' => false,
        'message' => 'Příliš mnoho pokusů. Zkuste to prosím za chvíli znovu.',
    ]);
}

// --- Time-trap -------------------------------------------------------------
// JS při načtení formuláře nastaví hidden `loaded_at` na Date.now(). Pokud
// chybí nebo delta < 3 s, je to pravděpodobně bot, který formulář scrapnul
// a hned POSTnul. Horní hranice 24 h brání replayi staré stránky.
$loadedAtMs = (int)($_POST['loaded_at'] ?? 0);
$deltaSeconds = $loadedAtMs > 0 ? (time() - intdiv($loadedAtMs, 1000)) : -1;
if ($deltaSeconds < 3 || $deltaSeconds > 86400) {
    // Tváříme se jako úspěch, ať bot nedostane signál „zkus jinak".
    respond(200, ['ok' => true]);
}

/**
 * Normalizuje telefonní číslo do kanonického `+CCNNNNNNNNN` tvaru.
 *
 * Akceptuje:
 *   - holé 9místné číslo (CZ lokál) → doplní `+420`
 *   - mezinárodní s `+` nebo `00` prefixem (E.164, 1–3 cifry CC + národní)
 *
 * Stripuje mezery, pomlčky, závorky, tečky, lomítka.
 * Vrací `null` při neplatném vstupu.
 */
function normalizePhone(string $raw): ?string
{
    $clean = preg_replace('/[\s\-\(\)\.\/]/u', '', $raw);
    if ($clean === null || $clean === '') {
        return null;
    }

    // `+` na začátku převedeme na `00`, aby zbývala jen čísla.
    $hadPlus = $clean[0] === '+';
    if ($hadPlus) {
        $clean = '00' . substr($clean, 1);
    }

    // Po normalizaci musí být všechno čísla.
    if (!preg_match('/^\d+$/', $clean)) {
        return null;
    }

    $len = strlen($clean);

    // S `+` prefixem (převedeným na `00`) → vždy mezinárodní formát.
    // E.164 maximum 15 cifer národní + CC → +2 za prefix = 17.
    if ($hadPlus) {
        return ($len >= 10 && $len <= 17) ? '+' . substr($clean, 2) : null;
    }

    // Bez `+` prefixu: 9 cifer = CZ lokál, doplníme +420.
    // (Vyhodnocuje se DŘÍV než test na "00", aby `000 000 000` prošlo
    // jako lokál a ne jako příliš krátké mezinárodní číslo.)
    if ($len === 9) {
        return '+420' . $clean;
    }

    // Bez `+`, ale začíná `00` (zapsaný mezinárodní prefix) → mezinárodní.
    if (substr($clean, 0, 2) === '00' && $len >= 10 && $len <= 17) {
        return '+' . substr($clean, 2);
    }

    return null;
}

// --- Validace polí ---------------------------------------------------------
// Per-field chyby (klíč = `name` atributu v HTML formuláři), aby klient mohl
// chybu zobrazit přímo u příslušného inputu přes `input.setCustomValidity()`.
$name    = trim((string)($_POST['name']    ?? ''));
$email   = trim((string)($_POST['email']   ?? ''));
$phoneIn = trim((string)($_POST['phone']   ?? ''));
$message = trim((string)($_POST['message'] ?? ''));

$phone = $phoneIn !== '' ? normalizePhone($phoneIn) : null;

/** @var array<string, string> $fieldErrors */
$fieldErrors = [];
if ($name === '') {
    $fieldErrors['name'] = 'Zadejte prosím své jméno.';
}
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    $fieldErrors['email'] = 'Zadejte platnou e-mailovou adresu.';
}
if ($phoneIn === '' || $phone === null) {
    $fieldErrors['phone'] = 'Zadejte prosím platné telefonní číslo.';
}
if ($message === '') {
    $fieldErrors['message'] = 'Napište nám prosím krátkou zprávu.';
}

if ($fieldErrors !== []) {
    respond(422, [
        'ok' => false,
        'message' => 'Zkontrolujte prosím pole označená červeně.',
        'errors'  => $fieldErrors,
    ]);
}

// Sanitizace hlaviček – zabráníme injekci CRLF do Subject/From/Reply-To
$strip = static fn(string $s): string => str_replace(["\r", "\n"], ' ', $s);

$subject = '[Redome.cz] Nová zpráva od ' . $strip($name);
$body    = sprintf(
    "Jméno:   %s\nE-mail:  %s\nTelefon: %s\n\nZpráva:\n%s\n",
    $name,
    $email,
    $phone,
    $message
);

$headers = implode("\r\n", [
    'From: Redome.cz <noreply@redome.cz>',
    'Reply-To: ' . $strip($email),
    'Content-Type: text/plain; charset=utf-8',
    'X-Mailer: redome.cz/contact.php',
]);

if (!mail($mailTo, $subject, $body, $headers)) {
    respond(500, [
        'ok' => false,
        'message' => 'Zprávu se nepodařilo odeslat. Zkuste to prosím znovu nebo nám zavolejte.',
    ]);
}

// No-JS fallback: prohlížeč, který přišel přes normální form POST
// (Accept obsahuje text/html), přesměrujeme na potvrzovací stránku.
if (!$wantsJson && str_contains((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'text/html')) {
    header('Location: /odeslano');
    exit;
}

respond(200, ['ok' => true]);
