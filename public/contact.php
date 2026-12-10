<?php
declare(strict_types=1);

/**
 * Kontaktformular-Backend für Kinderwunschbegleitung Hamburg
 * Versendet Anfragen und die persönliche Bestätigungsmail direkt über IONOS SMTP.
 */

header('Content-Type: application/json; charset=UTF-8');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Nur POST-Anfragen sind erlaubt.']);
    exit;
}

// Konfiguration laden (entweder im selben Ordner oder eine Ebene darüber)
$configCandidates = [
    __DIR__ . '/mail-config.php',
    dirname(__DIR__) . '/mail-config.php',
];

$config = null;
foreach ($configCandidates as $candidate) {
    if (is_file($candidate) && is_readable($candidate)) {
        $loaded = require $candidate;
        if (is_array($loaded)) {
            $config = $loaded;
            break;
        }
    }
}

if ($config === null) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'E-Mail-Konfiguration (mail-config.php) wurde auf dem Server nicht gefunden.'
    ]);
    exit;
}

// JSON-Payload oder klassische Formulardaten einlesen
$rawBody = file_get_contents('php://input');
$data = json_decode($rawBody ?: '', true);
if (!is_array($data)) {
    $data = $_POST;
}

// Spam-Schutz (unsichtbares Honeypot-Feld)
$honeypot = trim((string)($data['website'] ?? ''));
if ($honeypot !== '') {
    // Bots erhalten eine unauffällige Erfolgsantwort, es wird aber nichts versendet
    echo json_encode(['success' => true]);
    exit;
}

// Eingaben auslesen und bereinigen
$name = trim(str_replace(["\r", "\n"], ' ', (string)($data['name'] ?? '')));
$email = trim(str_replace(["\r", "\n"], '', (string)($data['email'] ?? '')));
$message = trim((string)($data['message'] ?? ''));
$inPresence = !empty($data['inPresence']);
$onlineZoom = !empty($data['onlineZoom']);
$privacyAccepted = !empty($data['privacyAccepted']);

// Validierung
if ($name === '' || strlen($name) > 200) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Bitte gib deinen Vor- und Nachnamen an.']);
    exit;
}

if ($email === '' || strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Bitte gib eine gültige E-Mail-Adresse an.']);
    exit;
}

if ($message === '' || strlen($message) > 10000) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Bitte schreibe eine Nachricht.']);
    exit;
}

if (!$privacyAccepted) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Bitte stimme der Datenschutzerklärung zu.']);
    exit;
}

/**
 * Kodiert einen Header-Text sauber nach RFC 2047 (UTF-8 Base64).
 */
function encodeMimeHeader(string $text, bool $forceEncode = false): string
{
    $text = str_replace(["\r", "\n"], '', $text);
    if (!$forceEncode && preg_match('/^[\x20-\x7E]*$/', $text) && strlen($text) <= 70) {
        return $text;
    }

    $chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY);
    if ($chars === false) {
        return '=?UTF-8?B?' . base64_encode($text) . '?=';
    }

    $chunks = [];
    $current = '';
    foreach ($chars as $char) {
        if (strlen($current . $char) > 42) {
            $chunks[] = '=?UTF-8?B?' . base64_encode($current) . '?=';
            $current = $char;
        } else {
            $current .= $char;
        }
    }
    if ($current !== '') {
        $chunks[] = '=?UTF-8?B?' . base64_encode($current) . '?=';
    }

    return implode("\r\n ", $chunks);
}

/**
 * Formatiert eine E-Mail-Adresse inkl. optionalem Anzeigenamen.
 */
function formatEmailAddress(string $email, string $name = ''): string
{
    $cleanEmail = trim(str_replace(["\r", "\n", '<', '>'], '', $email));
    $cleanName = trim(str_replace(["\r", "\n", '"'], '', $name));
    if ($cleanName === '') {
        return '<' . $cleanEmail . '>';
    }
    return encodeMimeHeader($cleanName, true) . ' <' . $cleanEmail . '>';
}

/**
 * Liest eine (ggf. mehrzeilige) SMTP-Antwort vom Server.
 */
function smtpReadResponse($socket): string
{
    $response = '';
    while (($line = fgets($socket, 515)) !== false) {
        $response .= $line;
        if (strlen($line) < 4 || $line[3] === ' ') {
            break;
        }
    }
    return $response;
}

