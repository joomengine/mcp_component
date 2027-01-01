<?php
/**
 * @package    JoomEngine.Mcp
 * @created    1 January 2027
 * @author     Llewellyn van der Merwe <https://dev.vdm.io>
 * @copyright  Copyright (C) 2027 Vast Development Method. All rights reserved.
 * @license    GNU General Public License version 3 or later; see LICENSE
 */

use Joomla\CMS\Access\Access;
use Joomla\CMS\Table\Asset;
use Joomla\CMS\Table\Extension;
use Joomla\CMS\Table\Usergroup;
use Joomla\CMS\User\User;
use Joomla\CMS\User\UserFactoryInterface;
use Joomla\Database\DatabaseInterface;
use Joomla\Registry\Registry;
use VDM\Component\JoomEngineMcp\Administrator\Domain\OperationException;
use VDM\Component\JoomEngineMcp\Administrator\Security\JoomlaPrincipal;
use VDM\Component\JoomEngineMcp\Administrator\Service\Json;
use VDM\Component\JoomEngineMcp\Administrator\Service\NativeCreateAccess;

require dirname(__DIR__) . '/integration/bootstrap.php';
$base = (string) getenv('MCP_TEST_BASE_URL');
if (preg_match('~\Ahttp://127\.0\.0\.1:[0-9]+\z~D', $base) !== 1)
{
	throw new RuntimeException('The native JCB API fixture requires a loopback HTTP server.');
}

$db = $container->get(DatabaseInterface::class);
$admin = $container->get(UserFactoryInterface::class)->loadUserByUsername('mcp_test_admin');
$app->loadIdentity($admin);
$app->bootComponent('com_joomengine_mcp');
$checks = 0;
$check = static function (bool $ok, string $label) use (&$checks): void
{
	if (!$ok)
	{
		throw new RuntimeException($label);
	}
	$checks++;
	echo 'PASS ' . $label . PHP_EOL;
};
$group = new Usergroup($db);
$user = new User();
$plugin = new Extension($db);
$check($plugin->load(['type' => 'plugin', 'folder' => 'user', 'element' => 'token']), 'Load native token plugin');
$originalParams = $plugin->params;
$originalRules = [];
$rules = static function (string $name, array $grants) use ($db, $group, &$originalRules, $check): void
{
	$asset = new Asset($db);
	$check($asset->loadByName($name), 'Load native asset ' . $name);
	$originalRules[$name] ??= $asset->rules;
	$current = json_decode($asset->rules, true, 64, JSON_THROW_ON_ERROR);
	foreach ($grants as $action => $allow)
	{
		$current[$action][(int) $group->id] = $allow;
	}
	$asset->rules = json_encode($current, JSON_THROW_ON_ERROR);
	$check($asset->store(), 'Set disposable permissions on ' . $name);
	Access::clearStatics();
};
$suffix = bin2hex(random_bytes(8));
$table = $db->quoteName('#__componentbuilder_language_translation');
$owned = static fn (): array => $db->setQuery('SELECT id, source, translation, published FROM ' . $table
	. ' WHERE created_by = ' . (int) $user->id)->loadAssocList('id');
