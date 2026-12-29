<?php
/** Exercise real GD and a differently cased directory on Windows, without installing phpBB. */
// PHP 8.4 emits a compile-time deprecation for implicit nullable callbacks.
set_error_handler(static function ($severity, $message)
{
	throw new RuntimeException($message);
}, E_DEPRECATED);
require dirname(__DIR__, 2) . '/core/file/file.php';
restore_error_handler();

// phpBB helper used only to look at the ASCII file extension.
function utf8_substr($text, $offset)
{
	return substr($text, $offset);
}

class rotation_fixture extends \phpbbgallery\core\file\file
{
	public $url;

	public function __construct()
	{
		$this->gd_version = self::GDLIB2;
	}

	public function prepare($file)
	{
		$this->set_image_options(65536, 100, 100);
		$this->set_image_data($file, '', 0, true);
		if ($this->rotate_image(90, false))
		{
			throw new RuntimeException('GD could not rotate a test image');
		}
	}
}

$windows = DIRECTORY_SEPARATOR === '\\';
if (!extension_loaded('gd'))
{
	if ($windows)
	{
		throw new RuntimeException('GD is required for the Windows rotation test');
	}
	echo "No GD in this PHP image. Rotation requires GD.\n";
	exit;
}
// The NTFS fixture also denies the creation of the temporary edit file.
if (isset($argv[1]) && $argv[1] === 'denied')
{
	$path = $argv[2];
	$original = file_get_contents($path);
	$before = scandir(dirname($path));
	$tools = new rotation_fixture();
	$tools->prepare($path);
	// The operation must stop before the transaction or any preview invalidation.
	require dirname(__DIR__, 2) . '/core/config.php';
	$tools->gallery_config = new class extends \phpbbgallery\core\config
	{
		public function __construct()
		{
			// This fixture runs without phpBB's configuration service.
		}

		public function get($key)
		{
			return $key === 'jpg_quality' ? 90 : 65536;
		}
	};
	$db = new class
	{
		public function get_transaction()
		{
			return false;
		}
	};
	$result = $tools->save_rotation($db, '', 1, basename($path), array(), $error);
	if ($result !== false || $error !== 'NO_WRITE_ACCESS' ||
		file_get_contents($path) !== $original || scandir(dirname($path)) !== $before)
	{
		throw new RuntimeException('Editing a photo in a protected folder changed its contents');
	}
	echo "Denied rotation leaves the original unchanged.\n";
	exit;
}

$dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'GalleryTest-' . bin2hex(random_bytes(8));
if (!mkdir($dir))
{
	throw new RuntimeException('Could not create the disposable photo folder');
}
$path = $dir . DIRECTORY_SEPARATOR . 'photo.png';
$alias = $windows ? dirname($dir) . DIRECTORY_SEPARATOR . strtolower(basename($dir)) : $dir;
$alias .= DIRECTORY_SEPARATOR . '.' . DIRECTORY_SEPARATOR . 'photo.png';
try
{
	$photo = imagecreatetruecolor(60, 40);
	imagepng($photo, $path);
	imagedestroy($photo);
	$tools = new rotation_fixture();
	$tools->prepare($alias);
	$bytes = $tools->replace_image(90, 65536, $error);
	clearstatcache();
	$size = getimagesize($path);
	if (!$bytes || $error || $bytes !== filesize($path) || $size[0] !== 40 || $size[1] !== 60)
	{
		throw new RuntimeException('Could not replace the rotated image through its directory alias');
	}

	$original = file_get_contents($path);
	$tools->prepare($alias);
	// Use a single directory for all variants. Only the original exists.
	$tools->url = new class($dir)
	{
		private $directory;

		public function __construct($dir)
		{
			$this->directory = $dir . DIRECTORY_SEPARATOR;
		}

		public function path($type)
		{
			return $this->directory;
		}
	};
	if (!$tools->can_delete(array(basename($path))))
	{
		throw new RuntimeException('A writable photo must be deletable');
	}
	if ($windows && !chmod($path, 0444))
	{
		throw new RuntimeException('Could not set the read-only attribute');
	}
	clearstatcache();
	if ($windows && (is_writable($path) || $tools->can_delete(array(basename($path)))))
	{
		throw new RuntimeException('A read-only NTFS photo must prevent album deletion');
	}
	// Windows refuses to replace a read-only target. Elsewhere force a size rejection.
	$bytes = $tools->replace_image(90, $windows ? 65536 : 1, $error);
	if ($bytes !== false || $error !== ($windows ? 'NO_WRITE_ACCESS' : 'BAD_UPLOAD_FILE_SIZE') ||
		file_get_contents($path) !== $original || count(scandir($dir)) !== 3)
	{
		throw new RuntimeException('Failed rotation changed the source or left a staged file');
	}
	if ($windows && (!chmod($path, 0644) || !$tools->can_delete(array(basename($path)))))
	{
		throw new RuntimeException('Clearing the read-only attribute must permit a retry');
	}
}
finally
{
	$cleanup_errors = array();
	if (is_file($path))
	{
		if (!@chmod($path, 0644))
		{
			$cleanup_errors[] = 'restore photo permissions';
		}
		if (!@unlink($path) && is_file($path))
		{
			$cleanup_errors[] = 'remove photo';
		}
	}
	if (!@rmdir($dir))
	{
		$cleanup_errors[] = 'remove directory';
	}
	if (!empty($cleanup_errors))
	{
		// Let any earlier assertion failure propagate out of finally.
		fwrite(STDERR, 'Cleanup failed in ' . $dir . ' (' . implode(', ', $cleanup_errors) . ')' . PHP_EOL);
	}
}
if (!empty($cleanup_errors))
{
	exit(1);
}
echo "Rotation through directory alias and rejected replacement passed.\n";
