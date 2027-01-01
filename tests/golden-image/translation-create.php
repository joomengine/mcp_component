<?php
/**
 * @package    JoomEngine.Mcp
 * @created    1 January 2027
 * @author     Llewellyn van der Merwe <https://dev.vdm.io>
 * @copyright  Copyright (C) 2027 Vast Development Method. All rights reserved.
 * @license    GNU General Public License version 3 or later; see LICENSE
 */

use Joomla\CMS\User\UserFactoryInterface;
use Joomla\Database\DatabaseInterface;
use VDM\Component\JoomEngineMcp\Administrator\Database\JoomlaStore;
use VDM\Component\JoomEngineMcp\Administrator\Service\JcbLanguageTranslation;
use VDM\Component\JoomEngineMcp\Administrator\Service\Json;

require dirname(__DIR__) . '/integration/bootstrap.php';
require dirname(__DIR__) . '/integration/HttpFixture.php';
$app->bootComponent('com_joomengine_mcp');
$db = $container->get(DatabaseInterface::class);
$store = new JoomlaStore($db);
$admin = $container->get(UserFactoryInterface::class)->loadUserByUsername('mcp_test_admin');
$app->loadIdentity($admin);
$client = new HttpFixture((string) getenv('MCP_TEST_BASE_URL'), trim(file_get_contents((string) getenv('MCP_TEST_TOKEN_FILE'))));
$checks = 0;
$check = static function (bool $condition, string $message) use (&$checks): void
{
	if (!$condition)
	{
		throw new RuntimeException($message);
	}
	$checks++;
	echo 'PASS ' . $message . PHP_EOL;
};

// Resolve the actual synchronized names instead of constructing catalogue IDs.
$provider = $store->one('provider', ['name' => 'jcb.installed']);
$actions = [];
foreach ($store->find('binding', ['provider_id' => (int) $provider['id'], 'track' => 'api'], 10000) as $binding)
{
	$config = Json::decode($binding['configuration']);
	if (!in_array($config['route'] ?? '', ['/v1/componentbuilder/language_translations', '/v1/componentbuilder/language_translations/:id'], true))
	{
		continue;
	}
	$operation = $config['operation'];
	$actions[$operation] = $store->one('action', ['id' => (int) $binding['action_id']])['name'];
	if ($operation === 'create')
	{
		$check(JcbLanguageTranslation::isCreate($config) && !JcbLanguageTranslation::blocksCreate($config)
			&& in_array('source', $config['api_form']['schema']['required'], true), 'Catalogue refresh detects native source creation');
	}
}
$source = 'MCP original ' . bin2hex(random_bytes(12)) . ' %s';
$stored = static fn (): array => $db->setQuery($db->createQuery()->select($db->quoteName(['id', 'source', 'components', 'translation']))
	->from($db->quoteName('#__componentbuilder_language_translation'))->where($db->quoteName('source') . ' = ' . $db->quote($source)))->loadAssocList();
$translation = ['translation0' => ['language' => 'nl-NL', 'translation' => 'Verstuurd naar %s']];
$components = ['1c20aec5-bf1a-44e7-9deb-d1c920ca591d'];
$grantId = null;

$write = static function (string $operation, array $input) use ($actions, $client, $check, $store): int
{
	$plan = $client->tool('joomla_action_write_plan', ['action' => $actions[$operation], 'transport' => 'api',
		'input' => $input, 'idempotencyKey' => Json::uuid()]);
	$apply = ['confirmationToken' => $plan['confirmationToken']];
	$result = $client->tool('joomla_write_apply', $apply);
	$verification = $result['verification'];
	$check($verification['status'] === 'verified', $operation . ' verified by independent API read-back');
	$check($store->one('lease', ['owner_uuid' => $result['executionId']]) === null, $operation . ' releases its lease');
	$replay = $client->tool('joomla_write_apply', $apply);
	$check($replay['idempotentReplay'] && $replay['executionId'] === $result['executionId'], $operation . ' replays the original execution');

	return (int) $verification['id'];
};

try
{
	$client->initialize();
	$permission = $client->tool('joomla_permission_request', ['toolsets' => ['jcb.write'], 'duration' => '30-minutes',
		'reason' => 'Disposable installed source creation regression']);
	$grant = $client->tool('joomla_permission_approve', ['requestId' => $permission['requestId'], 'acknowledgement' => $permission['acknowledgement']]);
	$grantId = $grant['id'] ?? $grant['grantId'];
	$id = $write('create', ['data' => ['components' => array_map('strtoupper', $components)] + compact('source', 'translation')]);
	$rows = $stored();
	$check($id > 0 && count($rows) === 1 && (int) $rows[0]['id'] === $id && $rows[0]['source'] === $source
		&& Json::decode($rows[0]['components']) === $components
		&& Json::canonical(Json::decode($rows[0]['translation'])) === Json::canonical($translation),
		'One row stores the exact approved source, component GUID and named translation');
	$translation['translation0']['translation'] = 'Verzonden naar %s';
	$write('update', ['id' => $id, 'data' => ['translation' => $translation]]);
	$rows = $stored();
	$check(count($rows) === 1 && (int) $rows[0]['id'] === $id && $rows[0]['source'] === $source
		&& Json::decode($rows[0]['components']) === $components
		&& Json::canonical(Json::decode($rows[0]['translation'])) === Json::canonical($translation),
		'Translation-only edit preserves the source and association in storage');
	$write('update', ['id' => $id, 'data' => ['published' => -2]]);
	$write('delete', ['id' => $id]);
	$check($stored() === [], 'No disposable source remains');
}
finally
{
	try
	{
		if ($grantId !== null)
		{
			$client->tool('joomla_permission_revoke', ['grantId' => $grantId]);
		}
		$client->disconnect();
	}
	finally
	{
		$ids = array_map('intval', array_column($stored(), 'id'));
		if ($ids !== [])
		{
			$model = $app->bootComponent('com_componentbuilder')->getMVCFactory()->createModel('Language_translation', 'Administrator', ['ignore_request' => true]);
			$model->setCurrentUser($admin);
			$check($model->publish($ids, -2) && $model->delete($ids) && $stored() === [], 'Remove owned records left after failure');
		}
	}
}
echo Json::encode(['checks' => $checks, 'joomla' => JVERSION, 'translationCreate' => true]) . PHP_EOL;
