<?php
/**
 * Kontaktní formulář – odešle zprávu e-mailem.
 *
 * Anti-spam (žádný externí API, zero-install, pure PHP):
 *   1. Honeypot `website` – skryté pole; bot ho vyplní, zprávu zahodíme.
 *   2. Rate-limit – per-IP file counter v ./var/, max 5 zpráv za 60 s.
 *   3. Time-trap – klient pošle `loaded_at` timestamp (ms, nastaven JS při
 *      načtení formuláře). Rejectneme, pokud chybí nebo delta < 3 s.
 *   4. Sin bin – překročení rate-limitu NEBO chybějící/nevalidní loaded_at
 *      uloží IP do karantény na 1 hodinu. Všechny další pokusy vrátí
 *      silent 200 OK (bez odeslání mailu), aby bot nedostal signál.
 *
 * Perzistence: JSON soubor per IP (hash) v `./var/rl/<sha256ip>.json`.
 * Adresář `var/` je versionovaný (nese si .htaccess `Require all denied`),
 * `var/rl/` si vytvoří contact.php při prvním běhu. Při atomic FTPS swapu
 * se obsah `rl/` přenese z aktuální live do nové verze (cli/deploy.sh),
 * takže sin-bin stav přežije deploy. Flock proti race condition. Fail-open
 * na IO chybě – nechceme rozbít formulář kvůli chybě filesystému.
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

// --- CSRF ochrana přes Origin/Referer --------------------------------------
// Útočník může z cizí stránky submitnout formulář <form action="https://www.
// redome.cz/api/contact.php">. Request přijde z IP návštěvníka a bez této
// kontroly by mu rate-limit karanténa zablokovala skutečná odeslání z té IP
// na hodinu.
//
// Validujeme celý origin (scheme + host + port), aby network attacker na HTTP
// vrstvě nemohl obejít HTTPS redirect. Na produkci (www.redome.cz) uznáme jen
// https://, na stage/dev povolíme i HTTP dev hosty, které dev stack reálně
// používá (localhost, 127.0.0.1, host.docker.internal).
$allowedOrigins = [
    'https://www.redome.cz',
    'https://nahled.redome.cz',
    'https://redome.cz',
];
if (!IS_PRODUCTION) {
    $allowedOrigins = array_merge($allowedOrigins, [
        'http://localhost:4321',
        'http://127.0.0.1:4321',
        'http://host.docker.internal:4321',
    ]);
}

/**
 * Normalizuje URL na `scheme://host[:port]`. Prázdný vstup = ''.
 * Prázdná odpověď znamená neparseovatelný URL.
 */
$originOf = static function (string $url): string {
    if ($url === '') {
        return '';
    }
    $parts = parse_url($url);
    if (!$parts || empty($parts['scheme']) || empty($parts['host'])) {
        return '';
    }
    $port = isset($parts['port']) ? ':' . $parts['port'] : '';
    return $parts['scheme'] . '://' . $parts['host'] . $port;
};

$origin      = (string)($_SERVER['HTTP_ORIGIN']  ?? '');
$referer     = (string)($_SERVER['HTTP_REFERER'] ?? '');
$originNorm  = $originOf($origin);
$refererNorm = $originOf($referer);

if (
    ($origin !== ''  && !in_array($originNorm,  $allowedOrigins, true)) ||
    ($referer !== '' && !in_array($refererNorm, $allowedOrigins, true)) ||
    ($origin === ''  && $referer === '')
) {
    // Tiché 200, jako honeypot – útočník nedostane signál o rate-limit.
    respond(200, ['ok' => true]);
}

// Honeypot – pokud robot vyplnil skryté pole, tváříme se OK,
// ale zprávu zahodíme
if (!empty($_POST['website'] ?? '')) {
    respond(200, ['ok' => true]);
}

$remoteIp = (string)($_SERVER['REMOTE_ADDR'] ?? '');

// --- Rate-limit + sin bin --------------------------------------------------
// Konfigurace: 5 zpráv za 60 s v sliding window. Překročení = IP jde do
// sin bin na 1 hodinu. Tam všechny pokusy vrací silent 200.
const RL_WINDOW_SECONDS   = 60;
const RL_MAX_REQUESTS     = 5;
const RL_SIN_BIN_SECONDS  = 3600;
const RL_LOADED_AT_MIN_S  = 3;
const RL_LOADED_AT_MAX_S  = 86400;

/**
 * Atomicky přečte + updatuje per-IP state. Všechny cesty držíme pod jedním
 * lockem, aby dva paralelní requesty nemohly oba projet 5. slot.
 *
 * @param string $ip        REMOTE_ADDR, prázdný = nemůžeme rate-limitovat.
 * @param bool   $tripSinBin true vynutí přechod do sin binu (volá se po
 *                          time-trap failure – chceme, aby další pokus
 *                          ze stejné IP byl tiše zahozen).
 * @return string  '' = pusť dál, 'blocked' = v sin bin, 'over' = právě
 *                 překročil limit (= teď v sin bin), 'tripped' = time-trap
 *                 trip (= teď v sin bin). Pro všechny tři „blocking" stavy
 *                 volající má odpovědět silent 200.
 */
