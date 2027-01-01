<?php
/**
 * @package    JoomEngine.Mcp
 * @license    GNU General Public License version 3 or later; see LICENSE
 */

use VDM\Component\JoomEngineMcp\Administrator\Service\Json;

require __DIR__ . '/bootstrap.php';
$app->bootComponent('com_joomengine_mcp');
require __DIR__ . '/StdioFixture.php';

$checks = 0;
$check = static function (bool $ok, string $label) use (&$checks): void
{
	if (!$ok)
	{
		throw new RuntimeException($label);
	}

	$checks++;
	echo 'PASS ' . $label . "\n";
};

$folder = 'mcp-media-' . bin2hex(random_bytes(8));
$staging = realpath(sys_get_temp_dir()) . '/' . $folder;
$images = JPATH_ROOT . '/images/' . $folder;
$tool = 'joomla_media_file_upload_plan';
$policy = 'JOOMLA_MCP_LOCAL_MEDIA_UPLOADS';
$original = getenv($policy);
$client = null;
$grant = null;
// Pad the two valid images with a PNG text chunk to the reported 300,439
// bytes. Only the pixel differs, so a size-only check cannot detect a swap.
$photo = static function (string $pixel): string
{
	$image = base64_decode($pixel, true);
	$chunk = 'tEXt' . str_pad("Comment\0", 300439 - strlen($image) - 12, 'x');

	return substr($image, 0, -12) . pack('N', strlen($chunk) - 4) . $chunk . hash('crc32b', $chunk, true) . substr($image, -12);
};
$png = $photo('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
$replacement = $photo('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+ip1sAAAAASUVORK5CYII=');
$pdf = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n2 0 obj\n<< /Type /Pages /Count 0 /Kids [] >>\nendobj\n"
	. "xref\n0 3\n0000000000 65535 f \n0000000009 00000 n \n0000000058 00000 n \ntrailer\n<< /Size 3 /Root 1 0 R >>\nstartxref\n110\n%%EOF\n";

try
{
	putenv($policy);
	$client = new StdioFixture();
	$check(!in_array($tool, array_column($client->sdk()->listTools()->tools, 'name'), true), 'No local file tool without explicit console policy');
	$client->disconnect();
	$client = null;
	$check(mkdir($staging, 0700) && mkdir($images, 0700), 'Prepare isolated source and existing Joomla media directory');
	putenv($policy . '=' . Json::encode(['allowedRoots' => [$staging], 'maxBytes' => 750000, 'allowedMimeTypes' => ['image/png', 'application/pdf']]));
	$client = new StdioFixture();
	$check(in_array($tool, array_column($client->sdk()->listTools()->tools, 'name'), true), 'Installed console advertises the opted-in media planner');
	$input = static fn (string $operation, string $name): array => ['operation' => $operation, 'sourcePath' => $staging . '/' . $name,
		'destination' => 'local-images:/' . $folder . '/' . $name, 'idempotencyKey' => Json::uuid()];
	$denied = static function (string $name, array $arguments, string $code) use ($client): bool
	{
		$response = $client->sdk()->callTool($name, $arguments);

		return $response->isError && (Json::decode($response->content[0]->text)['error']['code'] ?? '') === $code;
	};
	$approve = static function (string $duration) use ($client): array
	{
		$request = $client->tool('joomla_permission_request', ['toolsets' => ['media.write'], 'duration' => $duration,
			'reason' => 'Disposable local media fixture']);

		return $client->tool('joomla_permission_approve', ['requestId' => $request['requestId'], 'acknowledgement' => $request['acknowledgement']]);
	};

	$check($denied($tool, $input('create', 'photo.png'), 'PERMISSION_REQUIRED'), 'A local grant is required before any source lookup');
	$grant = $approve('once');
	file_put_contents($staging . '/photo.png', $png);
	$revoked = $client->tool($tool, $input('create', 'photo.png'));
	$client->tool('joomla_permission_revoke', ['grantId' => $grant['id']]);
	$grant = null;
	unlink($staging . '/photo.png');
	$check($denied('joomla_write_apply', ['confirmationToken' => $revoked['confirmationToken']], 'GRANT_UNAVAILABLE')
		&& !file_exists($images . '/photo.png'), 'Revocation is checked before reopening a missing local file');

	$grant = $approve('once');
	file_put_contents($staging . '/photo.png', $png);
	$check($denied($tool, $input('update', 'photo.png'), 'MEDIA_TARGET_INVALID'), 'Updating an absent destination fails before claim');
	$stale = $client->tool($tool, $input('create', 'photo.png'));
	file_put_contents($staging . '/photo.png', $replacement);
	$check($denied('joomla_write_apply', ['confirmationToken' => $stale['confirmationToken']], 'PREFLIGHT_CHANGED')
		&& !file_exists($images . '/photo.png'), 'Same-size source replacement prevents the confirmed creation');

	foreach ([['create', 'photo.png', $png], ['create', 'leaflet.pdf', $pdf], ['update', 'photo.png', $replacement]] as [$operation, $name, $content])
	{
		file_put_contents($staging . '/' . $name, $content);
		$arguments = $input($operation, $name);

		if ($operation === 'update')
		{
			$linked = array_replace($arguments, ['destination' => 'local-images:/' . $folder . '/linked.png']);
			$check(symlink($staging . '/photo.png', $images . '/linked.png') && $denied($tool, $linked, 'MEDIA_TARGET_INVALID'),
				'The local images adapter cannot update a symbolic link');
			unlink($images . '/linked.png');
			$check(link($images . '/photo.png', $images . '/linked.png') && $denied($tool, $arguments, 'MEDIA_TARGET_INVALID'),
				'The local images adapter cannot update a hard-linked destination');
			unlink($images . '/linked.png');

			$beforeEdit = $client->tool($tool, $input('update', $name));
			$external = substr_replace($png, 'z', 128, 1);
			file_put_contents($images . '/' . $name, $external);
			$check($denied('joomla_write_apply', ['confirmationToken' => $beforeEdit['confirmationToken']], 'PREFLIGHT_CHANGED')
				&& file_get_contents($images . '/' . $name) === $external, 'An intervening same-size edit prevents replacement of the target');
			file_put_contents($images . '/' . $name, $png);
		}

		$plan = $client->tool($tool, $arguments);
		$details = $plan['operation']['details'];
		$check($details['destination'] === $arguments['destination'] && $details['bytes'] === strlen($content)
			&& $details['sha256'] === hash('sha256', $content), "Plan binds the exact Joomla target and bytes for $operation $name");
		$apply = ['confirmationToken' => $plan['confirmationToken']];
		$result = $client->tool('joomla_write_apply', $apply);
		$check(($result['verification']['status'] ?? '') === 'verified' && file_get_contents($images . '/' . $name) === $content,
			"Joomla stores and independently verifies the approved bytes for $operation $name");
		$replay = $client->tool('joomla_write_apply', $apply);
		$check($replay['idempotentReplay'] === true && $replay['executionId'] === $result['executionId'],
			"Replaying $operation $name returns the existing execution");
		$wire = Json::encode([$plan, $result, $replay]);
		$check(strlen($wire) < 8192 && !str_contains($wire, $staging) && !str_contains($wire, base64_encode($content)),
			"Private source and file data stay out of $operation $name responses");

		if ($grant['duration'] === 'once')
		{
			$grant = null;
			$check($denied($tool, $input('update', $name), 'PERMISSION_REQUIRED'),
				'The confirmed creation consumes the one-operation media grant');
			$grant = $approve('30-minutes');
		}

		$check($denied($tool, $input('create', $name), 'MEDIA_TARGET_INVALID'), "Create cannot overwrite $name");
	}

	$client->sdk()->ping();
	$check($client->sdk()->isConnected(), 'Native media operations preserve stdio framing');
}
finally
{
	try
	{
		if ($grant !== null)
		{
			$client->tool('joomla_permission_revoke', ['grantId' => $grant['id']]);
		}
	}
	finally
	{
		$client?->disconnect();
		putenv($original === false ? $policy : $policy . '=' . $original);

		foreach ([$staging, $images] as $directory)
		{
			foreach (['photo.png', 'leaflet.pdf', 'linked.png'] as $name)
			{
				if (is_link($directory . '/' . $name) || is_file($directory . '/' . $name))
				{
					unlink($directory . '/' . $name);
				}
			}

			if (is_dir($directory))
			{
				rmdir($directory);
			}
		}
	}
}

echo Json::encode(['checks' => $checks, 'joomla' => JVERSION, 'actualMcpStdio' => true]) . PHP_EOL;
