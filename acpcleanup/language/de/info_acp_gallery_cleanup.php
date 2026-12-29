<?php
/**
 * phpBB Gallery - ACP CleanUp Extension [German Translation]
 *
 * @package   phpbbgallery/acpcleanup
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
	'ACP_GALLERY_CLEANUP'			=> 'Galerie bereinigen',

	'ACP_GALLERY_CLEANUP_EXPLAIN'	=> 'Hier kannst Du einige Reste löschen. Unvollständige Uploads werden nur beim Löschen der gesamten persönlichen Galerie entfernt.',

	'CLEAN_AUTHORS_DONE'			=> 'Bilder ohne gültigen Autor gelöscht.',
	'CLEAN_CHANGED'					=> 'Autor in „%s“ geändert.',
	'CLEAN_COMMENTS_DONE'			=> 'Kommentare ohne gültigen Autor gelöscht.',
	'CLEAN_COPY_REMAINS'			=> 'Die Kopie „%s“ im Importverzeichnis konnte nicht entfernt werden und ist möglicherweise unvollständig. Prüfe sie vor dem Import oder einem erneuten Verschieben.',
	'CLEAN_ENTRIES_DONE'			=> 'Dateien ohne Datenbank-Eintrag gelöscht.',
	'CLEAN_ENTRIES_MOVED'			=> 'Dateien in das Importverzeichnis verschoben.',
	'CLEAN_ENTRIES_FAILED'			=> 'Einige Dateien konnten nicht verarbeitet werden. Ihre Originale wurden beibehalten. Bitte prüfe vor dem nächsten Versuch das Quell- und das Importverzeichnis.',
	'CLEAN_GALLERY'					=> 'Säubere Galerie',
	'CLEAN_GALLERY_ABORT'			=> 'Bereinigung abbrechen!',
	'CLEAN_NO_ACTION'				=> 'Keine passenden Einträge gefunden. Prüfe die Auswahl und wiederhole die Suche.',
	'CLEAN_PERSONALS_DONE'			=> 'Persönliche Alben ohne gültige Eigentümer gelöscht.',
	'CLEAN_PERSONALS_BAD_DONE'		=> 'Persönliche Alben von ausgewählten Benutzer gelöscht.',
	'CLEAN_PRUNE_DONE'				=> 'Bilder erfolgreich bereinigt.',
	'CLEAN_PRUNE_NO_PATTERN'		=> 'Kein Suchmuster.',
	'CLEAN_RECOVERY_IMPORT'			=> 'Im Importverzeichnis konnte „%1$s“ nach dem Erstellen der Sicherungskopie „%2$s“ nicht entfernt werden. Prüfe vor dem Import beide Namen.',
	'CLEAN_RECOVERY_SOURCE'			=> 'Im Quellverzeichnis konnte „%2$s“ nach dem Wiederherstellen von „%1$s“ nicht entfernt werden. Beide Namen können auf dieselbe Datei verweisen.',
	'CLEAN_SOURCE_CHANGED'			=> 'Eine Quelldatei wurde beim Verschieben geändert oder entfernt. Prüfe beide Verzeichnisse auf die Dateien und Kopien mit dem Namen recovered-*. Hat eine Importdatei noch denselben Namen wie eine Quelldatei, benenne die Importdatei vor dem nächsten Versuch um.',
	'CLEAN_SOURCE_UNAVAILABLE'		=> 'Das Quellverzeichnis der Galerie ist nicht verfügbar. Bitte prüfe vor dem nächsten Versuch, ob es vorhanden und lesbar ist.',
	'CLEAN_SOURCES_DONE'			=> 'Bilder ohne Datei gelöscht.',

	'CONFIRM_CLEAN'					=> 'Dieser Schritt kann nicht rückgängig gemacht werden!',
	'CONFIRM_CLEAN_AUTHORS'			=> 'Lösche Bilder ohne gültigen Autor?',
	'CONFIRM_CLEAN_COMMENTS'		=> 'Kommentare ohne gültigen Autor löschen?',
	'CONFIRM_CLEAN_ENTRIES'			=> 'Dateien löschen ohne Datenbank-Eintrag?',
	'CONFIRM_MOVE_ENTRIES'			=> 'Ausgewählte Dateien in das Importverzeichnis verschieben? Vorhandene Dateien bleiben erhalten.',
	'CONFIRM_CLEAN_PERSONALS'		=> 'Persönlichen Alben löschen ohne gültige Inhaber?<br /><strong>» %s</strong>',
	'CONFIRM_CLEAN_PERSONALS_BAD'	=> 'Lösche persönlichen Alben von ausgewählten Benutzer?<br /><strong>» %s</strong>',
	'CONFIRM_CLEAN_SOURCES'			=> 'Bilder löschen ohne Datei?',
	'CONFIRM_PRUNE'					=> 'Alle Bilder, die die folgenden Bedingungen haben, Löschen:<br /><br />%s<br />',

	'PRUNE'							=> 'Bereinigen',
	'PRUNE_ALBUMS'					=> 'Alben bereinigen',
	'PRUNE_CHECK_OPTION'			=> 'Aktiviere diese Option, wenn Du die Bilder bereinigen möchtest.',
	'PRUNE_COMMENTS'				=> 'Weniger als x Kommentare',
	'PRUNE_PATTERN_ALBUM_ID'		=> 'Das Bild ist in einem der folgenden Alben:<br />&raquo; <strong>%s</strong>',
	'PRUNE_PATTERN_COMMENTS'		=> 'Das Bild hat weniger als <strong>%d</strong> Kommentare.',
	'PRUNE_PATTERN_RATES'			=> 'Das Bild hat weniger als <strong>%d</strong> Bewertungen.',
	'PRUNE_PATTERN_RATE_AVG'		=> 'Das Bild hat eine durchschnittliche Bewertung, weniger als <strong>%s</strong>.',
	'PRUNE_PATTERN_TIME'			=> 'Das Bild wurde vor dem “<strong>%s</strong>“ hochgeladen.',
	'PRUNE_PATTERN_USER_ID'			=> 'Das Bild wurde durch eine der folgenden Benutzern hochgeladen:<br />&raquo; <strong>%s</strong>',
	'PRUNE_RATINGS'					=> 'Weniger als x Bewertungen',
	'PRUNE_RATING_AVG'				=> 'Durchschnittliche Bewertung niedriger als',
	'PRUNE_RATING_AVG_EXP'			=> 'Es werden nur Bilder bereinigt mit einer durchschnittlichen Bewertung von weniger als “<samp>x.yz</samp>“.',
	'PRUNE_TIME'					=> 'Hochgeladen vor',
	'PRUNE_TIME_EXP'				=> 'Nur Bilder bereinigen die vor dem “<samp>YYYY-MM-DD</samp>“ hochgeladen wurden.',
	'PRUNE_USERNAME'				=> 'Hochgeladen von',
	'PRUNE_USERNAME_EXP'			=> 'Nur Bilder von folgenden Benutzern bereinigen. Um Bilder von "Gäste" zu bereinigen, markiere das Kontrollkästchen über dem Benutzernamen-Feld.',

	//Log
	'LOG_CLEANUP_DELETE_FILES'		=> '%s Bilder ohne DB-Einträge wurden gelöscht.',
	'LOG_CLEANUP_DELETE_ENTRIES'		=> '%s Bilder ohne Dateien wurden gelöscht.',
	'LOG_CLEANUP_DELETE_NO_AUTHOR'		=> '%s Bilder ohne gültigem Autor wurden gelöscht.',
	'LOG_CLEANUP_COMMENT_DELETE_NO_AUTHOR'	=> '%s Kommentare ohne gültigem Autor wurden gelöscht.',

	'MOVE_TO_IMPORT'			=> 'Verschieben von Bildern ins Import Verzeichnis',
	'MOVE_TO_USER'				=> 'Wechseln zu Benutzer',
	'MOVE_TO_USER_EXP'			=> 'Bilder und Kommentare werden als diejenigen des Benutzers verschoben werden, die Du definiert hast. Wenn Keine ausgewählt wird - wird Gast verwendet.',
	'CLEAN_USER_NOT_FOUND'		=> 'Der von Ihnen ausgewählte Benutzer existiert nicht!',

	'GALLERY_CORE_NOT_FOUND'		=> 'Die phpBB Gallery Core-Erweiterung muss zuerst installiert und aktiviert werden.',
]);
