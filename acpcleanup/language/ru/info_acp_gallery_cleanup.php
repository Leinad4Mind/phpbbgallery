<?php
/**
 * phpBB Gallery - ACP CleanUp Extension [Russian Translation]
 *
 * @package   phpbbgallery/acpcleanup
 * @author    nickvergessen
 * @author    satanasov
 * @author    Leinad4Mind
 * @copyright 2007-2012 nickvergessen, 2014- satanasov, 2018- Leinad4Mind
 * @license   GPL-2.0-only
 * @translator Eduard Schlak <https://translations.schlak.info>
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
	'ACP_GALLERY_CLEANUP'			=> 'Очистить галерею',

	'ACP_GALLERY_CLEANUP_EXPLAIN'	=> 'Здесь вы можете удалить некоторые остатки. Незавершённые загрузки удаляются только при удалении всей личной галереи.',

	'CLEAN_AUTHORS_DONE'			=> 'Изображения без действительного автора удалены',
	'CLEAN_CHANGED'					=> 'Автор изменён на «%s».',
	'CLEAN_COMMENTS_DONE'			=> 'Комментарии без действительного автора удалены',
	'CLEAN_ENTRIES_DONE'			=> 'Файлы без записи в Базе данных удалены',
	'CLEAN_ENTRIES_MOVED'			=> 'Файлы перемещены в папку импорта.',
	'CLEAN_ENTRIES_FAILED'			=> 'Не удалось обработать некоторые файлы. Их оригиналы сохранены. Перед повторной попыткой проверьте исходную папку и папку импорта.',
	'CLEAN_GALLERY'					=> 'Чистить галерею',
	'CLEAN_GALLERY_ABORT'			=> 'Отменить очистку!',
	'CLEAN_NO_ACTION'				=> 'Нет подходящих записей. Проверьте выбор и повторите поиск.',
	'CLEAN_PERSONALS_DONE'			=> 'Личные альбомы без действительного владельца удалены',
	'CLEAN_PERSONALS_BAD_DONE'		=> 'Личные альбомы выбранных пользователей удаленны',
	'CLEAN_PRUNE_DONE'				=> 'Изображения успешно очищены',
	'CLEAN_PRUNE_NO_PATTERN'		=> 'Нет поискового шаблона',
	'CLEAN_RECOVERY_IMPORT'			=> 'В папке импорта не удалось удалить «%1$s» после создания резервной копии «%2$s». Проверьте оба имени перед импортом.',
	'CLEAN_RECOVERY_SOURCE'			=> 'В исходной папке не удалось удалить «%2$s» после восстановления «%1$s». Оба имени могут указывать на один и тот же файл.',
	'CLEAN_SOURCE_CHANGED'			=> 'Исходный файл изменился или исчез при перемещении. Проверьте обе папки на наличие файлов и копий с именами recovered-*. Если имя файла в папке импорта всё ещё совпадает с именем исходного файла, переименуйте файл в папке импорта перед повторной попыткой.',
	'CLEAN_SOURCE_UNAVAILABLE'		=> 'Исходная папка галереи недоступна. Перед повторной попыткой убедитесь, что папка существует и доступна для чтения.',
	'CLEAN_SOURCES_DONE'			=> 'Изображения без файла удалены',

	'CONFIRM_CLEAN'					=> 'Это действие не может быть отменено!',
	'CONFIRM_CLEAN_AUTHORS'			=> 'Удалить изображения без действительного автора?',
	'CONFIRM_CLEAN_COMMENTS'		=> 'Удалить комментарии без действительного автора?',
	'CONFIRM_CLEAN_ENTRIES'			=> 'Файлы без записей в БД удалить?',
	'CONFIRM_MOVE_ENTRIES'			=> 'Переместить выбранные файлы в папку импорта? Существующие файлы будут сохранены.',
	'CONFIRM_CLEAN_PERSONALS'		=> 'Удалить личные альбомы без действительных владельцев?<br /><strong>» %s</strong>',
	'CONFIRM_CLEAN_PERSONALS_BAD'	=> 'Удалить личные альбомы выбранных пользователей?<br /><strong>» %s</strong>',
	'CONFIRM_CLEAN_SOURCES'			=> 'Изображения без файла удалить?',
	'CONFIRM_PRUNE'					=> 'Все изображения, имеющие следующие условия, удалить:<br /><br />%s<br />',

	'PRUNE'							=> 'Очистить',
	'PRUNE_ALBUMS'					=> 'Очистить альбомы',
	'PRUNE_CHECK_OPTION'			=> 'Включите эту опцию, если вы хотите, чтобы очистить изображения',
	'PRUNE_COMMENTS'				=> 'Менее чем x комментарий',
	'PRUNE_PATTERN_ALBUM_ID'		=> 'Изображение находится в одном из следующих альбомов:<br />&raquo; <strong>%s</strong>',
	'PRUNE_PATTERN_COMMENTS'		=> 'Изображение имеет меньше, чем <strong>%d</strong> комментарий',
	'PRUNE_PATTERN_RATES'			=> 'Изображение имеет меньше, чем <strong>%d</strong> отзывов',
	'PRUNE_PATTERN_RATE_AVG'		=> 'Изображение имеет среднюю оценку меньше, чем <strong>%s</strong>.',
	'PRUNE_PATTERN_TIME'			=> 'Изображение было через “<strong>%s</strong>“ загружено',
	'PRUNE_PATTERN_USER_ID'			=> 'Изображение было загружено одним из следующих пользователей:<br />&raquo; <strong>%s</strong>',
	'PRUNE_RATINGS'					=> 'Менее, чем x оценок',
	'PRUNE_RATING_AVG'				=> 'Средняя оценка ниже, чем',
	'PRUNE_RATING_AVG_EXP'			=> 'Будут очищены только изображения, со средней оценкой менее, чем “<samp>x.yz</samp>“.',
	'PRUNE_TIME'					=> 'Загружено перед',
	'PRUNE_TIME_EXP'				=> 'Очистить только изображения, которые были загружены перед “<samp>ГГГГ-ММ-ДД</samp>“',
	'PRUNE_USERNAME'				=> 'Загружено пользователем',
	'PRUNE_USERNAME_EXP'			=> 'Только изображения следующих пользователей очистить. Чтобы очистить изображения "гостей", установите флажок над полем имени пользователя',

	//Log
	'LOG_CLEANUP_DELETE_FILES'	    => '%s Изображения без БД записей были удалены',
	'LOG_CLEANUP_DELETE_ENTRIES'	=> '%s Изображения без файлов были удалены',
	'LOG_CLEANUP_DELETE_NO_AUTHOR'	=> '%s Изображения без действительных авторов были удалены',
	'LOG_CLEANUP_COMMENT_DELETE_NO_AUTHOR'	=> '%s Комментарии без действительных авторов были удалены',

	'MOVE_TO_IMPORT'	=> 'Переместить изображения в папку импорта',
	'MOVE_TO_USER'		=> 'Передать пользователю',
	'MOVE_TO_USER_EXP'	=> 'Изображения и комментарии будут переданы выбранному пользователю. Если пользователь не выбран, автором будет указан гость.',
	'CLEAN_USER_NOT_FOUND'	=> 'Выбранный пользователь не существует!',

	'GALLERY_CORE_NOT_FOUND'		=> 'Сначала необходимо установить и включить расширение phpBB Gallery Core.',
]);
