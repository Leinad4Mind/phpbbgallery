<?php
/**
 * phpBB Gallery - ACP Import Extension [French Translation]
 *
 * @package   phpbbgallery/acpimport
 * @author    nickvergessen
 * @author    satanasov
 * @author    Leinad4Mind
 * @copyright 2007-2012 nickvergessen, 2014- satanasov, 2018- Leinad4Mind
 * @license   GPL-2.0-only
 * @translator pokyto (aka le.poke) <https://www.lestontonsfraggers.com>, inspired by darky <https://www.foruminfopc.fr/> and the phpBB-fr.com Team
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
	'ACP_IMPORT_ALBUMS'				=> 'Importer des images',
	'ACP_IMPORT_ALBUMS_EXPLAIN'		=> 'Vous pouvez importer ici des images à partir du système de fichier. Avant d’importer des images, n’oubliez pas de les redimensionner manuellement.',

	'IMPORT_ALBUM'					=> 'Importer les images de l’album:',
	'IMPORT_DEBUG_MES'				=> '%1$s images importées. Il y a encore %2$s images restantes.',
	'IMPORT_DIR_EMPTY'				=> 'Le dossier %s est vide. Vous devez charger des images, avant de pouvoir les importer.',
	'IMPORT_DIR_UNAVAILABLE'		=> 'Impossible de lire le dossier d’importation. Vérifiez que le dossier existe et que phpBB peut y accéder.',
	'IMPORT_FILE_FAILED'			=> 'Impossible d’importer « %s ».',
	'IMPORT_FINISHED'				=> 'Les %1$s images ont été importées avec succès.',
	'IMPORT_FINISHED_ERRORS'		=> 'Les %1$s images ont été importées avec succès, mais les erreurs suivantes se sont produites :<br /><br />',
	'IMPORT_MISSING_ALBUM'			=> 'Merci de sélectionner l’album où les images seront importées.',
	'IMPORT_SELECT'					=> 'Choisissez les images que vous souhaitez importer. Les images chargées avec succès sont supprimées. Toutes les autres images sont encore disponibles.',
	'IMPORT_SCHEMA_CREATED'			=> 'Le schéma d’importation a été créé avec succès. Merci de patienter pendant que les images sont importées.',
	'IMPORT_SCHEMA_FAILED'			=> 'Impossible d’enregistrer l’importation. Vérifiez le dossier d’importation et réessayez.',
	'IMPORT_USER'					=> 'Chargées par',
	'IMPORT_USER_EXP'				=> 'Vous pouvez charger des images d’un autre utilisateur.',
	'IMPORT_USERS_PEGA'				=> 'Charger pour les utilisateurs de la galerie personnelle.',

	'IMPORT_AMBIGUOUS_FILENAME'		=> 'Plusieurs fichiers du dossier d’importation portent le nom « %s ». Déplacez les autres fichiers portant ce nom dans un autre dossier en ne gardant que celui à importer, puis rechargez cette page.',
	'IMPORT_RESUMED_COUNT'			=> 'L’ancien journal ne permet pas de déterminer le total précédent. Seules les images importées depuis la reprise de ce lot sont comptées.',
	'IMPORT_CHECK_STATUS'			=> 'La base de données n’a pas confirmé l’importation. Rechargez cette page pour vérifier le lot et reprendre l’importation en toute sécurité.',
	'IMPORT_CHECKPOINT_REMAINS'		=> 'Impossible de supprimer « %s » du dossier d’importation. Vérifiez ce fichier avant de réessayer.',
	'IMPORT_CLEANUP_PENDING'		=> 'Certaines images sélectionnées ont déjà été importées. Terminez d’abord le nettoyage du lot précédent.',
	'IMPORT_ORIGINAL_REMAINS'		=> '« %s » a déjà été importée. Vérifiez l’original et la photo enregistrée, puis rechargez cette page pour relancer le nettoyage.',
	'IMPORT_REJECTED_REMAINS'		=> 'Impossible de supprimer la copie rejetée « %2$s » de « %1$s » du dossier de téléversement. Vérifiez le fichier et les permissions, puis rechargez cette page.',
	'IMPORT_RETRY_CLEANUP'			=> 'Relancer le nettoyage du lot %s',
	'IMPORT_IN_PROGRESS'			=> 'Ce lot d’importation est déjà en cours de traitement.',
	'MISSING_IMPORT_SCHEMA'			=> 'Le schéma d’importation spécifié (%s) n’a pas pu être trouvé.',

	'NO_FILE_SELECTED'				=> 'Vous devez sélectionner au moins un fichier.',

	'GALLERY_CORE_NOT_FOUND'		=> 'L’extension phpBB Gallery Core doit d’abord être installée et activée.',
]);