$count = static fn (): int => (int) $db->setQuery('SELECT COUNT(*) FROM ' . $table)->loadResult();
$initial = $count();
try
{
	$group->parent_id = 1;
	$group->title = 'JCB translation fixture ' . $suffix;
	$check($group->check() && $group->store(), 'Create a child of Public');
	$password = bin2hex(random_bytes(24));
	$data = ['name' => 'Translation author', 'username' => 'translation_' . $suffix,
		'email' => 'translation-' . $suffix . '@example.test', 'password' => $password, 'password2' => $password,
		'groups' => [(int) $group->id], 'block' => 0];
	$check($user->bind($data) && $user->save(), 'Create a restricted Joomla user');
	$seed = random_bytes(32);
	foreach (['joomlatoken.token' => base64_encode($seed), 'joomlatoken.enabled' => '1'] as $key => $value)
	{
		$db->setQuery('DELETE FROM ' . $db->quoteName('#__user_profiles') . ' WHERE user_id = ' . (int) $user->id
			. ' AND profile_key = ' . $db->quote($key))->execute();
		$row = (object) ['user_id' => (int) $user->id, 'profile_key' => $key, 'profile_value' => $value, 'ordering' => 1];
		$db->insertObject('#__user_profiles', $row);
	}
	$params = new Registry($originalParams);
	$params->set('allowedUserGroups', [...(array) $params->get('allowedUserGroups', [8]), (int) $group->id]);
	$plugin->params = (string) $params;
	$check($plugin->store(), 'Allow native API tokens for the fixture group');
	$token = base64_encode('sha256:' . (int) $user->id . ':' . hash_hmac('sha256', $seed, $app->get('secret')));
	$rules('root.1', ['core.login.api' => true]);
	$rules('com_componentbuilder', ['core.api' => true, 'language_translation.access' => true,
		'language_translation.create' => false]);

	// Keep credentials in memory and only report status and assertion names.
	$request = static function (string $method, int $status, int $id = 0, ?array $body = null, bool $advertise = false) use ($base, $token, $check): array
	{
		$path = $id > 0 ? '/' . $id : ($method === 'GET' ? '?page%5Blimit%5D=1' : '');
		$curl = curl_init($base . '/api/index.php/v1/componentbuilder/language_translations' . $path);
		$capability = [];
		curl_setopt_array($curl, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 30,
			CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROXY => '', CURLOPT_RETURNTRANSFER => true,
			CURLOPT_HTTPHEADER => ['Accept: application/vnd.api+json', 'Content-Type: application/json', 'X-Joomla-Token: ' . $token],
			CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$capability): int
			{
				if (stripos($line, 'X-JCB-Translation-Source:') === 0)
				{
					$capability[] = trim(explode(':', $line, 2)[1]);
				}
				return strlen($line);
			}]);
		if ($body !== null)
		{
			curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($body, JSON_THROW_ON_ERROR));
		}
		$raw = curl_exec($curl);
		$actual = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
		$check(is_string($raw) && $actual === $status && $capability === ($advertise ? ['create'] : []),
			$method . ' HTTP ' . $actual . ' with expected status ' . $status . ' and source capability ' . ($advertise ? 'create' : 'absent'));
		return $actual === 204 ? [] : json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
	};
	$source = 'JCB native ' . $suffix . ' %s';
	$translation = ['translation0' => ['language' => 'en-GB', 'translation' => 'Delivered to %s']];
	$body = ['source' => $source, 'translation' => $translation, 'access' => 1];
	$request('GET', 200);
	$request('POST', 403, body: $body);
	$check($count() === $initial, 'Read permission alone cannot create a translation');
	$rules('com_componentbuilder', ['language_translation.create' => true, 'language_translation.edit' => true,
		'language_translation.edit.state' => true, 'language_translation.delete' => true]);
	$check(!$user->authorise('core.admin') && !$user->authorise('core.admin', 'com_componentbuilder'), 'The author has no administrative privileges');
	// Joomla 6.2.1 added component API permission checks to its dispatcher.
	$path = '/v1/componentbuilder/language_translations';
	$binding = ['track' => 'api', 'handler' => 'api.request', 'configuration' => ['route' => $path,
		'method' => 'POST', 'operation' => 'create', 'authentication' => 'joomla-api-token']];
	$preflight = static function () use ($container, $user, $binding, $path): void
	{
		$identity = $container->get(UserFactoryInterface::class)->loadUserById((int) $user->id);
		NativeCreateAccess::requireAllowed($binding, ['method' => 'POST', 'path' => $path], new JoomlaPrincipal($identity));
	};
	$rules('com_componentbuilder', ['core.manage' => true, 'core.api' => false]);
	if (version_compare(JVERSION, '6.2.1', '>='))
	{
		$request('POST', 403, body: $body);
		try
		{
			$preflight();
			throw new RuntimeException('Preflight ignored a denied component API permission.');
		}
		catch (OperationException $error)
		{
			$check($error->getIdentifier() === 'NATIVE_CREATE_DENIED' && $count() === $initial, 'Deny missing core.api before claiming a write');
		}
	}
	else
	{
		$preflight();
		$request('GET', 200, advertise: true);
	}
	$rules('com_componentbuilder', ['core.api' => true]);
	$preflight();
	$request('GET', 200, advertise: true);
	foreach (['missing' => [], 'empty' => ['source' => ''], 'blank' => ['source' => " \t "]] as $case => $invalid)
	{
		$request('POST', 400, body: $invalid + ['translation' => $translation]);
		$check($count() === $initial, 'Reject ' . $case . ' source without creating a row');
	}
	$created = $request('POST', 200, body: $body);
	$id = (int) ($created['data']['id'] ?? 0);
	$stored = $owned();
	$check($id > 0 && count($stored) === 1 && ($stored[$id]['source'] ?? null) === $source
		&& Json::canonical(Json::decode($stored[$id]['translation'])) === Json::canonical($translation),
		'Native POST persists the exact source and translation under the restricted user');
	$translation['translation0']['translation'] = 'Sent to %s';
	$request('PATCH', 200, $id, ['source' => 'Replacement', 'translation' => $translation]);
	$item = $request('GET', 200, $id)['data']['attributes'];
	$check($item['source'] === $source && Json::canonical($item['translation']) === Json::canonical($translation),
		'PATCH changes the translation and keeps the original source');
	$request('PATCH', 200, $id, ['published' => -2]);
	$check((int) $owned()[$id]['published'] === -2, 'Trash the owned translation before deletion');
	$request('DELETE', 204, $id);
	$check($owned() === [] && $count() === $initial, 'Native DELETE removes the owned translation');
}
finally
{
	// Also clean up a row if the server saved it before returning an error.
	try
	{
		if (!empty($user->id) && ($ids = array_keys($owned())) !== [])
		{
			$model = $app->bootComponent('com_componentbuilder')->getMVCFactory()->createModel('Language_translation', 'Administrator', ['ignore_request' => true]);
			$model->setCurrentUser($admin);
			$check($model->publish($ids, -2) && $model->delete($ids), 'Remove owned rows through the native model');
		}
	}
	finally
	{
		foreach ($originalRules as $name => $rulesJson)
		{
			$asset = new Asset($db);
			$check($asset->loadByName($name), 'Reload native asset ' . $name);
			$asset->rules = $rulesJson;
			$check($asset->store(), 'Restore native ACL ' . $name);
		}
		$plugin->params = $originalParams;
		$check($plugin->store(), 'Restore token plugin permissions');
		$check(empty($user->id) || $user->delete(), 'Remove the disposable user');
		$check(empty($group->id) || $group->delete((int) $group->id), 'Remove the disposable group');
		Access::clearStatics();
	}
}
echo json_encode(['checks' => $checks, 'joomla' => JVERSION, 'nativeJcbAcl' => true], JSON_THROW_ON_ERROR) . PHP_EOL;
