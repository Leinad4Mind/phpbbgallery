<?php
/**
 * phpBB Gallery - EXIF Extension
 *
 * @package phpbbgallery/exif
 * @license GPL-2.0-only
 */

namespace phpbbgallery\exif;

/**
* Read the old, filtered EXIF arrays without deserializing PHP objects.
* Resizing can remove the metadata from the file, leaving this as the only copy.
*/
final class legacy_cache
{
	public static function decode($source)
	{
		$offset = 0;
		$data = self::read_value($source, $offset, 3);
		return is_array($data) && $offset === strlen($source) ? $data : array();
	}

	/**
	* Old records contain groups, fields and occasionally lists of numeric values.
	* Strings are byte-counted and can themselves contain quotes and delimiters.
	* A null result invalidates the entire record.
	*/
	private static function read_value($source, &$offset, $arrays_left)
	{
		if (preg_match('/\G([ibd]):(-?\d+(?:\.\d+)?(?:[Ee][+-]?\d+)?);/', $source, $match, 0, $offset))
		{
			$offset += strlen($match[0]);
			return $match[1] === 'd' ? (float) $match[2] : (int) $match[2];
		}

		if (preg_match('/\Gs:(\d+):"/', $source, $match, 0, $offset))
		{
			$offset += strlen($match[0]);
			$size = (int) $match[1];
			if ($size > strlen($source) - $offset - 2 || substr($source, $offset + $size, 2) !== '";')
			{
				return null;
			}
			$value = substr($source, $offset, $size);
			$offset += $size + 2;
			return $value;
		}

		if ($arrays_left === 0 || !preg_match('/\Ga:(\d+):\{/', $source, $match, 0, $offset))
		{
			return null;
		}

		$offset += strlen($match[0]);
		$count = (int) $match[1];
		$values = array();
		for ($i = 0; $i < $count; $i++)
		{
			$key = self::read_value($source, $offset, 0);
			if (!is_string($key) && !is_int($key))
			{
				return null;
			}
			// Old cameras can emit an unavailable reading. Ignore just that
			// field while still rejecting malformed data or object tokens.
			if (preg_match('/\G(?:N|d:(?:NAN|-?INF));/', $source, $match, 0, $offset))
			{
				$offset += strlen($match[0]);
				continue;
			}
			$value = self::read_value($source, $offset, $arrays_left - 1);
			if ($value === null)
			{
				return null;
			}
			$values[$key] = $value;
		}
		if (($source[$offset] ?? '') !== '}')
		{
			return null;
		}
		$offset++;
		return $values;
	}
}
