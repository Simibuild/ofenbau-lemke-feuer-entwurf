<?php
/*
 * Anfrageformular Ofenbau Lemke
 * Schickt die Anfrage per E-Mail an Jörg Lemke und eine Eingangsbestätigung an den Kunden.
 * Es wird nichts dauerhaft gespeichert. Für den Spam-Schutz wird nur ein Hash der IP-Adresse
 * für eine Stunde im privaten Ordner .tmp (außerhalb des Webordners) abgelegt.
 */

const EMPFAENGER   = 'ofenbau-lemke@t-online.de';
const ABSENDER     = 'info@ofenbau-lemke.de';
const ABSENDERNAME = 'Ofenbau Lemke';
const TELEFON      = '+49 160 / 15 40 370';
const MAX_PRO_STUNDE = 5;
const MIN_SEKUNDEN   = 3;

header('Content-Type: application/json; charset=utf-8');
header('X-Robots-Tag: noindex');

function antwort(int $code, bool $ok, string $text): void {
    http_response_code($code);
    echo json_encode(['ok' => $ok, 'text' => $text], JSON_UNESCAPED_UNICODE);
    exit;
}

function feld(string $name, int $max): string {
    $w = isset($_POST[$name]) && is_string($_POST[$name]) ? trim($_POST[$name]) : '';
    $w = str_replace("\0", '', $w);
    return mb_substr($w, 0, $max, 'UTF-8');
}

function einzeilig(string $w): string {
    return trim(preg_replace('/[\r\n\t]+/', ' ', $w));
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    antwort(405, false, 'Nur Formular-Anfragen erlaubt.');
}

// Spam-Schutz 1: unsichtbares Feld, das nur Bots ausfüllen
if (feld('website', 200) !== '') {
    antwort(200, true, 'Vielen Dank, Ihre Anfrage ist eingegangen.');
}

// Spam-Schutz 2: zu schnell abgeschickt
$start = (int) feld('t', 20);
if ($start > 0 && (time() - intdiv($start, 1000)) < MIN_SEKUNDEN) {
    antwort(429, false, 'Bitte warten Sie einen Moment und senden Sie die Anfrage dann erneut.');
}

// Eingaben prüfen
$name      = einzeilig(feld('name', 100));
$telefon   = einzeilig(feld('telefon', 40));
$email     = einzeilig(feld('email', 150));
$leistung  = einzeilig(feld('leistung', 60));
$nachricht = feld('nachricht', 4000);
$dsgvo     = feld('datenschutz', 10);

$erlaubt = ['Kachelofen oder Kamin', 'Schornstein und Kaminofenanlage', 'Bad oder Fliesen', '3D-Entwurf', 'Sonstiges'];
if (!in_array($leistung, $erlaubt, true)) { $leistung = 'Sonstiges'; }

if ($name === '' || $telefon === '' || $email === '' || $dsgvo === '') {
    antwort(422, false, 'Bitte füllen Sie Name, Telefon, E-Mail und das Datenschutz-Feld aus.');
}
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    antwort(422, false, 'Bitte geben Sie eine gültige E-Mail-Adresse ein.');
}

// Spam-Schutz 3: höchstens MAX_PRO_STUNDE Anfragen pro Stunde und Anschluss
$ordner = dirname(__DIR__) . '/.tmp';
if (is_dir($ordner) && is_writable($ordner)) {
    $datei = $ordner . '/anfrage-' . hash('sha256', ($_SERVER['REMOTE_ADDR'] ?? '') . 'ofenbau-lemke');
    $jetzt = time();
    $liste = [];
    if (is_file($datei)) {
        foreach (explode("\n", (string) @file_get_contents($datei)) as $z) {
            if ($z !== '' && ($jetzt - (int) $z) < 3600) { $liste[] = (int) $z; }
        }
    }
    if (count($liste) >= MAX_PRO_STUNDE) {
        antwort(429, false, 'Es wurden bereits mehrere Anfragen gesendet. Bitte rufen Sie mich direkt an: ' . TELEFON);
    }
    $liste[] = $jetzt;
    @file_put_contents($datei, implode("\n", $liste), LOCK_EX);
    // alte Einträge aufräumen
    foreach (glob($ordner . '/anfrage-*') ?: [] as $alt) {
        if (@filemtime($alt) < $jetzt - 3600) { @unlink($alt); }
    }
}

