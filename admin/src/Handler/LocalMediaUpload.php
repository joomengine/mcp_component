<?php
/**
 * @package    JoomEngine.Mcp
 * @license    GNU General Public License version 3 or later; see LICENSE
 */
namespace VDM\Component\JoomEngineMcp\Administrator\Handler;


use Throwable;
use VDM\Component\JoomEngineMcp\Administrator\Contract\PlanPreviewInterface;
use VDM\Component\JoomEngineMcp\Administrator\Contract\PrincipalInterface;
use VDM\Component\JoomEngineMcp\Administrator\Domain\OperationException;
use VDM\Component\JoomEngineMcp\Administrator\Native\Contract\ModelProviderInterface;
use VDM\Component\JoomEngineMcp\Administrator\Service\LocalMediaSource;


/**
 * Confirm one local-images write through the installed com_media model.
 * Only the encrypted plan retains the server-side source locator.
 */
final class LocalMediaUpload implements PlanPreviewInterface
{
	/** @var LocalMediaSource Operator-scoped staging directory reader. */
	private LocalMediaSource $source;

	/** @var ModelProviderInterface Fixed administrator model factory. */
	private ModelProviderInterface $models;

	/** @var string Installation root of Joomla's local filesystem provider. */
	private string $siteRoot;

	/** @var ?object Native console input used by ApiModel to select the media type. */
	private ?object $input;

	/**
	 * @param LocalMediaSource $source Restricted local file reader.
	 * @param ModelProviderInterface $models Native Joomla models.
	 * @param string $siteRoot Joomla installation directory.
	 * @param ?object $input Application input, restored after each model call.
	 */
	public function __construct(LocalMediaSource $source, ModelProviderInterface $models, string $siteRoot, ?object $input = null)
	{
		$this->source = $source;
		$this->models = $models;
		$this->siteRoot = $siteRoot;
		$this->input = $input;
	}

	/** @inheritDoc */
	public function execute(array $arguments, array $binding, PrincipalInterface $principal): array
	{
		throw new OperationException('CONFIRMATION_REQUIRED', 'Local media uploads require a confirmed write plan.');
	}

	/** @inheritDoc */
	public function prepare(array $arguments, array $binding, PrincipalInterface $principal): array
	{
		$operation = $this->authorize($binding, $principal);

		if (!is_string($arguments['sourcePath'] ?? null) || !is_string($arguments['destination'] ?? null) || count($arguments) !== 2)
		{
			throw new OperationException('MEDIA_SOURCE_INVALID', 'Specify one local source and one Joomla destination.');
		}

		$file = $this->source->read($arguments['sourcePath'], $arguments['destination']);
		$previous = $this->observe($arguments['destination']);

		if (($operation === 'create') !== ($previous === null))
		{
			throw new OperationException('MEDIA_TARGET_INVALID', 'Create requires a new file. Update requires an existing file.');
		}

		return $arguments + ['operation' => $operation, 'principal' => $principal->getId(), 'previous' => $previous,
			'bytes' => $file['bytes'], 'sha256' => $file['sha256'], 'mime' => $file['mime']];
	}

	/** @inheritDoc */
	public function preview(array $prepared): array
	{
		return array_intersect_key($prepared, array_flip(['destination', 'bytes', 'sha256', 'mime']));
	}

	/** @inheritDoc */
	public function apply(array $prepared, array $binding, PrincipalInterface $principal, array $execution): array
	{
		$operation = $this->authorize($binding, $principal);

		if (!isset($execution['uuid'], $execution['fingerprint']) || ($prepared['principal'] ?? '') !== $principal->getId()
			|| ($prepared['operation'] ?? '') !== $operation)
		{
			throw new OperationException('PLAN_CHANGED', 'The confirmed upload does not match this execution.');
		}

		// Recheck after the durable claim. Only the buffer that passed this
		// comparison reaches Joomla, even if the source is later replaced.
		$destination = $prepared['destination'];
		$file = $this->source->read($prepared['sourcePath'], $destination);

		if ($file['bytes'] !== $prepared['bytes'] || $file['mime'] !== $prepared['mime']
			|| !hash_equals($prepared['sha256'], $file['sha256']) || $this->observe($destination) !== $prepared['previous'])
		{
			throw new OperationException('PREFLIGHT_CHANGED', 'The media source or destination changed after planning.');
		}

		$path = substr($destination, strlen('local-images:/'));
		$name = basename($path);
		$directory = dirname($path) === '.' ? '' : dirname($path);
		$level = ob_get_level();
		ob_start(static fn (string $buffer): string => '', 4096);
		$previousType = $this->input?->get('mediatypes', null, 'raw');

		try
		{
			// ApiModel selects configured document or image extensions from
			// this native input. All upload limits, plugins and MIME checks remain active.
			$this->input?->set('mediatypes', $file['mime'] === 'application/pdf' ? '3' : '0');
			$model = $this->models->administrator('com_media', 'Api');

			if ($operation === 'create')
			{
				$created = $model->createFile('local-images', $name, $directory, $file['content'], false);

				if ($created !== $name)
				{
					throw new OperationException('MEDIA_WRITE_UNCERTAIN', 'Joomla did not confirm the requested media name.');
				}
			}
			else
			{
				$model->updateFile('local-images', $name, $directory, $file['content']);
			}
		}
		catch (Throwable)
		{
			throw new OperationException('MEDIA_WRITE_UNCERTAIN', 'Inspect the Joomla media destination before another write.');
		}
		finally
		{
			$this->input?->set('mediatypes', $previousType);

			while (ob_get_level() > $level)
			{
				ob_end_clean();
			}
		}

		return ['operation' => $operation, 'destination' => $destination];
	}

