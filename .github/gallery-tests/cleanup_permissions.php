<?php
/**
 * Check the real Cleanup move against Windows file permissions. Each invocation
 * starts a fresh PHP process so the stat cache cannot hide a change to the ACL.
 */
require dirname(__DIR__, 2) . '/acpcleanup/cleanup.php';

$source = $argv[1];
$target = $argv[2];
$mode = $argv[3];

$readable = @file_get_contents($source);
if (($mode === 'read' && $readable !== false) || ($mode !== 'read' && $readable !== 'photo'))
{
	throw new RuntimeException('Unexpected effective read permission');
}
$cleanup = new ReflectionClass(\phpbbgallery\acpcleanup\cleanup::class);
$move = $cleanup->getMethod('move_to_import');
$move->setAccessible(true);
$service = $cleanup->newInstanceWithoutConstructor();
$changed = false;
$result = $move->invokeArgs($service, [$source, $target, &$changed]);
clearstatcache();
if ($mode === 'retry')
{
	if (!$result || file_exists($source) || file_get_contents($target) !== 'photo')
	{
		throw new RuntimeException('Retry failed to preserve the original');
	}
}
else if ($result || $changed || !is_file($source) || file_exists($target))
{
	throw new RuntimeException('Cleanup failed to preserve a restricted file');
}
echo 'Cleanup ' . $mode . " passed\n";