/**
 * Sendet einen SMTP-Befehl und prüft den erwarteten Statuscode.
 *
 * @param resource $socket
 * @param string|null $command
 * @param int[] $expectedCodes
 */
function smtpExpect($socket, ?string $command, array $expectedCodes): string
{
    if ($command !== null) {
        $written = fwrite($socket, $command . "\r\n");
        if ($written === false) {
            throw new RuntimeException('SMTP-Schreibfehler.');
        }
    }

    $response = smtpReadResponse($socket);
    $code = (int)substr($response, 0, 3);
    if (!in_array($code, $expectedCodes, true)) {
        throw new RuntimeException('SMTP-Fehler (' . $code . '): ' . trim($response));
    }

    return $response;
}

/**
 * Versendet eine UTF-8 E-Mail direkt über den konfigurierten IONOS-SMTP-Server.
 *
 * @param array<string, mixed> $config
 */
function sendViaSmtp(
    array $config,
    string $toEmail,
    string $toName,
    string $replyToEmail,
    string $replyToName,
    string $subject,
    string $body
): void {
    $host = (string)($config['smtp_host'] ?? 'smtp.ionos.de');
    $port = (int)($config['smtp_port'] ?? 465);
    $encryption = strtolower((string)($config['smtp_encryption'] ?? 'ssl'));
    $username = (string)($config['smtp_username'] ?? '');
    $password = (string)($config['smtp_password'] ?? '');
    $fromEmail = (string)($config['from_email'] ?? $username);
    $fromName = (string)($config['from_name'] ?? 'Kinderwunschbegleitung Hamburg');

    if ($username === '' || $password === '' || $password === 'HIER_DEIN_IONOS_EMAIL_PASSWORT_EINTRAGEN') {
        throw new RuntimeException('SMTP-Zugangsdaten in mail-config.php sind noch nicht ausgefüllt.');
    }

    $transport = ($encryption === 'ssl') ? 'ssl://' . $host : 'tcp://' . $host;
    $context = stream_context_create([
        'ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
            'allow_self_signed' => false,
        ],
    ]);

    $errno = 0;
    $errstr = '';
    $socket = @stream_socket_client(
        $transport . ':' . $port,
        $errno,
        $errstr,
        15,
        STREAM_CLIENT_CONNECT,
        $context
    );

    if ($socket === false) {
        throw new RuntimeException('Verbindung zum Mailserver fehlgeschlagen: ' . $errstr . ' (' . $errno . ')');
    }

    stream_set_timeout($socket, 15);

    try {
        $domainParts = explode('@', $fromEmail);
        $ehloDomain = $domainParts[1] ?? 'kinderwunschbegleitung-hamburg.de';

        smtpExpect($socket, null, [220]);
        smtpExpect($socket, 'EHLO ' . $ehloDomain, [250]);

        if ($encryption === 'tls') {
            smtpExpect($socket, 'STARTTLS', [220]);
            $cryptoOk = stream_socket_enable_crypto(
                $socket,
                true,
                STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT
            );
            if ($cryptoOk !== true) {
                throw new RuntimeException('TLS-Verschlüsselung konnte nicht aktiviert werden.');
            }
            smtpExpect($socket, 'EHLO ' . $ehloDomain, [250]);
        }

        smtpExpect($socket, 'AUTH LOGIN', [334]);
        smtpExpect($socket, base64_encode($username), [334]);
        smtpExpect($socket, base64_encode($password), [235]);

        $envelopeFrom = (string)($config['envelope_from'] ?? $username);
        smtpExpect($socket, 'MAIL FROM:<' . $envelopeFrom . '>', [250]);
        smtpExpect($socket, 'RCPT TO:<' . $toEmail . '>', [250, 251]);
        smtpExpect($socket, 'DATA', [354]);

        $messageId = '<' . bin2hex(random_bytes(16)) . '@' . $ehloDomain . '>';
        $headers = [
            'Date: ' . date('r'),
            'Message-ID: ' . $messageId,
            'From: ' . formatEmailAddress($fromEmail, $fromName),
            'To: ' . formatEmailAddress($toEmail, $toName),
            'Reply-To: ' . formatEmailAddress($replyToEmail, $replyToName),
            'Subject: ' . encodeMimeHeader($subject),
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: base64',
        ];

        $normalizedBody = str_replace(["\r\n", "\r"], "\n", $body);
        $encodedBody = chunk_split(base64_encode($normalizedBody), 76, "\r\n");

        $payload = implode("\r\n", $headers) . "\r\n\r\n" . $encodedBody . '.';
        smtpExpect($socket, $payload, [250]);

        try {
            smtpExpect($socket, 'QUIT', [221]);
        } catch (Throwable $ignored) {
            // QUIT-Fehler nach erfolgreichem Versand ignorieren
        }
    } finally {
        fclose($socket);
    }
}

