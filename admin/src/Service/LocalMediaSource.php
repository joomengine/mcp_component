<?php
/**
 * @package    JoomEngine.Mcp
 * @license    GNU General Public License version 3 or later; see LICENSE
 */
namespace VDM\Component\JoomEngineMcp\Administrator\Service;


use stdClass;
use Throwable;
use VDM\Component\JoomEngineMcp\Administrator\Domain\OperationException;


/**
 * Read one regular file from an operator-owned staging directory. Only the
 * console composition root may supply this capability to the media handler.
 */
final class LocalMediaSource
{
	/** File signatures must agree with both extensions and the operator policy. */
	private const TYPES = [
		'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png',
		'gif' => 'image/gif', 'webp' => 'image/webp', 'pdf' => 'application/pdf',
	];

	/** @var string[] Canonical directories allowed for this console. */
	private array $roots;
	/** @var int Maximum file size before encoding. */
	private int $maximum;
	/** @var string[] Enabled file formats. */
	private array $types;

	/** Read only the process owner's policy. No request or catalogue value selects a root. */
	public static function fromEnvironment(): ?self
	{
		$json = getenv('JOOMLA_MCP_LOCAL_MEDIA_UPLOADS', true);

		if ($json === false || $json === '')
		{
			return null;
		}

		$policy = Json::decode($json, false, 131072);

		if (!$policy instanceof stdClass)
		{
			throw new OperationException('MEDIA_POLICY_INVALID', 'The local media upload policy must be a JSON object.');
		}

		return new self((array) $policy);
	}

	/** @param array $policy Explicit roots and optional stricter size and MIME limits. */
	public function __construct(array $policy)
	{
		$policy += ['maxBytes' => 786432, 'allowedMimeTypes' => array_values(array_unique(self::TYPES))];
		$roots = $policy['allowedRoots'] ?? null;
		$types = $policy['allowedMimeTypes'];

		if (array_diff(array_keys($policy), ['allowedRoots', 'maxBytes', 'allowedMimeTypes'])
			|| !is_array($roots) || !array_is_list($roots) || !$roots || count($roots) > 32
			|| !is_int($policy['maxBytes']) || $policy['maxBytes'] < 1 || $policy['maxBytes'] > 786432
			|| !is_array($types) || !array_is_list($types) || !$types || count($types) > 5
			|| array_filter($types, static fn ($type): bool => !in_array($type, self::TYPES, true)))
		{
			throw new OperationException('MEDIA_POLICY_INVALID', 'Invalid local media upload policy.');
		}

		foreach ($roots as $root)
		{
			if (!is_string($root) || !self::absolute($root) || dirname($root) === $root
				|| realpath($root) !== $root || !is_dir($root))
			{
				throw new OperationException('MEDIA_POLICY_INVALID', 'A canonical local media staging directory is required.');
			}
		}

		$this->roots = $roots;
		$this->maximum = $policy['maxBytes'];
		$this->types = $types;
	}

	/**
	 * Return only the bytes inspected on this open handle. Never persist content.
	 *
	 * @param string $sourcePath Absolute path in a configured staging directory.
	 * @param string $destination Fixed Joomla local-images file target.
	 * @return array{bytes:int,sha256:string,mime:string,content:string}
	 */
	public function read(string $sourcePath, string $destination): array
	{
		$mime = self::TYPES[strtolower(pathinfo($sourcePath, PATHINFO_EXTENSION))] ?? null;

		if (!self::absolute($sourcePath) || !$this->insideRoot($sourcePath)
			|| strlen($destination) > 1024
			|| !preg_match('~\Alocal-images:/(?:[A-Za-z0-9][A-Za-z0-9_-]*/)*[A-Za-z0-9][A-Za-z0-9_-]*\.([a-z]+)\z~D', $destination, $match)
			|| !in_array($mime, $this->types, true) || (self::TYPES[strtolower($match[1])] ?? null) !== $mime)
		{
			throw new OperationException('MEDIA_SOURCE_INVALID', 'The local media path, destination or format is not allowed.');
		}

		try
		{
			$content = $this->readFile($sourcePath);
		}
		catch (Throwable)
		{
			// PHP filesystem diagnostics include private absolute paths.
			throw new OperationException('MEDIA_SOURCE_INVALID', 'A readable, bounded regular file inside a permitted directory is required.');
		}

		$matches = match ($mime)
		{
			'image/jpeg' => str_starts_with($content, "\xff\xd8\xff"),
			'image/png' => str_starts_with($content, "\x89PNG\r\n\x1a\n"),
			'image/gif' => in_array(substr($content, 0, 6), ['GIF87a', 'GIF89a'], true),
			'image/webp' => str_starts_with($content, 'RIFF') && substr($content, 8, 4) === 'WEBP',
			'application/pdf' => str_starts_with($content, '%PDF-'),
		};

		if (!$matches)
		{
			throw new OperationException('MEDIA_SOURCE_INVALID', 'Media signature and file extensions must agree.');
		}

		return ['bytes' => strlen($content), 'sha256' => hash('sha256', $content), 'mime' => $mime, 'content' => $content];
	}

	/** Allow only native absolute paths. Reject stream wrappers and alternate data streams. */
	private static function absolute(string $path): bool
	{
		return strlen($path) <= 4096 && !preg_match('/[\x00-\x1f\x7f]/', $path)
			&& (DIRECTORY_SEPARATOR === '/' ? str_starts_with($path, '/') && !str_contains($path, '\\')
				: preg_match('~\A[A-Za-z]:\\\\[^:]+$~D', $path) === 1);
	}

	/** A sibling sharing a directory name prefix is outside the allowlist. */
	private function insideRoot(string $path): bool
	{
		foreach ($this->roots as $root)
		{
			if (str_starts_with($path, $root . DIRECTORY_SEPARATOR))
			{
				return true;
			}
		}

		return false;
	}

	/** Check canonical parents, link count and descriptor identity before reading. */
	private function readFile(string $path): string
	{
		clearstatcache(true);
		$before = realpath($path) === $path ? @lstat($path) : false;

		if (!$before || ($before['mode'] & 0170000) !== 0100000 || $before['nlink'] !== 1
			|| $before['size'] < 1 || $before['size'] > $this->maximum || !($file = @fopen($path, 'rb')))
		{
			throw new OperationException('MEDIA_SOURCE_INVALID', 'Invalid media file.');
		}

		try
		{
			$opened = fstat($file);
			clearstatcache(true);

			if (!$opened || $opened['dev'] !== $before['dev'] || $opened['ino'] !== $before['ino']
				|| $opened['nlink'] !== 1 || $opened['size'] !== $before['size'] || realpath($path) !== $path)
			{
				throw new OperationException('MEDIA_SOURCE_INVALID', 'The media source changed during open.');
			}

			$content = stream_get_contents($file, $opened['size'] + 1);

			if ($content === false || strlen($content) !== $opened['size'])
			{
				throw new OperationException('MEDIA_SOURCE_INVALID', 'The media source changed during read.');
			}

			return $content;
		}
		finally
		{
			fclose($file);
		}
	}
}
