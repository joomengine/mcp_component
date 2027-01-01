<?php
/**
 * @package    JoomEngine.Mcp
 * @created    17 September 2026
 * @author     Llewellyn van der Merwe <https://dev.vdm.io>
 * @copyright  Copyright (C) 2026 Vast Development Method. All rights reserved.
 * @license    GNU General Public License version 3 or later; see LICENSE
 */
use VDM\Component\JoomEngineMcp\Administrator\Contract\HandlerInterface;
use VDM\Component\JoomEngineMcp\Administrator\Contract\PrincipalInterface;
use VDM\Component\JoomEngineMcp\Administrator\Security\Authorizer;
use VDM\Component\JoomEngineMcp\Administrator\Security\BindingValidator;
use VDM\Component\JoomEngineMcp\Administrator\Service\HandlerRegistry;
use VDM\Component\JoomEngineMcp\Administrator\Service\LocalMediaSource;


spl_autoload_register(static function (string $class): void
{
	$prefix = 'VDM\\Component\\JoomEngineMcp\\Administrator\\';

	if (str_starts_with($class, $prefix))
	{
		$path = dirname(__DIR__) . '/admin/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';

		if (is_file($path))
		{
			require $path;
		}
	}
});

$passed = 0;
$failed = 0;
$check = static function (bool $condition, string $name) use (&$passed, &$failed): void
{
	if ($condition)
	{
		$passed++;
		echo 'PASS ' . $name . PHP_EOL;
	}
	else
	{
		$failed++;
		fwrite(STDERR, 'FAIL ' . $name . PHP_EOL);
	}
};
$rejects = static function (callable $operation, string $name) use ($check): void
{
	try
	{
		$operation();
		$check(false, $name);
	}
	catch (InvalidArgumentException | RuntimeException $exception)
	{
		$check(true, $name);
	}
};

/** Test-local identity exercises view levels separately from mutation ACL. */
$principal = new class implements PrincipalInterface
{
	/** @var bool Whether the fixture may mutate. */
	public bool $write = false;

	/** @return string Stable test identity. */
	public function getId(): string
	{
		return 'joomla:42';
	}

	/** @return string Restricted API track. */
	public function getTrack(): string
	{
		return 'api';
	}

	/** @return bool Never a trusted local identity. */
	public function isLocal(): bool
	{
		return false;
	}

	/** @return int[] Viewing levels, deliberately distinct from group IDs. */
	public function getViewLevels(): array
	{
		return [1, 7];
	}

	/** @return bool Fixture ACL with separately controlled writes. */
	public function authorise(string $action, string $asset): bool
	{
		return $action !== 'mcp.write' || $this->write;
	}
};

/** Test-local handler proves only registered objects can execute. */
$handler = new class implements HandlerInterface
{
	/** @return array<string,mixed> The validated fixture result. */
	public function execute(array $arguments, array $binding, PrincipalInterface $principal): array
	{
		return ['arguments' => $arguments, 'principal' => $principal->getId()];
	}
};
$registry = new HandlerRegistry(['api.request' => $handler, 'console.command' => $handler, 'native.media.upload' => $handler]);
$validator = new BindingValidator($registry);
$authorizer = new Authorizer();
$row = ['published' => 1, 'provider_published' => 1, 'access' => 7, 'provider_access' => 1, 'effect' => 'read'];
$check($authorizer->canView($row, $principal), 'authorized view-level discovery');
$hidden = array_replace($row, ['access' => 2]);
$check(!$authorizer->canView($hidden, $principal), 'group-like ID cannot substitute for authorized view level');
$check(!$authorizer->canView(array_replace($row, ['provider_published' => 0]), $principal), 'disabled provider is hidden');
$check(!$authorizer->canView(array_replace($row, ['published' => 0]), $principal), 'unpublished action is hidden');
$check(!$authorizer->canView(array_replace($row, ['provider_access' => 3]), $principal), 'provider access also constrains child');
$rejects(static function () use ($authorizer, $hidden, $principal): void
{
	$authorizer->requireExecution($hidden, $principal);
}, 'hidden direct invocation is denied');
$write = array_replace($row, ['effect' => 'write']);
$rejects(static function () use ($authorizer, $write, $principal): void
{
	$authorizer->requireExecution($write, $principal);
}, 'visibility alone cannot authorize writes');
$principal->write = true;
$authorizer->requireExecution($write, $principal);
$check(true, 'explicit write ACL authorizes execution predicate');
$binding = ['handler' => 'api.request', 'track' => 'api', 'method' => 'GET', 'route' => '/v1/content/articles/{id}'];
$validator->validate($binding, 'api');
$check($validator->expandRoute($binding['route'], ['id' => 42]) === '/v1/content/articles/42', 'typed route expansion');

foreach (['https://other.example/v1/users', '//other.example/v1/users', '/v1/../users', '/v1/%2e%2e/users', '/v1/users?token=x', "/v1/users\r\nHost:x", '/v1/users#x', '/v1/users//42'] as $route)
{
	$rejects(static function () use ($validator, $route): void
	{
		$validator->validateRoute($route);
	}, 'reject noncanonical route ' . json_encode($route));
}

