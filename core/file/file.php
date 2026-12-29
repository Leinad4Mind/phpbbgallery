<?php
/**
 * phpBB Gallery - Core Extension
 *
 * @package   phpbbgallery/core
 * @author    nickvergessen
 * @author    satanasov
 * @author    Leinad4Mind
 * @copyright 2014 nickvergessen, 2014- satanasov, 2018- Leinad4Mind
 * @license   GPL-2.0-only
 */

namespace phpbbgallery\core\file;

/**
 * A little class for all the actions that the gallery does on images.
*
* resize, rotate, watermark, crete thumbnail, write to hdd, send to browser
 *
 * @property \phpbbgallery\core\url url
 * @property \phpbb\request\request request
 */
class file
{
	const THUMBNAIL_INFO_HEIGHT = 16;
	const GDLIB1 = 1;
	const GDLIB2 = 2;

	public $chmod = 0644;

	public $errors = array();
	private $browser_cache = true;
	private $last_modified = 0;

	public $gd_version = 0;

	/** @var \phpbbgallery\core\config */
	public $gallery_config;

	public $image;
	public $image_content_type;
	public $image_name = '';
	public $image_quality = 100;
	public $image_size = array();
	public $image_source = '';
	public $image_type;

	public $max_file_size = 0;
	public $max_height = 0;
	public $max_width = 0;

	public $resized = false;
	public $rotated = false;

	public $thumb_height = 0;
	public $thumb_width = 0;

	public $watermark;
	public $watermark_size = array();
	public $watermark_source = '';
	public $watermarked = false;

	/**
	 * Constructor - init some basic stuff
	 *
	 * @param \phpbb\request\request $request
	 * @param \phpbbgallery\core\url $url
	 * @param \phpbbgallery\core\config $gallery_config
	 * @param int $gd_version
	 */
	public function __construct(\phpbb\request\request $request, \phpbbgallery\core\url $url, \phpbbgallery\core\config $gallery_config, $gd_version)
	{
		$this->request = $request;
		$this->url = $url;
		$this->gallery_config = $gallery_config;
		$this->gd_version = $gd_version;
	}

	public function set_image_options($max_file_size, $max_height, $max_width)
	{
		$this->max_file_size = $max_file_size;
		$this->max_height = $max_height;
		$this->max_width = $max_width;
	}

	public function set_image_data($source = '', $name = '', $size = 0, $force_empty_image = false)
	{
		if ($source)
		{
			$this->image_source = $source;
		}
		if ($name)
		{
			$this->image_name = $name;
		}
		if ($size)
		{
			$this->image_size['file'] = $size;
		}
		if ($force_empty_image)
		{
			$this->errors = array();
			$this->image = null;
			$this->watermarked = false;
			$this->rotated = false;
			$this->resized = false;
		}
	}

	/**
	 * Map an on-disk filename to an ACP option. phpBB trims and normalises
	 * submitted text. A hex key cannot collide with a name containing a dot.
	 * Keep the disambiguating suffix out of imported photo titles.
	 */
	static public function filename_option($file)
	{
		$text = mb_check_encoding($file, 'UTF-8') ? $file : mb_convert_encoding($file, 'UTF-8', 'Windows-1252');
		$text = trim(utf8_normalize_nfc($text));
		$name = utf8_htmlspecialchars($text);
		$stable = $text === $file && !preg_match('/[\r\n]|\xEF\xBB\xBF/', $file);

		return array(
			'key'	=> $stable ? $name : bin2hex($file),
			'label'	=> $stable ? $name : $name . ' [' . rawurlencode($file) . ']',
			'name'	=> $name,
		);
	}

	/**
	 * Get image mimetype by filename
	 *
	 * Only use this, if the image is secure. As we created all these images, they should be...
	 * @param $filename
	 * @return string
	 */
	static public function mimetype_by_filename($filename)
	{
		switch (utf8_substr(strtolower($filename), -4))
		{
			case '.png':
				return 'image/png';
			break;
			case '.gif':
				return 'image/gif';
			break;
			case 'jpeg':
			case '.jpg':
				return 'image/jpeg';
			break;
			case 'webp':
				return 'image/webp';
			break;
		}

		return '';
	}

