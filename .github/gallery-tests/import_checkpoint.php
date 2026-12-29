<?php
/**
 * Exercise the real checkpoint and file move on Windows without a phpBB installation.
 * Force the locked-file failure results independently of the host filesystem.
 */
require __DIR__ . '/checkpoint_io.php';
require dirname(__DIR__, 2) . '/acpimport/acp/main_module.php';
require dirname(__DIR__, 2) . '/acpcleanup/cleanup.php';
define('USERS_TABLE', 'users');
define('CONFIG_TEXT_TABLE', 'config_text');

$block_truncate = $block_unlink = false;

function adm_back_link($uri)
{
	return '';
}

class checkpoint_fixture
{
	public $folder;
	public $conn;
	public $commits = 0;

	public function path($type)
	{
		return $this->folder;
	}

	public function lang($key)
	{
		return $key;
	}

	public function sql_query($sql)
	{
		return $this->conn->query($sql);
	}

	public function sql_build_array($mode, $row)
	{
		return '(config_name, config_value) VALUES (' . $this->conn->quote($row['config_name']) . ', ' .
			$this->conn->quote($row['config_value']) . ')';
	}

	public function sql_affectedrows()
	{
		return (int) $this->conn->query('SELECT changes()')->fetchColumn();
	}

	public function sql_fetchrow($result)
	{
		return $result->fetch();
	}

	public function sql_freeresult($result)
	{
		$result->closeCursor();
	}

	public function sql_return_on_error($mode)
	{
	}

	public function get_transaction()
	{
		return $this->conn->inTransaction();
	}

	public function sql_transaction($mode)
	{
		if ($mode === 'begin')
		{
			return $this->conn->beginTransaction();
		}
		if ($mode === 'commit')
		{
			$this->commits++;
			return $this->conn->commit();
		}
		return $this->conn->rollBack();
	}
}

function process_checkpoint($module, $token, $expected)
{
	$method = new ReflectionMethod($module, 'process_import');
	$method->setAccessible(true);
	try
	{
		$method->invoke($module, $token);
	}
	catch (ErrorException $e)
	{
		if ($e->getMessage() === $expected)
		{
			return;
		}
		throw $e;
	}
	throw new RuntimeException('Expected an import status');
}

$user = $gallery_url = $db = new checkpoint_fixture();
$db->conn = new PDO('sqlite::memory:');
$db->conn->exec("CREATE TABLE config_text (config_name TEXT PRIMARY KEY, config_value TEXT);
	CREATE TABLE users (user_id INTEGER, username TEXT, user_colour TEXT);
	INSERT INTO users VALUES (2, 'Admin', '');
	CREATE TABLE test_gallery_albums (album_id INTEGER);
	INSERT INTO test_gallery_albums VALUES (1)");
$table_prefix = 'test_';
$db->folder = sys_get_temp_dir() . DIRECTORY_SEPARATOR . bin2hex(random_bytes(12)) . DIRECTORY_SEPARATOR;
if (!mkdir($db->folder))
{
	throw new RuntimeException('Cannot create a disposable import folder');
}
$module = new \phpbbgallery\acpimport\acp\main_module();
$module->u_action = '';
$create = new ReflectionMethod($module, 'create_import_schema');
$create->setAccessible(true);
$batch = [
	'album_id' => 1, 'user_id' => 2, 'images' => [], 'errors' => [], 'num_offset' => 0,
	'done_images' => 0, 'filename' => true, 'image_name' => '', 'start_time' => time(),
];
$token = $create->invoke($module, $batch);
$path = $db->folder . $token . '.json';
$source = $db->folder . 'source.jpg';
$destination = $db->folder . 'destination.jpg';
set_error_handler(function ($severity, $message) {
	if ($severity === E_USER_NOTICE || $severity === E_USER_WARNING)
	{
		throw new ErrorException($message);
	}
	return false;
});
try
{
	$fp = fopen($path, 'rb');
	if (!flock($fp, LOCK_EX | LOCK_NB))
	{
		throw new RuntimeException('Cannot take the test lock');
	}
	try
	{
		process_checkpoint($module, $token, 'IMPORT_IN_PROGRESS');
	}
	finally
	{
		fclose($fp);
	}
	// Keep a readable checkpoint by forcing both invalidation attempts to fail.
	$contents = file_get_contents($path);
	$block_truncate = $block_unlink = true;
	process_checkpoint($module, $token, 'IMPORT_FINISHED');
	if (file_get_contents($path) !== $contents || $db->commits !== 1 ||
		(int) $db->conn->query('SELECT COUNT(*) FROM config_text')->fetchColumn() !== 1)
	{
		throw new RuntimeException('An active checkpoint must keep its committed receipt');
	}
	$block_truncate = $block_unlink = false;
	process_checkpoint($module, $token, 'IMPORT_FINISHED');
	clearstatcache();
	if (is_file($path) || $db->commits !== 1 || $db->conn->query('SELECT COUNT(*) FROM config_text')->fetchColumn())
	{
		throw new RuntimeException('Checkpoint was not consumed once');
	}
	process_checkpoint($module, $token, 'MISSING_IMPORT_SCHEMA');
	// Either operation is sufficient on its own to make replay impossible.
	foreach ([true, false] as $block_truncate)
	{
		$block_unlink = !$block_truncate;
		$token = $create->invoke($module, $batch);
		$path = $db->folder . $token . '.json';
		$commits = $db->commits;
		process_checkpoint($module, $token, 'IMPORT_FINISHED');
		clearstatcache();
		if ($block_unlink ? file_get_contents($path) !== '' : is_file($path))
		{
			throw new RuntimeException('Checkpoint must be empty or absent after one successful operation');
		}
		process_checkpoint($module, $token, 'MISSING_IMPORT_SCHEMA');
		if ($db->commits !== $commits + 1 || $db->conn->query('SELECT COUNT(*) FROM config_text')->fetchColumn())
		{
			throw new RuntimeException('Single invalidation failure committed twice or leaked a receipt');
		}
		if (is_file($path))
		{
			unlink($path);
		}
	}
	echo PHP_VERSION . ' ' . PHP_OS . " checkpoint committed once, replay refused\n";

	// File identity checks have to work with Windows file handles as well.
	$cleanup = new ReflectionClass(\phpbbgallery\acpcleanup\cleanup::class);
	$move = $cleanup->getMethod('move_to_import');
	$move->setAccessible(true);
	$service = $cleanup->newInstanceWithoutConstructor();
	$changed = false;
	file_put_contents($source, 'contents');
	if (!$move->invokeArgs($service, [$source, $destination, &$changed])
		|| file_exists($source) || file_get_contents($destination) !== 'contents')
	{
		throw new RuntimeException('Could not move an orphan file to the import folder');
	}
	file_put_contents($source, 'different');
	if ($move->invokeArgs($service, [$source, $destination, &$changed])
		|| file_get_contents($source) !== 'different' || file_get_contents($destination) !== 'contents')
	{
		throw new RuntimeException('An existing import destination must be preserved');
	}
}
finally
{
	restore_error_handler();
	foreach ([$path, $source, $destination] as $file)
	{
		if (is_file($file))
		{
			unlink($file);
		}
	}
	rmdir($db->folder);
}