	/** @inheritDoc */
	public function verify(array $prepared, array $result, array $binding, PrincipalInterface $principal): array
	{
		$operation = $this->authorize($binding, $principal);

		if ($operation !== $prepared['operation'] || $principal->getId() !== $prepared['principal']
			|| $result !== ['operation' => $operation, 'destination' => $prepared['destination']])
		{
			throw new OperationException('PLAN_CHANGED', 'The upload receipt does not match the approved operation.');
		}

		$observed = $this->observe($prepared['destination']);

		if ($observed === null || $observed['bytes'] !== $prepared['bytes'] || !hash_equals($prepared['sha256'], $observed['sha256']))
		{
			return ['status' => 'uncertain', 'reason' => 'The stored file did not match the approved size and SHA-256 digest.'];
		}

		return ['status' => 'verified'] + $observed;
	}

	/** Require a registered local binding and the corresponding com_media permission. */
	private function authorize(array $binding, PrincipalInterface $principal): string
	{
		if (PHP_SAPI !== 'cli' || !$principal->isLocal() || $principal->getTrack() !== 'cli' || ($binding['track'] ?? '') !== 'cli')
		{
			throw new OperationException('LOCAL_CONSOLE_REQUIRED', 'Local media uploads require the actual Joomla console.');
		}

		$operation = $binding['configuration']['operation'] ?? '';

		if (($binding['handler'] ?? '') !== 'native.media.upload' || !in_array($operation, ['create', 'update'], true)
			|| $binding['configuration'] !== ['operation' => $operation])
		{
			throw new OperationException('BINDING_INVALID', 'Invalid local media operation.');
		}

		if (!$principal->authorise($operation === 'create' ? 'core.create' : 'core.edit', 'com_media'))
		{
			throw new OperationException('PERMISSION_DENIED', 'The current authority may not write this Joomla media file.');
		}

		return $operation;
	}

	/**
	 * Require a real, existing parent directory. Do not follow links or let
	 * getFile() generate thumbnails while checking a proposed replacement.
	 *
	 * @return array{bytes:int,sha256:string}|null Bounded adapter evidence or absence.
	 */
	private function observe(string $destination): ?array
	{
		$relative = substr($destination, strlen('local-images:/'));
		$target = $this->siteRoot . DIRECTORY_SEPARATOR . 'images' . DIRECTORY_SEPARATOR
			. str_replace('/', DIRECTORY_SEPARATOR, $relative);
		clearstatcache(true);

		if (realpath(dirname($target)) !== dirname($target) || !is_dir(dirname($target)) || is_link($target))
		{
			throw new OperationException('MEDIA_TARGET_INVALID', 'Choose an existing local-images directory without symbolic links.');
		}

		if (!file_exists($target))
		{
			return null;
		}

		try
		{
			$before = lstat($target);

			if (!$before || ($before['mode'] & 0170000) !== 0100000 || $before['nlink'] !== 1 || $before['size'] > 1048576)
			{
				throw new OperationException('MEDIA_TARGET_INVALID', 'The target is not a bounded regular file.');
			}

			$model = $this->models->administrator('com_media', 'Api');
			$stream = $model->getAdapter('local-images')->getResource($relative);

			try
			{
				$opened = fstat($stream);
				$hash = hash_init('sha256');

				if (!$opened || $opened['dev'] !== $before['dev'] || $opened['ino'] !== $before['ino']
					|| $opened['nlink'] !== 1 || $opened['size'] !== $before['size']
					|| hash_update_stream($hash, $stream, $before['size'] + 1) !== $before['size'])
				{
					throw new OperationException('MEDIA_TARGET_INVALID', 'The destination changed during inspection.');
				}

				return ['bytes' => $before['size'], 'sha256' => hash_final($hash)];
			}
			finally
			{
				fclose($stream);
			}
		}
		catch (Throwable)
		{
			throw new OperationException('MEDIA_TARGET_INVALID', 'Cannot safely verify the local-images file within the 1 MiB read-back limit.');
		}
	}
}
