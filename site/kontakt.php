<?php
// ============================================================================
// Kamino BioLabs — formularz kontaktowy
// ----------------------------------------------------------------------------
// Przyjmuje POST z kamino.html i index.html (pole source=nf) i wysyła wiadomość na skrzynkę kontaktową
// funkcją mail() hostingu OVH. Odpowiada JSON-em (wysyłka przez fetch) albo
// przekierowaniem z powrotem na stronę (przeglądarka bez JavaScriptu).
// ============================================================================

declare(strict_types=1);

const RECIPIENT    = 'kontakt@nfplantbiotech.com';
// Nadawca musi być adresem z własnej domeny — inaczej serwery pocztowe
// odrzucają wiadomość jako podszywanie się. Adres klienta idzie w Reply-To.
const SENDER       = 'kontakt@nfplantbiotech.com';
const MAX_PER_HOUR = 5;
// Limit łączny ze wszystkich adresów — chroni skrzynkę przed zalewem z wielu IP naraz.
const MAX_TOTAL_PER_HOUR = 30;
// Token formularza: człowiek potrzebuje kilku sekund na wypełnienie pól,
// bot wysyła od razu. Token starszy niż kilka godzin też odrzucamy.
const TOKEN_MIN_SECONDS = 4;
const TOKEN_MAX_SECONDS = 6 * 3600;
// Ile linków może zawierać wiadomość, zanim uznamy ją za spam.
const MAX_LINKS = 2;
// Popularne skrzynki jednorazowe — na takie adresy i tak nie da się odpisać.
const DISPOSABLE_DOMAINS = [
    'mailinator.com', 'guerrillamail.com', 'guerrillamail.net', 'sharklasers.com',
    '10minutemail.com', '10minutemail.net', 'temp-mail.org', 'tempmail.com',
    'tempmail.net', 'yopmail.com', 'yopmail.net', 'trashmail.com', 'getnada.com',
    'dispostable.com', 'maildrop.cc', 'mohmal.com', 'fakeinbox.com', 'throwawaymail.com',
    'mintemail.com', 'emailondeck.com', 'tempail.com', 'mailnesia.com', 'mytemp.email',
];

$wantsJson = stripos($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json') !== false;

function respond(bool $ok, string $error = '', int $status = 200): void
{
    global $wantsJson;
    if ($wantsJson) {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($ok ? ['ok' => true] : ['error' => $error]);
    } else {
        $query = $ok ? 'wyslano=1' : 'blad=' . rawurlencode($error);
        $page  = (($_POST['source'] ?? '') === 'nf') ? 'index.html' : 'kamino.html';
        header('Location: ' . $page . '?' . $query . '#kontakt', true, 303);
    }
    exit;
}

/** Jedna linia bez znaków sterujących — nic stąd nie trafi do nagłówków jako nowy wiersz. */
function line(string $key, int $max): string
{
    $value = trim((string) ($_POST[$key] ?? ''));
    $value = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value) ?? '';
    return mb_substr($value, 0, $max + 1);
}

/**
 * Sekret do podpisywania tokenów. Tworzony przy pierwszym użyciu w pliku .php
 * obok skryptu (wywołany z przeglądarki niczego nie wypisze); gdy katalogu nie
 * da się zapisać — w katalogu tymczasowym.
 */
function secret(): string
{
    foreach ([__DIR__ . '/.kontakt-klucz.php', sys_get_temp_dir() . '/nf-kontakt-klucz.php'] as $file) {
        if (is_readable($file)) {
            $key = include $file;
            if (is_string($key) && strlen($key) >= 32) {
                return $key;
            }
        }
        $key = bin2hex(random_bytes(32));
        if (@file_put_contents($file, "<?php return '" . $key . "';\n", LOCK_EX) !== false) {
            return $key;
        }
    }
    // Ostatnia deska ratunku: klucz z danych serwera (stały między żądaniami).
    return hash('sha256', __FILE__ . php_uname() . (string) @filemtime(__FILE__));
}

function sign(string $payload): string
{
    return hash_hmac('sha256', $payload, secret());
}

/** Zwraca kod błędu albo '' gdy token jest poprawny. */
function check_token(string $token): string
{
    if (!preg_match('/^(\d{9,11})\.([a-f0-9]{64})$/', $token, $m)) {
        return 'expired';
    }
    if (!hash_equals(sign($m[1]), $m[2])) {
        return 'expired';
    }
    $age = time() - (int) $m[1];
    if ($age < TOKEN_MIN_SECONDS) {
        return 'too_fast';
    }
    if ($age > TOKEN_MAX_SECONDS) {
        return 'expired';
    }
    return '';
}

/** Odczyt i zapis listy znaczników czasu z ostatniej godziny. */
function hits(string $file, int $now): array
{
    if (!is_readable($file)) {
        return [];
    }
    $decoded = json_decode((string) file_get_contents($file), true);
    return is_array($decoded)
        ? array_values(array_filter($decoded, fn ($t) => is_int($t) && $t > $now - 3600))
        : [];
}

function count_links(string $text): int
{
    return preg_match_all('~(https?://|www\.|\[url|<a\s)~i', $text);
}

// Token dla formularza: strona pobiera go po załadowaniu (GET ?token).
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && isset($_GET['token'])) {
    $ts = (string) time();
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(['token' => $ts . '.' . sign($ts)]);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    respond(false, 'method_not_allowed', 405);
}