	static public function extension_by_filename($filename)
	{
		switch (utf8_substr(strtolower($filename), -4))
		{
			case '.png':
				return 'png';
			break;
			case '.gif':
				return 'gif';
			break;
			case 'jpeg':
			case '.jpg':
				return 'jpg';
			break;
			case 'webp':
				return 'webp';
			break;
		}

		return '';
	}

	/**
	 * Read image
	 * @param bool $force_filesize
	 * @return bool
	 */
	public function read_image($force_filesize = false)
	{
		if (!file_exists($this->image_source))
		{
			return false;
		}

		switch (utf8_substr(strtolower($this->image_source), -4))
		{
			case '.png':
				$this->image_type = 'png';
				$this->image = @imagecreatefrompng($this->image_source);
				if (!$this->image)
				{
					return false;
				}
				imagealphablending($this->image, true); // Set alpha blending on ...
				imagesavealpha($this->image, true); // ... and save alpha blending!
			break;
			case 'webp':
				$this->image_type = 'webp';
				$this->image = @imagecreatefromwebp($this->image_source);
			break;
			case '.gif':
				$this->image_type = 'gif';
				$this->image = @imagecreatefromgif($this->image_source);
			break;
			default:
				$this->image_type = 'jpeg';
				$this->image = @imagecreatefromjpeg($this->image_source);
			break;
		}

		if (!$this->image)
		{
			return false;
		}

		$file_size = 0;
		if (isset($this->image_size['file']))
		{
			$file_size = $this->image_size['file'];
		}
		else if ($force_filesize)
		{
			$file_size = @filesize($this->image_source);
		}

		$image_size = getimagesize($this->image_source);

		$this->image_size['file'] = $file_size;
		$this->image_size['width'] = $image_size[0];
		$this->image_size['height'] = $image_size[1];

		$this->image_content_type = $image_size['mime'];
		return true;
	}

	/**
	 * Write image to disk
	 * @param $destination
	 * @param int $quality
	 * @param bool $destroy_image
	 * @return bool
	 */
	public function write_image($destination, $quality = -1, $destroy_image = false)
	{
		if (!$this->image)
		{
			return false;
		}
		$written = false;
		if ($quality == -1)
		{
			$quality = $this->gallery_config->get('jpg_quality');
		}
		switch ($this->image_type)
		{
			case 'jpeg':
				$written = @imagejpeg($this->image, $destination, $quality);
			break;
			case 'png':
				$written = @imagepng($this->image, $destination);
			break;
			case 'webp':
				$written = @imagewebp($this->image, $destination);
			break;
			case 'gif':
				$written = @imagegif($this->image, $destination);
			break;
		}
		if ($written)
		{
			@chmod($destination, $this->chmod);
		}

		if ($destroy_image)
		{
			imagedestroy($this->image);
			$this->image = null;
		}
		return $written;
	}

	/**
	 * Reserve an exclusive sibling. tempnam() may silently fall back to another
	 * volume and comparing directory spellings is unreliable on Windows.
	 */
	private function temporary_file()
	{
		$path = dirname($this->image_source) . DIRECTORY_SEPARATOR . 'gallery-' . bin2hex(random_bytes(12)) . '.tmp';
		$handle = @fopen($path, 'xb');
		if (!$handle)
		{
			return false;
		}
		fclose($handle);
		return $path;
	}

	/** A staged copy of a read-only photo can also be read-only on Windows. */
	private function discard_staged_file($file)
	{
		if (!@unlink($file) && DIRECTORY_SEPARATOR === '\\' && @chmod($file, 0644))
		{
			@unlink($file);
		}
	}