// E-Mails vorbereiten
function kopf(string $name, string $adresse): string {
    return mb_encode_mimeheader($name, 'UTF-8', 'Q') . ' <' . $adresse . '>';
}
function betreff(string $text): string {
    return mb_encode_mimeheader($text, 'UTF-8', 'Q');
}
$basis = "MIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit\r\n";

// 1. Anfrage an Jörg Lemke, Antworten gehen direkt an den Kunden
$text1  = "Neue Anfrage über die Webseite ofenbau-lemke.de\n\n";
$text1 .= "Name: $name\n";
$text1 .= "Telefon: $telefon\n";
$text1 .= "E-Mail: $email\n";
$text1 .= "Anliegen: $leistung\n\n";
$text1 .= "Nachricht:\n" . ($nachricht !== '' ? $nachricht : '(keine Nachricht)') . "\n\n";
$text1 .= "Sie können direkt auf diese E-Mail antworten, die Antwort geht an $email.\n";

$kopf1  = $basis;
$kopf1 .= 'From: ' . kopf('Webseite Ofenbau Lemke', ABSENDER) . "\r\n";
$kopf1 .= 'Reply-To: ' . kopf($name, $email) . "\r\n";

$ok1 = mail(EMPFAENGER, betreff('Neue Anfrage: ' . $leistung . ' von ' . $name), $text1, $kopf1, '-f' . ABSENDER);

if (!$ok1) {
    antwort(500, false, 'Die Anfrage konnte leider nicht gesendet werden. Bitte rufen Sie mich an: ' . TELEFON . ' oder schreiben Sie an ' . EMPFAENGER . '.');
}

// 2. Eingangsbestätigung an den Kunden (fester Text, keine Wiederholung der Eingaben)
$text2  = "Guten Tag,\n\n";
$text2 .= "vielen Dank für Ihre Anfrage über ofenbau-lemke.de. Sie ist bei mir eingegangen, und ich melde mich so bald wie möglich bei Ihnen.\n\n";
$text2 .= "Wenn es eilt, erreichen Sie mich telefonisch unter " . TELEFON . ".\n\n";
$text2 .= "Mit freundlichen Grüßen\n";
$text2 .= "Jörg Lemke\n";
$text2 .= "Ofenbau und Fliesen Jörg Lemke\n";
$text2 .= "Wilhelm-Raabe-Straße 11, 04838 Eilenburg\n";
$text2 .= "Telefon: " . TELEFON . "\n";
$text2 .= "https://ofenbau-lemke.de\n\n";
$text2 .= "Diese E-Mail wurde automatisch versendet, weil über das Formular auf ofenbau-lemke.de eine Anfrage mit dieser Adresse gestellt wurde.\n";

$kopf2  = $basis;
$kopf2 .= 'From: ' . kopf('Jörg Lemke, Ofenbau Lemke', ABSENDER) . "\r\n";
$kopf2 .= 'Reply-To: ' . kopf(ABSENDERNAME, ABSENDER) . "\r\n";
$kopf2 .= "Auto-Submitted: auto-replied\r\n";

mail($email, betreff('Ihre Anfrage bei Ofenbau Lemke ist eingegangen'), $text2, $kopf2, '-f' . ABSENDER);

antwort(200, true, 'Vielen Dank, Ihre Anfrage ist eingegangen. Sie erhalten gleich eine Bestätigung per E-Mail. Ich melde mich so bald wie möglich bei Ihnen.');