// Pułapka na boty: pole ukryte w formularzu. Botowi odpowiadamy sukcesem,
// żeby nie dostał sygnału, że pułapkę wykryto. Nic nie wysyłamy.
if (trim((string) ($_POST['website'] ?? '')) !== '') {
    respond(true);
}

// Żądanie musi przyjść z naszej strony. Przeglądarka zawsze dokleja Origin
// do POST-a z fetch; skrypty spamujące często podają cudzy albo żaden.
$origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
$host   = (string) ($_SERVER['HTTP_HOST'] ?? '');
if ($origin !== '' && $host !== '' && parse_url($origin, PHP_URL_HOST) !== preg_replace('/:\d+$/', '', $host)) {
    respond(false, 'forbidden', 403);
}

// Token wydany przez ten skrypt: bez niego wysyłka z pominięciem strony
// (bezpośredni POST bota) nie przejdzie, a zbyt szybka wysyłka też odpada.
$tokenError = check_token((string) ($_POST['token'] ?? ''));
if ($tokenError !== '') {
    respond(false, $tokenError, 400);
}

$name         = line('name', 120);
$email        = line('email', 200);
$organization = line('organization', 160);
$topic        = line('topic', 80);
$species      = line('species', 120);
$isNf         = (($_POST['source'] ?? '') === 'nf');
$brand        = $isNf ? 'Nature & Future' : 'Kamino BioLabs';
$message      = trim((string) ($_POST['message'] ?? ''));
$message      = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/u', '', $message) ?? '';

if ($name === '' || $email === '' || $message === '') {
    respond(false, 'missing_fields', 400);
}
if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
    respond(false, 'bad_email', 400);
}
$domain = strtolower((string) substr(strrchr($email, '@') ?: '', 1));
if (in_array($domain, DISPOSABLE_DOMAINS, true)) {
    respond(false, 'disposable_email', 400);
}
// Domena adresu musi istnieć i przyjmować pocztę — zmyślone adresy odpadają.
// Sprawdzenie kontrolne (gmail.com) chroni prawdziwych ludzi: gdy DNS
// serwera akurat nie działa, nie odrzucamy nikogo.
if (function_exists('checkdnsrr') && !checkdnsrr($domain . '.', 'MX') && !checkdnsrr($domain . '.', 'A')
    && checkdnsrr('gmail.com.', 'MX')) {
    respond(false, 'bad_email', 400);
}
if (mb_strlen($name) > 120 || mb_strlen($email) > 200 || mb_strlen($organization) > 160
    || mb_strlen($topic) > 80 || mb_strlen($species) > 120 || mb_strlen($message) > 5000) {
    respond(false, 'too_long', 400);
}

// Treść: imię musi zawierać literę, wiadomość mieć sensowną długość,
// a linki w polach jednowierszowych albo ich nadmiar w treści to znak spamu.
if (!preg_match('/\p{L}/u', $name) || mb_strlen($message) < 15) {
    respond(false, 'too_short', 400);
}
if (count_links($name . ' ' . $organization . ' ' . $species) > 0 || count_links($message) > MAX_LINKS) {
    respond(false, 'spam', 400);
}

// Limit wiadomości z jednego adresu IP na godzinę i limit łączny.
// Pliki w katalogu tymczasowym; gdyby nie dało się ich zapisać, formularz
// działa dalej bez limitu.
$ip        = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
$rateFile  = sys_get_temp_dir() . '/nf-kontakt-' . hash('sha256', $ip) . '.json';
$totalFile = sys_get_temp_dir() . '/nf-kontakt-wszystkie.json';
$now       = time();
$hits      = hits($rateFile, $now);
$allHits   = hits($totalFile, $now);
if (count($hits) >= MAX_PER_HOUR || count($allHits) >= MAX_TOTAL_PER_HOUR) {
    respond(false, 'rate_limited', 429);
}

$subject = $brand . ' — ' . ($topic !== '' ? $topic : 'formularz kontaktowy') . ' — ' . $name;

$body  = "Wiadomość z formularza na stronie $brand\n\n";
$body .= "Imię i nazwisko: $name\n";
$body .= "E-mail: $email\n";
$body .= ($isNf ? 'Instytucja: ' : 'Firma lub gospodarstwo: ') . ($organization !== '' ? $organization : '—') . "\n";
if ($isNf) {
    $body .= 'Gatunek: ' . ($species !== '' ? $species : '—') . "\n";
}
$body .= 'Temat: ' . ($topic !== '' ? $topic : '—') . "\n\n";
$body .= $message . "\n";

$headers = [
    'From'         => mb_encode_mimeheader('Formularz ' . $brand, 'UTF-8', 'B') . ' <' . SENDER . '>',
    'Reply-To'     => $email,
    'MIME-Version' => '1.0',
    'Content-Type' => 'text/plain; charset=UTF-8',
    'Content-Transfer-Encoding' => '8bit',
];

$sent = mail(RECIPIENT, mb_encode_mimeheader($subject, 'UTF-8', 'B'), $body, $headers);

if (!$sent) {
    error_log('kontakt.php: mail() zwróciło false');
    respond(false, 'server', 500);
}

$hits[]    = $now;
$allHits[] = $now;
@file_put_contents($rateFile, json_encode($hits), LOCK_EX);
@file_put_contents($totalFile, json_encode($allHits), LOCK_EX);

respond(true);