	/** Encode and verify before replacing the original or starting a database transaction. */
	private function stage_image($quality, $max_bytes, &$size, &$error)
	{
		$error = 'NO_WRITE_ACCESS';
		$tmp = $this->temporary_file();
		if ($tmp === false)
		{
			return false;
		}

		try
		{
			if (!$this->write_image($tmp, $quality, true))
			{
				return false;
			}
			clearstatcache(true, $tmp);
			$size = @filesize($tmp);
			$info = @getimagesize($tmp);
			if (!$size || !$info || $info[0] != $this->image_size['width'] || $info[1] != $this->image_size['height'])
			{
				$error = 'INVALID_IMAGE';
				return false;
			}
			if ($max_bytes && $size > $max_bytes)
			{
				$error = 'BAD_UPLOAD_FILE_SIZE';
				return false;
			}
			$mode = @fileperms($this->image_source);
			if ($mode !== false && !@chmod($tmp, $mode & 0777))
			{
				return false;
			}
			$error = '';
			return $tmp;
		}
		finally
		{
			if ($error)
			{
				$this->discard_staged_file($tmp);
			}
		}
	}

	/** Replace a newly uploaded file before it has a database row. */
	public function replace_image($quality, $max_bytes, &$error)
	{
		$tmp = $this->stage_image($quality, $max_bytes, $size, $error);
		if ($tmp === false)
		{
			return false;
		}
		if (!@rename($tmp, $this->image_source))
		{
			$this->discard_staged_file($tmp);
			$error = 'NO_WRITE_ACCESS';
			return false;
		}
		clearstatcache(true, $this->image_source);
		return $size;
	}

	/**
	 * Apply a rotation and its metadata together on edit or on the last upload step.
	 * A refused UPDATE must never touch the original or its cached previews.
	 *
	 * @return int|false Number of bytes saved on success
	 */
	public function save_rotation($db, $table, $image_id, $filename, $changes, &$error, $pending = false)
	{
		return $this->save_image($db, $table, $image_id, $filename, $changes, $error, true, $pending);
	}

	/**
	 * Use the same commit and recovery path with and without a staged rotation.
	 * An upload supplies a writer that also reserves space and updates the counts.
	 * Its recovery callback rechecks ownership under the album lock after COMMIT.
	 * @return int|false File size if rotated, zero if unchanged, false on failure.
	 */
	public function save_image($db, $table, $image_id, $filename, $changes, &$error, $rotate, $pending, ?callable $publish = null, ?callable $recover = null)
	{
		$error = 'SQL_ERROR_OCCURRED';
		if ($db->get_transaction())
		{
			return false;
		}
		$tmp = false;
		$size = 0;
		if ($rotate)
		{
			$tmp = $this->stage_image($this->gallery_config->get('jpg_quality'), $this->gallery_config->get('max_filesize'), $size, $error);
			if ($tmp === false)
			{
				return false;
			}
			$changes['filesize_upload'] = $size;
		}

		$backup = $source = false;
		$published = false;
		$db->sql_return_on_error(true);
		try
		{
			$error = 'SQL_ERROR_OCCURRED';
			$where = 'image_id = ' . (int) $image_id . " AND image_filename = '" . $db->sql_escape($filename) . "'";
			if (!$db->sql_transaction('begin'))
			{
				return false;
			}
			if ($publish)
			{
				if (!$publish($changes, $error) || !$db->get_transaction())
				{
					return false;
				}
			}
			else
			{
				$sql = 'UPDATE ' . $table . '
					SET ' . $db->sql_build_array('UPDATE', $changes) . '
					WHERE ' . $where;
				if ($pending)
				{
					$sql .= ' AND image_status = ' . (int) \phpbbgallery\core\block::STATUS_ORPHAN;
				}
				// An edit may have identical metadata. Publishing must always change one row.
				if (!$db->sql_query($sql) || !$db->get_transaction() ||
					(!$db->sql_affectedrows() && ($pending || !$this->rotation_matches($db, $table, $where, $changes))))
				{
					return false;
				}
			}

			if ($rotate)
			{
				$error = 'NO_WRITE_ACCESS';
				$backup = $this->temporary_file();
				$mode = @fileperms($this->image_source);
				if (!$backup || $mode === false || !@copy($this->image_source, $backup) ||
					!@chmod($backup, $mode & 0777) || @filesize($backup) !== @filesize($this->image_source) ||
					!@rename($tmp, $this->image_source))
				{
					return false;
				}
				$tmp = false;
				$error = 'SQL_ERROR_OCCURRED';
			}
			// Publication may have spent time updating counters after taking the album lock.
			// Roll back the draft and its credits if the file disappeared during those writes.
			if ($pending && $publish)
			{
				clearstatcache(true, $this->image_source);
				// Pin the actual bytes across COMMIT without a second copy or hard link.
				$source = is_file($this->image_source) ? @fopen($this->image_source, 'rb') : false;
				if (!$source || empty(fstat($source)['size']))
				{
					$error = 'INVALID_IMAGE';
					return false;
				}
			}
			try
			{
				$committed = @$db->sql_transaction('commit');
			}
			catch (\Throwable $e)
			{
				$committed = false;
			}
			if (!$committed)
			{
				if ($db->get_transaction())
				{
					$db->sql_transaction('rollback');
				}
				// A lost COMMIT reply does not necessarily mean the database rolled back.
				if (!$this->rotation_matches($db, $table, $where, $changes))
				{
					return false;
				}
			}
			$published = true;
			if ($rotate)
			{
				$this->delete_cache($filename);
			}
			clearstatcache(true, $this->image_source);
			if ($source && $recover && !is_file($this->image_source))
			{
				// A second request may already have edited, moved or removed this row.
				$restore = function ($album_id) use ($db, $table, $where, $changes, $source)
				{
					$scope = $where . ' AND image_album_id = ' . (int) $album_id;
					if (!$this->rotation_matches($db, $table, $scope, $changes))
					{
						return null;
					}
					return $this->restore_upload($source);
				};
				if ($recover($restore) === false)
				{
					$error = 'NO_WRITE_ACCESS';
					return false;
				}
			}
			$error = '';
			return $size;
		}
		finally
		{
			if ($db->get_transaction())
			{
				$db->sql_transaction('rollback');
			}
			$db->sql_return_on_error(false);
			if ($source)
			{
				fclose($source);
			}
			if ($tmp)
			{
				$this->discard_staged_file($tmp);
			}
			if ($backup && !$tmp && !$published)
			{
				// Keep the backup if the filesystem also refuses the restoration.
				if (!@rename($backup, $this->image_source))
				{
					$error = 'NO_WRITE_ACCESS';
				}
			}
			else if ($backup)
			{
				$this->discard_staged_file($backup);
			}
			clearstatcache(true, $this->image_source);
		}
	}