// 1. E-Mail an Kathrin (Benachrichtigung über neue Kontaktanfrage)
$wunschFormate = [];
if ($inPresence) {
    $wunschFormate[] = 'in Präsenz';
}
if ($onlineZoom) {
    $wunschFormate[] = 'online via Zoom';
}
$erstgespraechText = count($wunschFormate) > 0 ? implode(', ', $wunschFormate) : 'keine Auswahl getroffen';

$adminSubject = 'Neue Kontaktanfrage von ' . $name . ' – Kinderwunschbegleitung Hamburg';
$adminBody = "Hallo Kathrin,\n\n"
    . "du hast eine neue Nachricht über das Kontaktformular deiner Website erhalten:\n\n"
    . "------------------------------------------------------------\n"
    . "Name: " . $name . "\n"
    . "E-Mail: " . $email . "\n"
    . "Erstgespräch gewünscht: " . $erstgespraechText . "\n"
    . "Datenschutzerklärung akzeptiert: Ja\n"
    . "------------------------------------------------------------\n\n"
    . "Nachricht:\n"
    . $message . "\n\n"
    . "------------------------------------------------------------\n"
    . "Tipp: Du kannst direkt auf diese E-Mail antworten, um " . $name . " zu schreiben.\n";

// 2. Persönliche Bestätigungsmail an die Klientin / den Klienten
$clientSubject = 'Deine Nachricht ist bei mir angekommen – Deine Anfrage bei Kinderwunschbegleitung Hamburg';
$clientBody = "Liebe/r " . $name . ",\n\n"
    . "vielen Dank für den Mut, den es gebraucht hat, diesen Schritt zu gehen und mir zu schreiben. "
    . "Ich weiß, wie emotional und oft auch steinig der Weg sein kann, auf dem du dich gerade befindest – "
    . "umso mehr schätze ich das Vertrauen, das du mir entgegenbringst.\n\n"
    . "Ich werde deine Nachricht in Ruhe lesen und mich innerhalb von 48 Stunden bei dir melden.\n\n"
    . "Du musst diesen Weg ab jetzt nicht mehr alleine gehen. In meiner Begleitung erwartet dich ein absolut "
    . "geschützter, wertfreier und sicherer Raum, in dem all‘ deine Gefühle, Sorgen und Fragen Platz haben.\n\n"
    . "Alles Liebe und bis ganz bald\n"
    . "Kathrin\n\n"
    . "--\n"
    . "Kathrin Scheu\n"
    . "Kinderwunschbegleitung Hamburg\n"
    . "E-Mail: hallo@kinderwunschbegleitung-hamburg.de\n";

$toEmail = (string)($config['to_email'] ?? 'hallo@kinderwunschbegleitung-hamburg.de');
$toName = (string)($config['to_name'] ?? 'Kathrin Scheu');
$fromEmail = (string)($config['from_email'] ?? 'hallo@kinderwunschbegleitung-hamburg.de');
$fromName = (string)($config['from_name'] ?? 'Kathrin Scheu | Kinderwunschbegleitung Hamburg');

try {
    // Anfrage an Kathrin senden (Reply-To ist die Klientin)
    sendViaSmtp(
        $config,
        $toEmail,
        $toName,
        $email,
        $name,
        $adminSubject,
        $adminBody
    );

    // Bestätigungsmail an die Klientin senden (Absender & Reply-To ist Kathrin)
    try {
        sendViaSmtp(
            $config,
            $email,
            $name,
            $fromEmail,
            $fromName,
            $clientSubject,
            $clientBody
        );
    } catch (Throwable $confirmationError) {
        error_log('Bestätigungsmail konnte nicht gesendet werden: ' . $confirmationError->getMessage());
    }

    echo json_encode(['success' => true]);
} catch (Throwable $e) {
    error_log('Kontaktformular SMTP-Fehler: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'Die Nachricht konnte leider nicht gesendet werden. Bitte versuche es später noch einmal oder schreibe direkt an hallo@kinderwunschbegleitung-hamburg.de.'
    ]);
}