function rateLimitTick(string $ip, bool $tripSinBin = false): string
{
    if ($ip === '') {
        return '';
    }

    // `var/` je versionovaný (nese `.htaccess` + `.gitignore`), vzniká
    // při deployi. `var/rl/` je runtime podadresář – vytvoříme ho při
    // prvním běhu. Apache `.htaccess` z var/ pokrývá i rl/ díky inheritance.
    $dir = __DIR__ . '/var/rl';
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }

    $file = $dir . '/' . hash('sha256', $ip) . '.json';
    $fp = @fopen($file, 'c+');
    if ($fp === false) {
        return '';
    }

    try {
        if (!flock($fp, LOCK_EX)) {
            return '';
        }
        $raw  = stream_get_contents($fp);
        $data = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
        $data = is_array($data) ? $data : [];

        $now          = time();
        $windowStart  = (int)($data['window_start']  ?? 0);
        $count        = (int)($data['count']         ?? 0);
        $blockedUntil = (int)($data['blocked_until'] ?? 0);

        // 1) Už sedí v sin binu → silent block, bez inkrementu.
        if ($blockedUntil > $now) {
            return 'blocked';
        }

        // 2) Vynucený přechod do sin binu (time-trap failure).
        if ($tripSinBin) {
            $blockedUntil = $now + RL_SIN_BIN_SECONDS;
            $ret = 'tripped';
        } else {
            // 3) Normální tick v sliding window.
            if ($now - $windowStart > RL_WINDOW_SECONDS) {
                $windowStart = $now;
                $count = 0;
            }
            $count++;
            if ($count > RL_MAX_REQUESTS) {
                $blockedUntil = $now + RL_SIN_BIN_SECONDS;
                $ret = 'over';
            } else {
                $ret = '';
            }
        }

        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, (string)json_encode([
            'window_start'  => $windowStart,
            'count'         => $count,
            'blocked_until' => $blockedUntil,
        ]));
        return $ret;
    } finally {
        @flock($fp, LOCK_UN);
        @fclose($fp);
    }
}

$rlState = rateLimitTick($remoteIp);
if ($rlState !== '') {
    // 'blocked' = už v sin bin; 'over' = právě překročen limit.
    // Oběma odpovídáme tiše, ať bot nedostane „zkus jinak" signál.
    respond(200, ['ok' => true]);
}

// --- Time-trap -------------------------------------------------------------
// JS při načtení formuláře nastaví hidden `loaded_at` na Date.now(). Pokud
// chybí, je příliš rychlý nebo starý než 24 h, strčíme IP do sin binu –
// legitimní browser by měl vždy odeslat časový razítko v platném rozmezí.
$loadedAtMs   = (int)($_POST['loaded_at'] ?? 0);
$deltaSeconds = $loadedAtMs > 0 ? (time() - intdiv($loadedAtMs, 1000)) : -1;
if ($deltaSeconds < RL_LOADED_AT_MIN_S || $deltaSeconds > RL_LOADED_AT_MAX_S) {
    rateLimitTick($remoteIp, true);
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

// Allowlist služeb – zdroj pravdy pro subject i tělo mailu. Frontend
// (ContactForm.astro) posílá slug přes hidden input `service` podle
// stránky, na které formulář sedí. Neznámá / chybějící hodnota = kontakt.
// Trvání zrcadlo frontmatteru v src/content/services/*.md.
$services = [
    'kontakt'          => ['label' => 'Kontakt',          'duration' => null],
    'reiki'            => ['label' => 'Reiki',            'duration' => '60–90 minut'],
    'dornova-metoda'   => ['label' => 'Dornova metoda',   'duration' => '60 minut'],
    'breussova-masaz'  => ['label' => 'Breussova masáž',  'duration' => '30–45 minut'],
];
$serviceKey = (string)($_POST['service'] ?? 'kontakt');
if (!isset($services[$serviceKey])) {
    $serviceKey = 'kontakt';
}
$serviceLabel    = $services[$serviceKey]['label'];
$serviceDuration = $services[$serviceKey]['duration'];

// RFC 2047 encoding pro Subject s diakritikou. Bez toho by se Subject
// buď zobrazil poškozeně v klientech, které UTF-8 na Subject bez MIME
// hintu neakceptují, nebo by SpamAssassin hodnotil negativně.
$subject = mb_encode_mimeheader(
    $serviceLabel . ': ' . $strip($name),
    'UTF-8',
    'B',
    "\r\n"
);

$serviceLine = $serviceDuration !== null
    ? sprintf("Zájem o:  %s (%s)\n", $serviceLabel, $serviceDuration)
    : sprintf("Zájem o:  %s\n", $serviceLabel);

$body = sprintf(
    "%sJméno:    %s\nE-mail:   %s\nTelefon:  %s\n\nZpráva:\n%s\n",
    $serviceLine,
    $name,
    $email,
    $phone,
    $message
);

$headers = implode("\r\n", [
    'From: =?UTF-8?B?' . base64_encode('Redome.cz') . '?= <noreply@redome.cz>',
    'Reply-To: ' . $strip($email),
    'MIME-Version: 1.0',
    'Content-Type: text/plain; charset=utf-8',
    // Bez explicitního CTE dopíše sendmail obvykle `7bit`, což koliduje
    // s českou diakritikou (8-bit UTF-8) v těle – SpamAssassin to hlásí
    // jako CTE_8BIT_MISMATCH. Deklarujeme pravdivě `8bit`, body necháme
    // v raw UTF-8.
    'Content-Transfer-Encoding: 8bit',
    'X-Mailer: redome.cz/contact.php',
]);

// `-f` nastavuje envelope sender (return-path). Wedos to striktně
// vyžaduje – bez něj SPF check selže na jejich straně a mail se
// nedoručí. Musí to být schránka na vlastní doméně, NIKDY e-mail
// z formuláře (= spoofing, reject z cizí SPF).
// https://kb.wedos.com/cs/webhosting/php-mail-return-path.html
$envelopeSender = '-fnoreply@redome.cz';

if (!mail($mailTo, $subject, $body, $headers, $envelopeSender)) {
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