	/** Recreate only a missing publication. Never overwrite another writer's file. */
	private function restore_upload($source)
	{
		$target = @fopen($this->image_source, 'xb');
		if (!$target)
		{
			clearstatcache(true, $this->image_source);
			return is_file($this->image_source) && @filesize($this->image_source) > 0;
		}
		$stat = fstat($source);
		$created = fstat($target);
		$ok = !empty($stat['size']) && @stream_copy_to_stream($source, $target) === $stat['size'] &&
			@fflush($target) && @chmod($this->image_source, $stat['mode'] & 0777);
		$ok = fclose($target) && $ok;
		clearstatcache(true, $this->image_source);
		$current = @stat($this->image_source);
		if ($current && $created && $current['dev'] === $created['dev'] && $current['ino'] === $created['ino'])
		{
			if ($ok && $current['size'] === $stat['size'])
			{
				return true;
			}
			$this->discard_staged_file($this->image_source);
			return false;
		}
		return is_file($this->image_source) && @filesize($this->image_source) > 0;
	}

	private function rotation_matches($db, $table, $where, $changes)
	{
		$result = $db->sql_query('SELECT * FROM ' . $table . ' WHERE ' . $where);
		if (!$result)
		{
			return false;
		}
		$row = $db->sql_fetchrow($result);
		$db->sql_freeresult($result);
		if (!$row)
		{
			return false;
		}
		foreach ($changes as $column => $value)
		{
			// Extension metadata can be NULL. Distinguish it from a missing column or an empty string.
			if (!array_key_exists($column, $row) || is_null($row[$column]) !== is_null($value) ||
				(string) $row[$column] !== (string) $value)
			{
				return false;
			}
		}
		return true;
	}

