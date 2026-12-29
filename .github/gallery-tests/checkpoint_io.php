<?php
/** Inject the two Windows failure results only into the importer's namespace. */
namespace phpbbgallery\acpimport\acp;

function ftruncate($handle, $size)
{
	global $block_truncate;
	return $block_truncate ? false : \ftruncate($handle, $size);
}

function unlink($path)
{
	global $block_unlink;
	return $block_unlink ? false : \unlink($path);
}
