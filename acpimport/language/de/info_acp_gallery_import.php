<?php
/**
 * phpBB Gallery - ACP Import Extension [German Translation]
 *
 * @package   phpbbgallery/acpimport
 * @author    nickvergessen
 * @author    satanasov
 * @author    Leinad4Mind
 * @copyright 2007-2012 nickvergessen, 2014- satanasov, 2018- Leinad4Mind
 * @license   GPL-2.0-only
 * @translator franki <https://dieahnen.de/ahnenforum>
 */

/**
* DO NOT CHANGE
*/
if (!defined('IN_PHPBB'))
{
	exit;
}

if (empty($lang) || !is_array($lang))
{
	$lang = [];
}

$lang = array_merge($lang, [
	'ACP_IMPORT_ALBUMS'				=> 'Neue Bilder importieren',
	'ACP_IMPORT_ALBUMS_EXPLAIN'		=> 'Hier kannst Du die Anzahl von Bilder eingeben, die importiert werden sollen. Bevor Du die Bilder importierst, ändere die Größe von Hand mit einer Bildbearbeitungssoftware.',

	'IMPORT_ALBUM'					=> 'Zielalbum:',
	'IMPORT_DEBUG_MES'				=> '%1$s Bilder importiert. Es sind noch %2$s Bilder zu importieren.',
	'IMPORT_DIR_EMPTY'				=> 'Das Verzeichnis %s ist leer. Du musst die Bilder erst hochladen, bevor du sie importieren kannst.',
	'IMPORT_DIR_UNAVAILABLE'		=> 'Das Importverzeichnis konnte nicht gelesen werden. Prüfe, ob das Verzeichnis existiert und phpBB darauf zugreifen kann.',
	'IMPORT_FILE_FAILED'			=> 'Das Bild „%s“ konnte nicht importiert werden.',
	'IMPORT_FINISHED'				=> 'Alle %1$s Bilder erfolgreich importiert.',
	'IMPORT_FINISHED_ERRORS'		=> '%1$s Bilder wurden erfolgreich importiert, aber die folgenden Fehler sind aufgetreten:<br /><br />',
	'IMPORT_MISSING_ALBUM'			=> 'Wähle bitte ein Album aus, in das die Bilder importiert werden sollen.',
	'IMPORT_SELECT'					=> 'Wähle die Bilder aus, die importiert werden sollen. Bilder die erfolgreich importiert wurden, werden aus der Auswahl gelöscht. Die anderen Bilder stehen dir danach noch zur Verfügung.',
	'IMPORT_SCHEMA_CREATED'			=> 'Das Import-Schema wurde erstellt, warte bitte während die Bilder importiert werden.',
	'IMPORT_SCHEMA_FAILED'			=> 'Der Import konnte nicht gespeichert werden. Prüfe das Importverzeichnis und versuche es erneut.',
	'IMPORT_USER'					=> 'Hochgeladen durch',
	'IMPORT_USER_EXP'				=> 'Du kannst die Bilder auch einem anderem Mitglied zuordnen lassen.',
	'IMPORT_USERS_PEGA'				=> 'In das persönliche Album des Benutzers laden.',

	'IMPORT_AMBIGUOUS_FILENAME'		=> 'Mehrere Dateien im Importverzeichnis haben den Namen „%s“. Lasse nur die gewünschte Datei dort, verschiebe die anderen in ein anderes Verzeichnis und lade diese Seite erneut.',
	'IMPORT_RESUMED_COUNT'			=> 'Die bisherige Anzahl lässt sich aus dem alten Protokoll nicht ermitteln. Gezählt werden nur Bilder, die seit der Wiederaufnahme dieses Imports hinzugefügt wurden.',
	'IMPORT_CHECK_STATUS'			=> 'Die Datenbank hat den Import nicht bestätigt. Lade diese Seite erneut, um den Stapel zu prüfen und den Import sicher fortzusetzen.',
	'IMPORT_CHECKPOINT_REMAINS'		=> '„%s“ konnte nicht aus dem Importordner entfernt werden. Prüfe diese Datei vor einem erneuten Versuch.',
	'IMPORT_CLEANUP_PENDING'		=> 'Einige ausgewählte Bilder wurden bereits importiert. Schließe zuerst die Bereinigung des vorherigen Imports ab.',
	'IMPORT_ORIGINAL_REMAINS'		=> '„%s“ wurde bereits importiert. Prüfe das Original und das gespeicherte Foto und lade die Seite erneut, um die Bereinigung zu wiederholen.',
	'IMPORT_REJECTED_REMAINS'		=> 'Die abgelehnte Kopie „%2$s“ von „%1$s“ konnte nicht aus dem Uploadordner entfernt werden. Prüfe die Datei und die Berechtigungen und lade die Seite erneut.',
	'IMPORT_RETRY_CLEANUP'			=> 'Bereinigung für Import %s wiederholen',
	'IMPORT_IN_PROGRESS'			=> 'Dieser Importstapel wird bereits verarbeitet.',
	'MISSING_IMPORT_SCHEMA'			=> 'Das Import-Schema (%s) konnte nicht gefunden werden.',

	'NO_FILE_SELECTED'				=> 'Du musst mindestens eine Datei auswählen.',

	'GALLERY_CORE_NOT_FOUND'		=> 'Die phpBB Gallery Core-Erweiterung muss zuerst installiert und aktiviert werden.',
]);
