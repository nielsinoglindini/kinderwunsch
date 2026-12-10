<?php
/**
 * Konfigurationsvorlage für den E-Mail-Versand über IONOS SMTP.
 *
 * ANLEITUNG:
 * 1. Kopiere diese Datei und benenne die Kopie um in: mail-config.php
 * 2. Trage unten deine echten IONOS-Postfachdaten ein.
 * 3. Lade die Datei "mail-config.php" auf deinen IONOS-Webspace in denselben
 *    Ordner hoch, in dem auch index.html und contact.php liegen.
 *
 * WICHTIG: Die Datei "mail-config.php" enthält dein Passwort und steht deshalb
 * in der .gitignore, damit sie niemals auf GitHub hochgeladen wird!
 */

if (basename(__FILE__) === basename($_SERVER['SCRIPT_FILENAME'] ?? '')) {
    http_response_code(403);
    exit('Zugriff verweigert');
}

return [
    // IONOS Postausgangsserver (Standard bei IONOS)
    'smtp_host' => 'smtp.ionos.de',

    // Port 465 mit 'ssl' (empfohlen bei IONOS) oder Port 587 mit 'tls'
    'smtp_port' => 465,
    'smtp_encryption' => 'ssl',

    // Login-Daten eines echten IONOS E-Mail-Postfachs (keine reine Weiterleitung!):
    // z. B. kathrin.scheu@kinderwunschbegleitung-hamburg.de
    'smtp_username' => 'kathrin.scheu@kinderwunschbegleitung-hamburg.de',
    'smtp_password' => 'HIER_DEIN_IONOS_EMAIL_PASSWORT_EINTRAGEN',

    // Absenderadresse, die der Klientin angezeigt wird
    // (Muss zur selben Domain im IONOS-Vertrag gehören)
    'from_email' => 'hallo@kinderwunschbegleitung-hamburg.de',
    'from_name' => 'Kathrin Scheu | Kinderwunschbegleitung Hamburg',

    // Empfängeradresse, an die Kontaktanfragen gesendet werden
    'to_email' => 'hallo@kinderwunschbegleitung-hamburg.de',
    'to_name' => 'Kathrin Scheu',
];
