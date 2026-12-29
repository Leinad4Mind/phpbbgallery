<?php
/**
 * phpBB Gallery - ACP CleanUp Extension [Bulgarian Translation]
 *
 * @package   phpbbgallery/acpcleanup
 * @author    nickvergessen
 * @author    satanasov
 * @author    Leinad4Mind
 * @copyright 2007-2012 nickvergessen, 2014- satanasov, 2018- Leinad4Mind
 * @license   GPL-2.0-only
 * @translator Lucifer <https://www.anavaro.com>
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
	'ACP_GALLERY_CLEANUP'			=> 'Почистване на галерия',
	'ACP_GALLERY_CLEANUP_EXPLAIN'	=> 'Тук можете да изтриете малко останки. Незавършените качвания се премахват само при изтриване на цялата лична галерия.',

	'CLEAN_AUTHORS_DONE'			=> 'Изображения без валиден автор са изтрити.',
	'CLEAN_CHANGED'					=> 'Авторът е променен на „%s“.',
	'CLEAN_COMMENTS_DONE'			=> 'Коментари без валиден автор - изтрити.',
	'CLEAN_ENTRIES_DONE'			=> 'Файлове без DB редове - изтрити.',
	'CLEAN_ENTRIES_MOVED'			=> 'Файловете са преместени в папката за импортиране.',
	'CLEAN_ENTRIES_FAILED'			=> 'Някои файлове не бяха обработени. Оригиналите им са запазени. Проверете папката с оригиналите и папката за импортиране, преди да опитате отново.',
	'CLEAN_GALLERY'					=> 'Изчисти галерия',
	'CLEAN_GALLERY_ABORT'			=> 'Прекрати почистване!',
	'CLEAN_NO_ACTION'				=> 'Не са намерени подходящи записи. Проверете избора си и сканирайте отново.',
	'CLEAN_PERSONALS_DONE'			=> 'Лични албуми без валиден собственик - изтрити!',
	'CLEAN_PERSONALS_BAD_DONE'		=> 'Лични албуми от избраните потребители - изтрити.',
	'CLEAN_PRUNE_DONE'				=> 'Успешно прочеистени изображения.',
	'CLEAN_PRUNE_NO_PATTERN'		=> 'Няма задедн параметър за търсене.',
	'CLEAN_RECOVERY_IMPORT'			=> 'В папката за импортиране „%1$s“ не можа да бъде изтрит след създаването на резервното копие „%2$s“. Проверете двете имена преди импортиране.',
	'CLEAN_RECOVERY_SOURCE'			=> 'В изходната папка „%2$s“ не можа да бъде изтрит след възстановяването на „%1$s“. Двете имена може да сочат към един и същ файл.',
	'CLEAN_SOURCE_CHANGED'			=> 'Изходен файл е променен или изчезнал при преместването. Проверете двете папки за файловете и за копия с имена recovered-*. Ако файл за импортиране все още носи същото име като изходен файл, преименувайте файла за импортиране, преди да опитате отново.',
	'CLEAN_SOURCE_UNAVAILABLE'		=> 'Папката с оригиналите на галерията не е достъпна. Проверете дали съществува и дали може да се чете, преди да опитате отново.',
	'CLEAN_SOURCES_DONE'			=> 'Изображения без файлове - изтрити!',

	'CONFIRM_CLEAN'					=> 'Тази стъпка не може да сърне на зад!',
	'CONFIRM_CLEAN_AUTHORS'			=> 'Изтрий изображения без валиден автор?',
	'CONFIRM_CLEAN_COMMENTS'		=> 'Изтрий коментари без валиден автор?',
	'CONFIRM_CLEAN_ENTRIES'			=> 'Изтрий файлове без запис в базата?',
	'CONFIRM_MOVE_ENTRIES'			=> 'Преместване на избраните файлове в папката за импортиране? Съществуващите файлове ще бъдат запазени.',
	'CONFIRM_CLEAN_PERSONALS'		=> 'Изтрий лични албуми без валиден соственик?<br /><strong>» %s</strong>',
	'CONFIRM_CLEAN_PERSONALS_BAD'	=> 'Изтрий личните албуми от избран потребител?<br /><strong>» %s</strong>',
	'CONFIRM_CLEAN_SOURCES'			=> 'Изтрий изображения без валиден фаил?',
	'CONFIRM_PRUNE'					=> 'Изтрий всички изборажения отговарящи на следните условия:<br /><br />%s<br />',

	'PRUNE'							=> 'Прочисти',
	'PRUNE_ALBUMS'					=> 'Прочисти албум',
	'PRUNE_CHECK_OPTION'			=> 'Избери тази опция, докато прочистваш изображенията.',
	'PRUNE_COMMENTS'				=> 'По-малко от х коментара',
	'PRUNE_PATTERN_ALBUM_ID'		=> 'Изображението е в един от следните албуми:<br />&raquo; <strong>%s</strong>',
	'PRUNE_PATTERN_COMMENTS'		=> 'Изображението има по-малко от <strong>%d</strong> коментара.',
	'PRUNE_PATTERN_RATES'			=> 'Изображението е оценено по-малко от <strong>%d</strong> пъти.',
	'PRUNE_PATTERN_RATE_AVG'		=> 'Средната оценка за изображението е по-малко от <strong>%s</strong>.',
	'PRUNE_PATTERN_TIME'			=> 'Изображението е качено преди “<strong>%s</strong>“.',
	'PRUNE_PATTERN_USER_ID'			=> 'Изображението е качено от един следните потребители:<br />&raquo; <strong>%s</strong>',
	'PRUNE_RATINGS'					=> 'По-малко от х оценки',
	'PRUNE_RATING_AVG'				=> 'Средна оценка по-ниска от',
	'PRUNE_RATING_AVG_EXP'			=> 'Премахни само изображения със средна оценка по-малка от “<samp>x.yz</samp>“.',
	'PRUNE_TIME'					=> 'Качени преди',
	'PRUNE_TIME_EXP'				=> 'Премахни изображения качени преди “<samp>YYYY-MM-DD</samp>“.',
	'PRUNE_USERNAME'				=> 'Качени от',
	'PRUNE_USERNAME_EXP'			=> 'Премахни изображения само от отделни потребители. За да премахнете изображения от "Гости" - изберете отметката от долу.',

	//Log
	'LOG_CLEANUP_DELETE_FILES'		=> 'Премахнати %s изображения без редове в базата.',
	'LOG_CLEANUP_DELETE_ENTRIES'	=> 'Премахнати %s изображения без файлове.',
	'LOG_CLEANUP_DELETE_NO_AUTHOR'	=> 'Премахнати %s изображения без валиден автор.',
	'LOG_CLEANUP_COMMENT_DELETE_NO_AUTHOR'	=> 'Премахнати %s коментара без валиден автор.',

	'MOVE_TO_IMPORT'	=> 'Премести избораженията в Import директорията',
	'MOVE_TO_USER'		=> 'Премести при потребител',
	'MOVE_TO_USER_EXP'	=> 'Изображенията и коментарите ще бъдат преместеи като такива на посочения потребител. Ако не посочите потребител - Гост е зададен по-подразбиране',
	'CLEAN_USER_NOT_FOUND'	=> 'Желаният от вас потребител не е открит!',

	'GALLERY_CORE_NOT_FOUND'		=> 'Първо трябва да бъде инсталирано и активирано разширението phpBB Gallery Core.',
]);