	/**
	 * Get a browser friendly UTF-8 encoded filename
	 *
	 * @param $file
	 * @return string
	 */
	public function header_filename($file)
	{
		$user_agent = $this->request->server('HTTP_USER_AGENT');

		// There be dragons here.
		// Not many follows the RFC...
		if (strpos($user_agent, 'MSIE') !== false || strpos($user_agent, 'Safari') !== false || strpos($user_agent, 'Konqueror') !== false)
		{
			return "filename=" . rawurlencode($file);
		}

		// follow the RFC for extended filename for the rest
		return "filename*=UTF-8''" . rawurlencode($file);
	}

	/**
	* We need to disable the "last-modified" caching for guests and in cases of image-errors,
	* so that they can view them, if they logged in or the error was fixed.
	*/
	public function disable_browser_cache()
	{
		$this->browser_cache = false;
	}

	/**
	 * Collect the last timestamp where something changed.
	 * This must contain:
	 *    - Last change of the file
	 *    - Last change of user's permissions
	 *    - Last change of user's groups
	 *    - Last change of watermark config
	 *    - Last change of watermark file
	 * @param $timestamp
	 */
	public function set_last_modified($timestamp)
	{
		$this->last_modified = max($timestamp, $this->last_modified);
	}

	static public function is_ie_greater7($browser)
	{
		return (bool) preg_match('/msie (\d{2,3}|[89]+).[0-9.]*;/', strtolower($browser));
	}

	public function create_thumbnail($max_width, $max_height, $print_details = false, $additional_height = 0, $image_size = array())
	{
		$this->resize_image($max_width, $max_height, (($print_details) ? $additional_height : 0));

		// Create image details credits to Dr.Death
		if ($print_details && sizeof($image_size))
		{
			$dimension_font = 1;
			$dimension_string = $image_size['width'] . "x" . $image_size['height'] . "(" . intval($image_size['file'] / 1024) . "KiB)";
			$dimension_colour = imagecolorallocate($this->image, 255, 255, 255);
			$dimension_height = imagefontheight($dimension_font);
			$dimension_width = imagefontwidth($dimension_font) * strlen($dimension_string);
			$dimension_x = ($this->image_size['width'] - $dimension_width) / 2;
			$dimension_y = $this->image_size['height'] + (($additional_height - $dimension_height) / 2);
			$black_background = imagecolorallocate($this->image, 0, 0, 0);
			imagefilledrectangle($this->image, 0, $this->thumb_height, $this->thumb_width, $this->thumb_height + $additional_height, $black_background);
			imagestring($this->image, 1, $dimension_x, $dimension_y, $dimension_string, $dimension_colour);
		}
	}

	public function resize_image($max_width, $max_height, $additional_height = 0)
	{
		if (!$this->image && !$this->read_image())
		{
			return;
		}

		if (($this->image_size['height'] <= $max_height) && ($this->image_size['width'] <= $max_width))
		{
			// image is small enough, nothing to do here.
			return;
		}

		if (($this->image_size['height'] / $max_height) > ($this->image_size['width'] / $max_width))
		{
			$this->thumb_height	= $max_height;
			$this->thumb_width	= round($max_width * (($this->image_size['width'] / $max_width) / ($this->image_size['height'] / $max_height)));
		}
		else
		{
			$this->thumb_height	= round($max_height * (($this->image_size['height'] / $max_height) / ($this->image_size['width'] / $max_width)));
			$this->thumb_width	= $max_width;
		}

		// Very tall or wide photos can round the shorter side down to zero.
		$this->thumb_width = max(1, (int) $this->thumb_width);
		$this->thumb_height = max(1, (int) $this->thumb_height);
		$image_copy = (($this->gd_version == self::GDLIB1) ? @imagecreate($this->thumb_width, $this->thumb_height + $additional_height) : @imagecreatetruecolor($this->thumb_width, $this->thumb_height + $additional_height));
		if (!$image_copy)
		{
			return;
		}
		if ($this->image_type != 'jpeg')
		{
			imagealphablending($image_copy, false);
			imagesavealpha($image_copy, true);
			$transparent = imagecolorallocatealpha($image_copy, 255, 255, 255, 127);
			imagefilledrectangle($image_copy, 0, 0, $this->thumb_width, $this->thumb_height + $additional_height, $transparent);
		}

		$resize_function = ($this->gd_version == self::GDLIB1) ? 'imagecopyresized' : 'imagecopyresampled';
		$copied = $resize_function($image_copy, $this->image, 0, 0, 0, 0, $this->thumb_width, $this->thumb_height, $this->image_size['width'], $this->image_size['height']);
		if (!$copied)
		{
			imagedestroy($image_copy);
			return;
		}

		imagealphablending($image_copy, true);
		imagesavealpha($image_copy, true);
		$this->image = $image_copy;

		$this->image_size['height'] = $this->thumb_height;
		$this->image_size['width'] = $this->thumb_width;

		$this->resized = true;
	}

