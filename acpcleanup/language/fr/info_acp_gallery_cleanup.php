<?php
/**
 * phpBB Gallery - ACP CleanUp Extension [French Translation]
 *
 * @package   phpbbgallery/acpcleanup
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
	'ACP_GALLERY_CLEANUP'				=> 'Nettoyage de la galerie',

	'ACP_GALLERY_CLEANUP_EXPLAIN'	=> 'Ici vous pouvez nettoyer la Galerie. Les envois inachevés sont ignorés, sauf lors de la suppression de toute la galerie personnelle.',

	'CLEAN_AUTHORS_DONE'			=> 'Images sans auteur valide effacées.',
	'CLEAN_CHANGED'					=> 'Auteur changé en « %s ».',
	'CLEAN_COMMENTS_DONE'			=> 'Commentaires sans auteur valide effacés.',
	'CLEAN_COPY_REMAINS'			=> 'Impossible de supprimer la copie « %s » dans le dossier d’importation. Elle peut être incomplète. Vérifiez-la avant d’importer ou de réessayer le déplacement.',
	'CLEAN_ENTRIES_DONE'			=> 'Fichiers sans entrées de la base de données effacés.',
	'CLEAN_ENTRIES_MOVED'			=> 'Fichiers déplacés dans le dossier d’importation.',
	'CLEAN_ENTRIES_FAILED'			=> 'Certains fichiers n’ont pas pu être traités. Leurs originaux ont été conservés. Vérifiez les dossiers source et d’importation avant de réessayer.',
	'CLEAN_GALLERY'					=> 'Nettoyer la Galerie',
	'CLEAN_GALLERY_ABORT'			=> 'Nettoyage interrompu!',
	'CLEAN_NO_ACTION'				=> 'Aucun élément correspondant n’a été trouvé. Vérifiez la sélection et relancez la recherche.',
	'CLEAN_PERSONALS_DONE'			=> 'Albums personnels sans propriétaire valide supprimés.',
	'CLEAN_PERSONALS_BAD_DONE'		=> 'Albums personnels des utilisateurs sélectionnés effacés.',
	'CLEAN_PRUNE_DONE'				=> 'Images délestées avec succès.',
	'CLEAN_PRUNE_NO_PATTERN'		=> 'Aucun critère de recherche.',
	'CLEAN_RECOVERY_IMPORT'			=> 'Dans le dossier d’importation, impossible de supprimer « %1$s » après la création de la copie de récupération « %2$s ». Vérifiez les deux noms avant l’importation.',
	'CLEAN_RECOVERY_SOURCE'			=> 'Dans le dossier source, impossible de supprimer « %2$s » après la restauration de « %1$s ». Les deux noms peuvent désigner le même fichier.',
	'CLEAN_SOURCE_CHANGED'			=> 'Un fichier source a changé ou disparu pendant le déplacement. Vérifiez les deux dossiers pour retrouver les fichiers et les copies nommées recovered-*. Si un fichier à importer porte encore le même nom qu’une source, renommez le fichier à importer avant de réessayer.',
	'CLEAN_SOURCE_UNAVAILABLE'		=> 'Le dossier source de la galerie est indisponible. Vérifiez qu’il existe et qu’il est accessible en lecture avant de réessayer.',
	'CLEAN_SOURCES_DONE'			=> 'Images sans fichier supprimées.',

	'CONFIRM_CLEAN'					=> 'Cette étape ne peut être annulée!',
	'CONFIRM_CLEAN_AUTHORS'			=> 'Supprimer les images sans auteur valide?',
	'CONFIRM_CLEAN_COMMENTS'		=> 'Supprimer les commentaires sans auteur valide?',
	'CONFIRM_CLEAN_ENTRIES'			=> 'Supprimer les fichiers sans entrées de la base de données?',
	'CONFIRM_MOVE_ENTRIES'			=> 'Déplacer les fichiers sélectionnés dans le dossier d’importation ? Les fichiers existants seront conservés.',
	'CONFIRM_CLEAN_PERSONALS'		=> 'Supprimer les albums personnels sans propriétaire valide?<br /><strong>» %s</strong>',
	'CONFIRM_CLEAN_PERSONALS_BAD'	=> 'Supprimer les albums personnels des utilisateurs sélectionnés?<br /><strong>» %s</strong>',
	'CONFIRM_CLEAN_SOURCES'			=> 'Supprimer les images sans fichier ?',
	'CONFIRM_PRUNE'					=> 'Supprimer toutes les images, qui ont les conditions suivantes:<br /><br />%s<br />',

	'PRUNE'							=> 'Délester',
	'PRUNE_ALBUMS'					=> 'Délester les albums',
	'PRUNE_CHECK_OPTION'			=> 'Utiliser cette option.',
	'PRUNE_COMMENTS'				=> 'Moins de x commentaires',
	'PRUNE_PATTERN_ALBUM_ID'		=> 'L’image est dans l’un des albums suivants:<br />&raquo; <strong>%s</strong>',
	'PRUNE_PATTERN_COMMENTS'		=> 'L’image a au moins <strong>%d</strong> commentaires.',
	'PRUNE_PATTERN_RATES'			=> 'L’image a au moins <strong>%d</strong> notes.',
	'PRUNE_PATTERN_RATE_AVG'		=> 'L’image a une note moyenne, inférieure à <strong>%s</strong>.',
	'PRUNE_PATTERN_TIME'			=> 'L’image a été chargée avant le « <strong>%s</strong> ».',
	'PRUNE_PATTERN_USER_ID'			=> 'L’image a été chargée par l’un des utilisateurs suivants:<br />&raquo; <strong>%s</strong>',
	'PRUNE_RATINGS'					=> 'Moins de x notes',
	'PRUNE_RATING_AVG'				=> 'Note moyenne inférieure à',
	'PRUNE_RATING_AVG_EXP'			=> 'Délester seulement les images avec une note moyenne inférieure à “<samp>x.yz</samp>“.',
	'PRUNE_TIME'					=> 'Chargées avant',
	'PRUNE_TIME_EXP'				=> 'Délester seulement les images qui ont été chargées avant le “<samp>YYYY-MM-DD</samp>“.',
	'PRUNE_USERNAME'				=> 'Chargées par',
	'PRUNE_USERNAME_EXP'			=> 'Délester seulement les images de certains utilisateurs. Pour délester les images des « invités », cochez la case en-dessous de la zone de saisie.',

	//Log
	'LOG_CLEANUP_DELETE_FILES'		=> '%s images sans entrées de la base de données ont été effacées.',
	'LOG_CLEANUP_DELETE_ENTRIES'	=> '%s images sans fichiers ont été effacées.',
	'LOG_CLEANUP_DELETE_NO_AUTHOR'	=> '%s images sans auteurs valide ont été effacées.',
	'LOG_CLEANUP_COMMENT_DELETE_NO_AUTHOR'	=> '%s commentaires sans auteurs valide ont été effacées.',

	'MOVE_TO_IMPORT'	=> 'Déplacer les images dans le dossier d’importation',
	'MOVE_TO_USER'		=> 'Attribuer à l’utilisateur',
	'MOVE_TO_USER_EXP'	=> 'Les images et les commentaires seront attribués à l’utilisateur que vous avez défini. Si aucun n’est sélectionné - “Anonyme“ sera utilisé.',
	'CLEAN_USER_NOT_FOUND'	=> 'L’utilisateur sélectionné n’existe pas!',

	'GALLERY_CORE_NOT_FOUND'		=> 'L’extension phpBB Gallery Core doit d’abord être installée et activée.',
]);