foreach (['../users', '42/../users', '%2fusers', '', [], null] as $value)
{
	$rejects(static function () use ($validator, $binding, $value): void
	{
		$validator->expandRoute($binding['route'], ['id' => $value]);
	}, 'reject unsafe path argument ' . json_encode($value));
}

foreach (['php', 'sql', 'shell', 'class', 'file', 'url', 'baseUrl'] as $key)
{
	$rejects(static function () use ($validator, $binding, $key): void
	{
		$validator->validate(array_replace($binding, [$key => 'unsafe']), 'api');
	}, 'reject executable binding key ' . $key);
}

$rejects(static function () use ($validator, $binding): void
{
	$validator->validate(array_replace($binding, ['track' => 'cli']), 'api');
}, 'request cannot cross into local track');
foreach (['console.command', 'native.media.upload'] as $localHandler)
{
	$rejects(static function () use ($validator, $localHandler): void
	{
		$validator->validate(['handler' => $localHandler, 'track' => 'api'], 'api');
	}, $localHandler . ' cannot bind to HTTP authority');
}
$rejects(static function () use ($registry): void
{
	$registry->get('unregistered.class');
}, 'unknown handler is never dynamically instantiated');
$rejects(static function (): void
{
	new HandlerRegistry(['arbitrary' => new stdClass()]);
}, 'registry rejects non-handler objects');

// A trusted console still has to respect the operator's source policy.
$base = realpath(sys_get_temp_dir()) . '/mcp-sources-' . bin2hex(random_bytes(8));
$root = $base . '/approved';
$other = $base . '/approved-other';
$destination = 'local-images:/news/photo.jpg';
$jpeg = "\xff\xd8\xff\xe0media";
mkdir($root, 0700, true);
mkdir($other, 0700);

try
{
	file_put_contents($root . '/photo.jpeg', $jpeg);
	file_put_contents($other . '/outside.jpg', $jpeg);
	symlink($other, $root . '/folder');
	symlink($root . '/photo.jpeg', $root . '/alias.jpg');
	link($other . '/outside.jpg', $root . '/hard.jpg');
	$policy = ['allowedRoots' => [$root], 'maxBytes' => strlen($jpeg), 'allowedMimeTypes' => ['image/jpeg']];

	foreach ([['allowedRoots' => []], ['allowedRoots' => ['/']], ['allowedRoots' => ['relative']],
		['allowedRoots' => [$root . '/folder']], ['allowedMimeTypes' => []], ['allowedMimeTypes' => ['text/plain']],
		['maxBytes' => 0], ['maxBytes' => 786433], ['maxBytes' => null], ['unknown' => true]] as $i => $invalid)
	{
		$rejects(static fn () => new LocalMediaSource($invalid + $policy), 'reject invalid upload policy ' . $i);
	}

	$reader = new LocalMediaSource($policy);
	$file = $reader->read($root . '/photo.jpeg', $destination);
	$check($file['content'] === $jpeg && $file['bytes'] === strlen($jpeg) && $file['sha256'] === hash('sha256', $jpeg)
		&& $file['mime'] === 'image/jpeg', 'local file size, format, content and digest refer to the same bytes');
	foreach ([$other . '/outside.jpg', $root . '/../approved-other/outside.jpg', $root . '/./photo.jpeg',
		$root . '/folder/outside.jpg', $root . '/alias.jpg', $root . '/hard.jpg', $root . '/missing.jpg',
		'file://' . $root . '/photo.jpeg', "photo\0.jpg", 'photo.jpeg'] as $i => $source)
	{
		$rejects(static fn () => $reader->read($source, $destination), 'reject unsafe local source ' . $i);
	}
	foreach (['local-images:/../photo.jpg', 'local-images:/p%2f.jpg', 'local-images:/file.php.jpg',
		'local-images:/photo.JPG', 'local-images:/photo.png', 'other:/photo.jpg'] as $target)
	{
		$rejects(static fn () => $reader->read($root . '/photo.jpeg', $target), 'reject unsafe or mismatched destination ' . $target);
	}
	file_put_contents($root . '/file.pdf', '%PDF-1.4');
	$rejects(static fn () => $reader->read($root . '/file.pdf', 'local-images:/file.pdf'), 'reject disallowed MIME type');
	foreach (['', 'invalid', $jpeg . 'x'] as $i => $bytes)
	{
		file_put_contents($root . '/photo.jpeg', $bytes);
		$rejects(static fn () => $reader->read($root . '/photo.jpeg', $destination), 'reject empty, forged or oversized file ' . $i);
	}
}
finally
{
	foreach ([$root, $other] as $folder)
	{
		foreach (glob($folder . '/*') as $entry)
		{
			unlink($entry);
		}
		rmdir($folder);
	}
	rmdir($base);
}

echo json_encode(['passed' => $passed, 'failed' => $failed, 'liveJoomla' => 'not run'], JSON_PRETTY_PRINT) . PHP_EOL;
exit($failed === 0 ? 0 : 1);