	/**
	 * Rotate the image
	 * Usage optimized for 0º, 90º, 180º and 270º because of the height and width
	 *
	 * @param $angle
	 * @param $ignore_dimensions
	 * @return string|null Language key on failure, null on success.
	 */
	public function rotate_image($angle, $ignore_dimensions)
	{
		if (!function_exists('imagerotate'))
		{
			$this->errors[] = array('ROTATE_IMAGE_FUNCTION', $angle);
			return 'ROTATE_IMAGE_FUNCTION';
		}
		if (!in_array($angle, array(90, 180, 270), true))
		{
			$this->errors[] = array('ROTATE_IMAGE_ANGLE', $angle);
			return 'ROTATE_IMAGE_ANGLE';
		}

		if (!$this->image && !$this->read_image())
		{
			return 'INVALID_IMAGE';
		}
		if ((($angle / 90) % 2) == 1)
		{
			// Left or Right, we need to switch the height and width
			if (!$ignore_dimensions && (($this->image_size['height'] > $this->max_width) || ($this->image_size['width'] > $this->max_height)))
			{
				// image would be to wide/high
				if ($this->image_size['height'] > $this->max_width)
				{
					$this->errors[] = array('ROTATE_IMAGE_WIDTH');
				}
				if ($this->image_size['width'] > $this->max_height)
				{
					$this->errors[] = array('ROTATE_IMAGE_HEIGHT');
				}
				return 'UPLOAD_IMAGE_SIZE_TOO_BIG';
			}
			$new_width = $this->image_size['height'];
			$this->image_size['height'] = $this->image_size['width'];
			$this->image_size['width'] = $new_width;
		}
		$this->image = imagerotate($this->image, $angle, 0);

		$this->rotated = (bool) $this->image;
		return $this->rotated ? null : 'ROTATE_IMAGE_FUNCTION';
	}

	/**
	 * Watermark the image:
	 *
	 * @param $watermark_source
	 * @param int $watermark_position summary of the parameters for vertical and horizontal adjustment
	 * @param int $min_height
	 * @param int $min_width
	 */
	public function watermark_image($watermark_source, $watermark_position = 20, $min_height = 0, $min_width = 0)
	{
		$this->watermark_source = $watermark_source;
		if (!$this->watermark_source || !file_exists($this->watermark_source))
		{
			$this->errors[] = array('WATERMARK_IMAGE_SOURCE');
			return;
		}

		if (!$this->image)
		{
			$this->read_image();
		}

		if (($min_height && ($this->image_size['height'] < $min_height)) || ($min_width && ($this->image_size['width'] < $min_width)))
		{
			return;
			//$this->errors[] = array('WATERMARK_IMAGE_DIMENSION');
		}
		$get_dot = strrpos($this->image_source, '.');
		$get_wm_name = substr_replace($this->image_source, '_wm', $get_dot, 0);
		if (file_exists($get_wm_name))
		{
			$this->image_source = $get_wm_name;
			$this->read_image();
		}
		else
		{
			$this->watermark_size = getimagesize($this->watermark_source);
			switch ($this->watermark_size['mime'])
			{
				case 'image/png':
					$imagecreate = 'imagecreatefrompng';
					break;
				case 'image/webp':
					$imagecreate = 'imagecreatefromwebp';
					break;
				case 'image/gif':
					$imagecreate = 'imagecreatefromgif';
					break;
				default:
					$imagecreate = 'imagecreatefromjpeg';
					break;
			}

			// Get the watermark as resource.
			if (($this->watermark = $imagecreate($this->watermark_source)) === false)
			{
				$this->errors[] = array('WATERMARK_IMAGE_IMAGECREATE');
			}

			$phpbb_gallery_constants = new \phpbbgallery\core\constants();
			// Where do we display the watermark? up-left, down-right, ...?
			$dst_x = (($this->image_size['width'] * 0.5) - ($this->watermark_size[0] * 0.5));
			$dst_y = ($this->image_size['height'] - $this->watermark_size[1] - 5);
			if ($watermark_position & $phpbb_gallery_constants::WATERMARK_LEFT)
			{
				$dst_x = 5;
			}
			else if ($watermark_position & $phpbb_gallery_constants::WATERMARK_RIGHT)
			{
				$dst_x = ($this->image_size['width'] - $this->watermark_size[0] - 5);
			}
			if ($watermark_position & $phpbb_gallery_constants::WATERMARK_TOP)
			{
				$dst_y = 5;
			}
			else if ($watermark_position & $phpbb_gallery_constants::WATERMARK_MIDDLE)
			{
				$dst_y = (($this->image_size['height'] * 0.5) - ($this->watermark_size[1] * 0.5));
			}
			imagecopy($this->image, $this->watermark, $dst_x, $dst_y, 0, 0, $this->watermark_size[0], $this->watermark_size[1]);
			imagedestroy($this->watermark);
			$this->write_image($get_wm_name);
			$this->image_source = $get_wm_name;
			$this->read_image();
		}
		$this->watermarked = true;
	}

