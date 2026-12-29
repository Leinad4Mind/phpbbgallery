<?php
/**
 * phpBB Gallery - ACP Import Extension
 *
 * @package   phpbbgallery/acpimport
 * @author    nickvergessen
 * @author    satanasov
 * @author    Leinad4Mind
 * @copyright 2007-2012 nickvergessen, 2014- satanasov, 2018- Leinad4Mind
 * @license   GPL-2.0-only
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
	'ACP_IMPORT_ALBUMS'				=> 'Import Images',
	'ACP_IMPORT_ALBUMS_EXPLAIN'		=> 'Here you can bulk import images from the file system. Before importing images, please be sure to resize them by hand.',

	'IMPORT_ALBUM'					=> 'Album to import images to:',
	'IMPORT_DEBUG_MES'				=> '%1$s images imported. There are still %2$s images remaining.',
	'IMPORT_DIR_EMPTY'				=> 'The folder %s is empty. You need to upload the images, before you can import them.',
	'IMPORT_DIR_UNAVAILABLE'		=> 'Could not read the import directory. Check that the folder exists and that phpBB can access it.',
	'IMPORT_FILE_FAILED'			=> 'Could not import “%s”.',
	'IMPORT_FINISHED'				=> 'All %1$s images successful imported.',
	'IMPORT_FINISHED_ERRORS'		=> [
		1 => '%1$d image imported. Some files could not be imported.<br /><br />',
		2 => '%1$d images imported. Some files could not be imported.<br /><br />',
	],
	'IMPORT_MISSING_ALBUM'			=> 'Please select an album to import the images into.',
	'IMPORT_SELECT'					=> 'Choose the images which you want to import. Successful uploaded images are deleted. All other images are still available.',
	'IMPORT_SCHEMA_CREATED'			=> 'The import-schema was successfully created, please wait while the images get imported.',
	'IMPORT_SCHEMA_FAILED'			=> 'Could not save the import. Check the import directory and try again.',
	'IMPORT_USER'					=> 'Uploaded by',
	'IMPORT_USER_EXP'				=> 'You can add the images to another user here.',
	'IMPORT_USERS_PEGA'				=> 'Upload to users personal gallery.',

	'IMPORT_AMBIGUOUS_FILENAME'		=> 'Several files in the import folder have the name “%s”. Move all but the file you want to another folder, then reload this page.',
	'IMPORT_RESUMED_COUNT'			=> 'The old log cannot establish the previous total. The count includes only images imported since this batch resumed.',
	'IMPORT_CHECK_STATUS'			=> 'The database did not confirm the import. Reload this page to check the batch and resume safely.',
	'IMPORT_CHECKPOINT_REMAINS'		=> 'The import could not remove “%s” from the import folder. Check this file before trying again.',
	'IMPORT_CLEANUP_PENDING'		=> 'Some selected images are already imported. Finish cleaning up the previous batch first.',
	'IMPORT_ORIGINAL_REMAINS'		=> '“%s” was already imported. Check the original and the saved photo, then reload this page to retry cleanup.',
	'IMPORT_REJECTED_REMAINS'		=> 'Could not remove the rejected copy “%2$s” of “%1$s” from the upload folder. Check the file and permissions, then reload this page.',
	'IMPORT_RETRY_CLEANUP'			=> 'Retry cleanup for batch %s',
	'IMPORT_IN_PROGRESS'			=> 'This import batch is already being processed.',
	'MISSING_IMPORT_SCHEMA'			=> 'The specified import-schema (%s) could not be found.',

	'NO_FILE_SELECTED'				=> 'You need to select at least one file.',

	'GALLERY_CORE_NOT_FOUND'		=> 'phpBB Gallery Core extension must be installed and enabled first.',
]);
