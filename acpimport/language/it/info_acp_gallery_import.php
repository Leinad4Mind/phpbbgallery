<?php
/**
 * phpBB Gallery - ACP Import Extension [Italian Translation]
 *
 * @package   phpbbgallery/acpimport
 * @author    nickvergessen
 * @author    satanasov
 * @author    Leinad4Mind
 * @copyright 2007-2012 nickvergessen, 2014- satanasov, 2018- Leinad4Mind
 * @license   GPL-2.0-only
 * @translator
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
	'ACP_IMPORT_ALBUMS'				=> 'Importa Immagini',
	'ACP_IMPORT_ALBUMS_EXPLAIN'		=> 'Da qui puoi importare in massa immagini dal file system. Prima di importare le immagini assicurati di ridimensionarle manualmente.',

	'IMPORT_ALBUM'					=> 'Album in cui importare immagini:',
	'IMPORT_DEBUG_MES'				=> '%1$s immagini importate. Rimangono ancora %2$s immagini.',
	'IMPORT_DIR_EMPTY'				=> 'La cartella %s e\' vuota. Devi caricarci le immagini per importarle.',
	'IMPORT_DIR_UNAVAILABLE'		=> 'Impossibile leggere la cartella di importazione. Verifica che la cartella esista e che phpBB possa accedervi.',
	'IMPORT_FILE_FAILED'			=> 'Impossibile importare «%s».',
	'IMPORT_FINISHED'				=> 'Tutte le %1$s immagini importate con successo.',
	'IMPORT_FINISHED_ERRORS'		=> '%1$s immagini sono state importate con successo, ma sono stati riscontrati i seguenti errori:<br /><br />',
	'IMPORT_MISSING_ALBUM'			=> 'Seleziona un album in cui importare le immagini.',
	'IMPORT_SELECT'					=> 'Scegli le immagini che vuoi importare. Le immagini importate con successo vengono cancellate. Tutte le altri immagini restano disponibili.',
	'IMPORT_SCHEMA_CREATED'			=> 'Lo schema di importazione e\' stato creato con successo, attendi mentre le immagini vengono importate.',
	'IMPORT_SCHEMA_FAILED'			=> 'Impossibile salvare l’importazione. Controlla la cartella di importazione e riprova.',
	'IMPORT_USER'					=> 'Caricate da',
	'IMPORT_USER_EXP'				=> 'Puoi aggiungere le immagini a un altro utente da qui.',
	'IMPORT_USERS_PEGA'				=> 'Carica alla galleria personale dell\'utente.',

	'IMPORT_AMBIGUOUS_FILENAME'		=> 'Più file nella cartella di importazione hanno il nome «%s». Lascia nella cartella solo il file che vuoi importare, sposta gli altri in un’altra cartella e ricarica questa pagina.',
	'IMPORT_RESUMED_COUNT'			=> 'Il vecchio registro non permette di determinare il totale precedente. Il conteggio include solo le immagini importate dalla ripresa di questo lotto.',
	'IMPORT_CHECK_STATUS'			=> 'Il database non ha confermato l’importazione. Ricarica questa pagina per verificare il lotto e riprendere in sicurezza.',
	'IMPORT_CHECKPOINT_REMAINS'		=> 'Impossibile rimuovere “%s” dalla cartella di importazione. Verifica il file prima di riprovare.',
	'IMPORT_CLEANUP_PENDING'		=> 'Alcune immagini selezionate sono già state importate. Completa prima la pulizia del lotto precedente.',
	'IMPORT_ORIGINAL_REMAINS'		=> '“%s” è già stata importata. Verifica l’originale e la foto salvata, poi ricarica questa pagina per ripetere la pulizia.',
	'IMPORT_REJECTED_REMAINS'		=> 'Impossibile rimuovere la copia rifiutata “%2$s” di “%1$s” dalla cartella di caricamento. Verifica il file e i permessi, poi ricarica questa pagina.',
	'IMPORT_RETRY_CLEANUP'			=> 'Riprova la pulizia del lotto %s',
	'IMPORT_IN_PROGRESS'			=> 'Questo lotto di immagini è già in fase di importazione.',
	'MISSING_IMPORT_SCHEMA'			=> 'Lo schema di importazione specificato (%s) non e\' stato trovato.',

	'NO_FILE_SELECTED'				=> 'Devi selezionare almeno un file.',

	'GALLERY_CORE_NOT_FOUND'		=> 'L\'estensione phpBB Gallery Core deve essere prima installata e abilitata.',
]);