	/** Enumerate the same files for the permission check and for removal after commit. */
	private function deletion_paths($files, $locations)
	{
		foreach ((array) $files as $file)
		{
			$watermarked = substr_replace($file, '_wm', strrpos($file, '.'), 0);
			yield $this->url->path('upload') . $watermarked;
			yield $this->url->path('medium') . $watermarked;
			foreach ($locations as $location)
			{
				yield $this->url->path($location) . $file;
			}
		}
	}

	private function can_inspect_directory($directory)
	{
		return is_readable($directory) && (DIRECTORY_SEPARATOR === '\\' || is_executable($directory));
	}

	/** Check existing files while the album transaction can still be rolled back. */
	public function can_delete($files)
	{
		clearstatcache();
		foreach ($this->deletion_paths($files, array('thumbnail', 'medium', 'upload')) as $path)
		{
			$directory = dirname($path);
			if (!$this->can_inspect_directory($directory))
			{
				return false;
			}
			if ((file_exists($path) || is_link($path)) && (is_dir($path) || !is_writable($directory)
				|| (DIRECTORY_SEPARATOR === '\\' && !is_writable($path))))
			{
				return false;
			}
		}
		return true;
	}

	/** Remove originals and cached variants. Missing previews are normal. */
	public function delete($files, $locations = array('thumbnail', 'medium', 'upload'))
	{
		$failed = array();
		clearstatcache();
		foreach ($this->deletion_paths($files, $locations) as $path)
		{
			if (!@unlink($path) && (file_exists($path) || is_link($path) || !$this->can_inspect_directory(dirname($path))))
			{
				$failed[] = $path;
			}
		}
		return $failed;
	}

	/**
	 * @param $files
	 * @param array $locations
	 */
	public function delete_cache($files, $locations = array('thumbnail', 'medium'))
	{
		if (!is_array($files))
		{
			$files = array(1 => $files);
		}
		$this->delete_wm($files);
		foreach ($files as $image_id => $file)
		{
			foreach ($locations as $location)
			{
				@unlink($this->url->path($location) . $file);
			}
		}
	}

	/**
	 * @param $files
	 */
	public function delete_wm($files)
	{
		$locations = array('upload', 'medium');
		if (!is_array($files))
		{
			$files = array(1 => $files);
		}
		foreach ($files as $image_id => $file)
		{
			$get_dot = strrpos($file, '.');
			$get_wm_name = substr_replace($file, '_wm', $get_dot, 0);
			foreach ($locations as $location)
			{
				@unlink($this->url->path($location) . $get_wm_name);
			}
		}
	}
}
