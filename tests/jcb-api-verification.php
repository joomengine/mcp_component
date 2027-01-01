<?php
/**
 * @package    JoomEngine.Mcp
 * @created    2 October 2026
 * @author     Llewellyn van der Merwe <https://dev.vdm.io>
 * @copyright  Copyright (C) 2026 Vast Development Method. All rights reserved.
 * @license    GNU General Public License version 3 or later; see LICENSE
 */

use Http\Client\HttpClient;
use Nyholm\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use VDM\Component\JoomEngineMcp\Administrator\Domain\OperationException;
use VDM\Component\JoomEngineMcp\Administrator\Handler\ApiHandler;
use VDM\Component\JoomEngineMcp\Administrator\Handler\ApiRequestBuilder;
use VDM\Component\JoomEngineMcp\Administrator\Protocol\ToolDispatcher;
use VDM\Component\JoomEngineMcp\Administrator\Security\Authorizer;
use VDM\Component\JoomEngineMcp\Administrator\Security\Envelope;
use VDM\Component\JoomEngineMcp\Administrator\Security\SchemaValidator;
use VDM\Component\JoomEngineMcp\Administrator\Service\ActionExecutor;
use VDM\Component\JoomEngineMcp\Administrator\Service\ApiWriteVerification;
use VDM\Component\JoomEngineMcp\Administrator\Service\Catalogue;
use VDM\Component\JoomEngineMcp\Administrator\Service\HandlerRegistry;
use VDM\Component\JoomEngineMcp\Administrator\Service\Json;
use VDM\Component\JoomEngineMcp\Administrator\Service\JcbLanguageTranslation;
use VDM\Component\JoomEngineMcp\Administrator\Service\Settings;
use VDM\Component\JoomEngineMcp\Administrator\State\Audit;
use VDM\Component\JoomEngineMcp\Administrator\State\Executions;
use VDM\Component\JoomEngineMcp\Administrator\State\Permissions;
use VDM\Component\JoomEngineMcp\Tests\Support\MemoryStore;
use VDM\Component\JoomEngineMcp\Tests\Support\Principal;

require dirname(__DIR__) . '/admin/autoload.php';
require __DIR__ . '/Support/MemoryStore.php';
require __DIR__ . '/Support/Principal.php';
set_error_handler(static function (int $severity, string $message, string $file, int $line): never
{
	throw new ErrorException($message, 0, $severity, $file, $line);
});
$checks = 0;
$check = static function (bool $value, string $message) use (&$checks): void
{
	$checks++;

	if (!$value)
	{
		throw new RuntimeException($message);
	}
};
$seed = Json::decode(file_get_contents(dirname(__DIR__) . '/admin/data/catalogue-seed.json'))['entities'];
$guid = '9cfb0aca-8c0f-4a04-b2b0-a369ed5c260e';
$contracts = ['fields' => [
	'published' => ['representation' => 'integer'],
	'options' => ['representation' => 'json', 'properties' => [
		'rows' => ['representation' => 'array', 'items' => ['representation' => 'object',
			'properties' => ['enabled' => ['representation' => 'integer']]]]]],
], 'request_only' => ['add_php']];

/** Independent responses exercise the complete approval, claim and settlement path. */
$fixture = static function (string $identity, array $record, array $mutation, bool $deleted = false, array $generation = [], array $form = []) use ($seed, $contracts): array
{
	$rows = $seed;
	$key = $identity === 'integer' ? 'id' : ($identity === 'guid' ? 'guid' : 'key');
	$kind = $identity === 'integer' ? 'positive-integer' : ($identity === 'guid' ? 'guid' : 'unique-key');
	$schemaIds = [];
	$actions = [];

	foreach ($rows['action'] as &$action)
	{
		if (str_starts_with($action['name'], 'content.categories.'))
		{
			$operation = substr($action['name'], strrpos($action['name'], '.') + 1);
			$action['name'] = 'generated.widgets.' . $operation;
			$actions[$action['id']] = $operation;
			$schemaIds[$action['input_schema_id']] = $operation;
		}
	}
	unset($action);
	$idSchema = $identity === 'integer' ? ['type' => 'integer', 'minimum' => 1]
		: ['type' => 'string', 'minLength' => 1, 'maxLength' => 255];

	foreach ($rows['schema'] as &$schema)
	{
		if (isset($schemaIds[$schema['id']]))
		{
			$operation = $schemaIds[$schema['id']];
			$properties = $operation === 'create' ? [] : [$key => $idSchema];
			$required = array_keys($properties);

			if (in_array($operation, ['create', 'update'], true))
			{
				$properties['data'] = ['type' => 'object', 'minProperties' => 1, 'additionalProperties' => true];

				if ($operation === 'create' && isset($generation['guid']))
				{
					$properties['data']['properties'] = ['guid' => ['type' => 'string', 'format' => 'uuid']];
					$properties['data']['required'] = ['guid'];
				}
				$required[] = 'data';
			}
			$schema['document'] = Json::encode(['type' => 'object', 'properties' => (object) $properties,
				'required' => $required, 'additionalProperties' => false]);
		}
	}
	unset($schema);
	$readBindingId = null;

	foreach ($rows['binding'] as &$binding)
	{
		if (isset($actions[$binding['action_id']]) && $binding['track'] === 'api')
		{
			$operation = $actions[$binding['action_id']];
			$config = Json::decode($binding['configuration']);
			$config['route'] = '/v1/example/widgets' . ($operation === 'create' ? '' : '/:' . $key);
			$config['route_parameters'] = $operation === 'create' ? [] : [['name' => $key, 'kind' => $kind]];
			$config['body_defaults'] = (object) [];
			$config['query_defaults'] = (object) [];
			$config['preserve_fields'] = [];
			$config['read_action'] = 'generated.widgets.get';
			$config['api_form'] = ['verification' => $contracts, 'generation' => $generation] + $form;

			if ($form !== [])
			{
				$config['response_shape'] = 'jsonapi';
				$config['route'] = '/v1/componentbuilder/language_translations' . ($operation === 'create' ? '' : '/:id');
			}

			$binding['configuration'] = Json::encode($config);
			$binding['params'] = Json::encode(['verification' => ['operation' => $operation, 'read_action' => 'generated.widgets.get',
				'primary_key' => $key, 'input_key' => $key, 'read_input_key' => $key, 'identity_type' => $identity]]);
			$binding['definition'] = Json::encode(['nativeRoute' => ['route' => $config['route'],
				'controller' => 'widgets.' . ($operation === 'get' ? 'displayItem' : $operation), 'defaults' => ['component' => 'com_example']]]);

			if ($operation === 'get')
			{
				$readBindingId = $binding['id'];
			}
		}
	}
	unset($binding);
	$http = new class implements HttpClient
	{
		/** @var array Independent item read-back. */
		public array $record = [];
		/** @var array Accepted mutation item. */
		public array $mutation = [];
		/** @var bool Whether deletion makes the item unavailable. */
		public bool $deleted = false;
		/** @var int Native writes performed. */
		public int $writes = 0;
		/** @var array Captured requests without headers or credentials. */
		public array $requests = [];
		/** @var ?Closure Callback simulating a definition change during the native mutation. */
		public ?Closure $afterWrite = null;
		/** @inheritDoc */
		public function sendRequest(RequestInterface $request): ResponseInterface
		{
			$method = $request->getMethod();
			$this->requests[] = ['method' => $method, 'path' => $request->getUri()->getPath(), 'body' => (string) $request->getBody()];

			if ($method === 'GET' && $this->deleted && $this->writes > 0)
			{
				return new Response(404, ['Content-Type' => 'application/vnd.api+json'], Json::encode(['errors' => [['status' => '404']]]));
			}

			if ($method !== 'GET')
			{
				$this->writes++;

				if ($this->afterWrite !== null)
				{
					($this->afterWrite)();
				}
			}
			$item = $method === 'GET' ? $this->record : $this->mutation;

			return new Response($method === 'DELETE' ? 204 : 200, ['Content-Type' => 'application/vnd.api+json'],
				$method === 'DELETE' ? '' : Json::encode(['data' => ['id' => $item['id'] ?? '87', 'attributes' => $item]]));
		}
	};
	$http->record = $record;
	$http->mutation = $mutation;
	$http->deleted = $deleted;
	$store = new MemoryStore($rows);
	$principal = new Principal('joomla:17', 'api', [1]);
	$settings = new Settings(['api_base' => 'https://joomla.example/api/index.php']);
	$schemas = new SchemaValidator();
	$catalogue = new Catalogue($store, new Authorizer(), $principal, $schemas, $settings,
		static fn (string $name): bool => true, static fn (string $entity, string $handler): bool => true);
	$clock = static fn (): int => 1900000000;
	$audit = new Audit($store, $principal, $clock);
	$permissions = new Permissions($store, $principal, $catalogue, $settings, $audit, $clock);
	$state = new Executions($store, $principal, new Envelope(str_repeat('s', 32)), $permissions, $settings, $audit, $clock);
	$builder = new ApiRequestBuilder();
	$handler = new ApiHandler($http, $builder, $settings, 'test-token', static fn (): string => 'unused');
	$executor = new ActionExecutor($catalogue, $schemas, $principal, new HandlerRegistry(['api.request' => $handler]), $permissions, $state, $audit, $settings, $builder);
	$request = $permissions->request(['toolsets' => ['structure.write'], 'duration' => '30-minutes', 'reason' => 'Generated API read-back contract tests']);
	$permissions->approve($request['requestId'], $request['acknowledgement']);
	$dispatcher = new ToolDispatcher($catalogue, $executor, $permissions, $schemas, $principal, $settings);

	return compact('http', 'store', 'catalogue', 'executor', 'state', 'dispatcher', 'key', 'readBindingId');
};
$run = static function (array $fixture, string $operation, array $input, string $status) use ($check): array
{
	$plan = $fixture['executor']->plan('generated.widgets.' . $operation, $input, Json::uuid());
	$check($fixture['http']->writes === 0, 'Planning never performs a mutation.');
	$result = $fixture['executor']->apply($plan['confirmationToken']);
	$check($result['verification']['status'] === $status, 'Unexpected generated verification: ' . Json::encode($result['verification']));
	$check($fixture['http']->writes === 1, 'Apply performs exactly one write.');
	$check(($fixture['store']->find('lease') === []) === ($status !== 'uncertain'), 'Uncertain generated writes retain their lease.');
	$count = count($fixture['http']->requests);
	$replay = $fixture['executor']->apply($plan['confirmationToken']);
	$check($replay['idempotentReplay'] && count($fixture['http']->requests) === $count, 'Reapplying never performs new read or mutation I/O.');

	return $result;
};

foreach (['integer' => 87, 'guid' => $guid, 'string' => '0012'] as $type => $identity)
{
	$key = $type === 'integer' ? 'id' : ($type === 'guid' ? 'guid' : 'key');
	$record = [$key => $identity, 'name' => 'Example', 'published' => '1'];
	$f = $fixture($type, $record, $record);
	$run($f, 'create', ['data' => ['name' => 'Example', 'published' => 1]], 'verified');
	$check(end($f['http']->requests)['path'] === '/api/index.php/v1/example/widgets/' . $identity, 'Created identity selects its exact declared read route.');
	$run($fixture($type, $record, $record), 'update', [$key => $identity, 'data' => ['published' => 1]], 'verified');
	$run($fixture($type, $record, [], true), 'delete', [$key => $identity], 'verified');
	$wrong = array_replace($record, [$key => $type === 'integer' ? 88 : ($type === 'guid' ? Json::uuid() : '12')]);
	$run($fixture($type, $wrong, $record), 'create', ['data' => ['name' => 'Example']], 'uncertain');
}
$run($fixture('guid', ['guid' => strtoupper($guid), 'name' => 'Example'], ['guid' => $guid]), 'update',
	['guid' => $guid, 'data' => ['name' => 'Example']], 'verified');
$f = $fixture('guid', ['guid' => $guid, 'name' => 'Example'], ['name' => 'Example']);
$run($f, 'create', ['data' => ['guid' => $guid, 'name' => 'Example']], 'verified');
$run($fixture('guid', ['name' => 'Example'], ['name' => 'Example']), 'create', ['data' => ['name' => 'Example']], 'uncertain');
$run($fixture('guid', ['guid' => $guid, 'name' => 'Example'], ['guid' => 'not-a-guid']), 'create', ['data' => ['name' => 'Example']], 'uncertain');
$f = $fixture('guid', ['guid' => $guid, 'name' => 'Example'], ['guid' => Json::uuid()]);
$run($f, 'update', ['guid' => $guid, 'data' => ['name' => 'Example']], 'uncertain');
$check(count(array_filter($f['http']->requests, static fn (array $request): bool => $request['method'] === 'GET')) === 2,
	'A mismatched mutation identity prevents a read of a different resource.');
$f = $fixture('guid', ['guid' => Json::uuid(), 'name' => 'Example'], ['guid' => $guid]);
try
{
	$f['executor']->plan('generated.widgets.update', ['guid' => $guid, 'data' => ['name' => 'Example']], Json::uuid());
	throw new RuntimeException('A snapshot of another resource must be rejected.');
}
catch (OperationException $error)
{
	$check($error->getIdentifier() === 'PRECONDITION_CHANGED' && $f['http']->writes === 0,
		'A mismatched GUID snapshot prevents creating an executable write plan.');
}
$f = $fixture('guid', ['guid' => $guid, 'name' => 'Example', 'add_php' => 1], ['guid' => $guid]);
$result = $run($f, 'create', ['data' => ['name' => 'Example', 'add_php' => 1, 'write_only' => 'inert fixture']], 'partial');
$check($result['verification']['requestOnlyFields'] === ['add_php'] && $result['verification']['unobservableFields'] === ['write_only']
	&& $result['verification']['matchedFields'] === ['name'], 'Request-only controls are distinct from matched and unobservable saved fields.');

$f = $fixture('guid', ['guid' => $guid, 'name' => 'Example'], ['guid' => $guid]);
$write = $f['catalogue']->action('generated.widgets.create');
$read = $f['catalogue']->action('generated.widgets.get');
$check(ApiWriteVerification::compare($write, $read, 'options', ['rows' => [['enabled' => 1]]], '{"rows":[{"enabled":"1"}]}') === true,
	'Declared recursive integer representations verify independently stored JSON.');
foreach ([
	['rows' => [['enabled' => '01']]], ['rows' => [['enabled' => true]]], ['rows' => [['enabled' => 1, 'additional' => 'value']]],
	['rows' => (object) ['0' => ['enabled' => 1]]], ['rows' => [['enabled' => 1], ['enabled' => 1]]],
] as $observed)
{
	$check(ApiWriteVerification::compare($write, $read, 'options', ['rows' => [['enabled' => 1]]], $observed) === false,
		'Declared child conversion never hides malformed values or changed shape.');
}
$check(ApiWriteVerification::compare($write, $read, 'untyped', ['value' => 1], ['value' => '1']) === false,
	'Undeclared nested numeric fields retain exact JSON comparison.');
$named = $write;
$named['binding']['configuration']['api_form']['verification']['fields']['named'] = ['representation' => 'json', 'ordered' => true,
	'additionalProperties' => ['representation' => 'object', 'properties' => ['enabled' => ['representation' => 'integer']]]];
$desired = ['row1' => ['enabled' => 1], 'row2' => ['enabled' => 0]];
$check(ApiWriteVerification::compare($named, $read, 'named', $desired, ['row1' => ['enabled' => '1'], 'row2' => ['enabled' => '0']]) === true
	&& ApiWriteVerification::compare($named, $read, 'named', $desired, ['row2' => ['enabled' => '0'], 'row1' => ['enabled' => '1']]) === false,
	'Declared ordered named subform rows retain their identity and order.');
$changed = $read;
$changed['binding']['configuration']['route'] = '/v1/other/widgets/:guid';
$check(ApiWriteVerification::compare($write, $changed, 'published', 1, '1') === null,
	'A customized foreign read does not inherit native form comparison contracts.');
$check(ApiWriteVerification::identity('0012', 'integer') === null && ApiWriteVerification::identity('0012', 'string') === '0012'
	&& ApiWriteVerification::identity('1e2', 'integer') === null && ApiWriteVerification::identity(true, 'integer') === null,
	'Identity comparison never invents numeric equivalence for typed string keys.');

$f = $fixture('guid', ['guid' => $guid, 'name' => 'Example'], ['guid' => $guid]);
$plan = $f['executor']->plan('generated.widgets.create', ['data' => ['name' => 'Example']], Json::uuid());
$binding = $f['store']->one('binding', ['id' => $f['readBindingId']]);
$config = Json::decode($binding['configuration']);
$config['route'] = '/v1/other/widgets/:guid';
$f['store']->update('binding', ['configuration' => Json::encode($config)], ['id' => $f['readBindingId']]);
try
{
	$f['executor']->apply($plan['confirmationToken']);
	throw new RuntimeException('A changed independent read must invalidate its plan.');
}
catch (OperationException $error)
{
	$check($error->getIdentifier() === 'PLAN_STALE' && $f['http']->writes === 0,
		'Changing the independent read after approval is rejected before mutation.');
}
$f = $fixture('guid', ['guid' => $guid, 'name' => 'Example'], ['guid' => $guid]);
$f['http']->afterWrite = static function () use ($f): void
{
	$binding = $f['store']->one('binding', ['id' => $f['readBindingId']]);
	$config = Json::decode($binding['configuration']);
	$config['route'] = '/v1/other/widgets/:guid';
	$f['store']->update('binding', ['configuration' => Json::encode($config)], ['id' => $f['readBindingId']]);
};
$run($f, 'create', ['data' => ['name' => 'Example']], 'uncertain');
$check(count($f['http']->requests) === 1, 'A changed verification definition after mutation is retained as uncertain without using the changed route.');

// A disabled native translation source is omitted during Joomla filtering, not erased.
$translationForm = ['provenance' => ['model' => 'language_translation', 'form' => 'language_translation'],
	'fields' => ['source' => ['disabled' => true, 'readonly' => true]]];
foreach ([[], ['source' => null]] as $omittedSource)
{
	$f = $fixture('integer', ['id' => 87, 'source' => 'Sent to %s', 'name' => 'Translation'], ['id' => 87], false, [], $translationForm);
	$plan = $f['executor']->plan('generated.widgets.update', ['id' => 87, 'data' => ['name' => 'Translation'] + $omittedSource], Json::uuid());
	$check($plan['operation']['preservedFields'] === ['source'], 'The plan discloses preservation of the existing source.');
	$result = $f['executor']->apply($plan['confirmationToken']);
	$writes = array_values(array_filter($f['http']->requests, static fn (array $request): bool => $request['method'] === 'PATCH'));
	$body = Json::decode($writes[0]['body']);
	$check(array_key_exists('source', $body) && $body['source'] === null, 'The native PATCH explicitly suppresses disabled source backfill.');
	$check($result['verification']['status'] === 'verified' && $result['verification']['preservedFields'] === ['source']
		&& in_array('source', $result['verification']['matchedFields'], true) && $f['store']->find('lease') === [],
		'The original source is independently verified and successful writes release their lease.');
	$count = count($f['http']->requests);
	$check($f['executor']->apply($plan['confirmationToken'])['idempotentReplay'] && count($f['http']->requests) === $count,
		'Replaying an approved translation update never submits it again.');
}
$f = $fixture('integer', ['id' => 87, 'source' => 'Sent to %s', 'name' => 'Translation'], ['id' => 87], false, [], $translationForm);
foreach (['New source', ''] as $source)
{
	try
	{
		$f['executor']->plan('generated.widgets.update', ['id' => 87, 'data' => ['source' => $source]], Json::uuid());
		throw new RuntimeException('A disabled source change must not be planned.');
	}
	catch (OperationException $error)
	{
		$check($error->getIdentifier() === 'INVALID_INPUT' && $f['http']->writes === 0
			&& $f['store']->find('plan') === [] && $f['store']->find('lease') === [], 'Disabled source changes fail before any claim or mutation.');
	}
}
foreach ([['source' => 'Changed'], []] as $observedSource)
{
	$f = $fixture('integer', ['id' => 87, 'source' => 'Sent to %s', 'name' => 'Translation'], ['id' => 87], false, [], $translationForm);
	$plan = $f['executor']->plan('generated.widgets.update', ['id' => 87, 'data' => ['name' => 'Translation']], Json::uuid());
	$f['http']->afterWrite = static function () use ($f, $observedSource): void
	{
		$f['http']->record = ['id' => 87, 'name' => 'Translation'] + $observedSource;
	};
	$result = $f['executor']->apply($plan['confirmationToken']);
	$check($result['verification']['status'] === 'uncertain' && count($f['store']->find('lease')) === 1,
		'Changed or unobservable source preservation retains uncertainty and the lease.');
}
$f = $fixture('integer', ['id' => 87, 'name' => 'Translation'], ['id' => 87], false, [], $translationForm);
try
{
	$f['executor']->plan('generated.widgets.update', ['id' => 87, 'data' => ['name' => 'Translation']], Json::uuid());
	throw new RuntimeException('A missing original source must not be planned.');
}
catch (OperationException $error)
{
	$check($error->getIdentifier() === 'PREFLIGHT_FAILED' && $f['http']->writes === 0 && $f['store']->find('lease') === [],
		'Missing original source fails before claim with a preservation diagnostic.');
}

// A known legacy create failure is diagnosed before claiming any write.
foreach ([['source' => 'New translation'], ['name' => 'No source']] as $data)
{
	$f = $fixture('integer', [], [], false, [], $translationForm + ['source_create_disabled' => true]);
	try
	{
		$f['executor']->plan('generated.widgets.create', ['data' => $data], Json::uuid());
		throw new RuntimeException('Legacy disabled-source creation must fail before claim.');
	}
	catch (OperationException $error)
	{
		$check($error->getIdentifier() === 'PREFLIGHT_FAILED' && $f['http']->writes === 0
			&& $f['store']->find('lease') === [] && $f['store']->find('plan') === [], 'A legacy create contract fails before mutation or lease acquisition.');
	}
}
$f = $fixture('integer', [], [], false, [], $translationForm + ['source_create_disabled' => false]);
$check(isset($f['executor']->plan('generated.widgets.create', ['data' => ['source' => 'Native API enabled this field']], Json::uuid())['confirmationToken']),
	'An observed native source-form adjustment permits creating a plan after catalogue refresh.');

foreach ([['name' => 'Missing'], ['source' => ''], ['source' => " \t\n"], ['source' => null], ['source' => 1],
	['source' => false], ['source' => ['new']], ['source' => 'Valid', 'id' => 87], ['source' => 'Valid', 'a_id' => 87]] as $invalid)
{
	$bad = $fixture('integer', [], [], false, [], $translationForm + ['source_create_disabled' => false]);
	try
	{
		$bad['executor']->plan('generated.widgets.create', ['data' => $invalid], Json::uuid());
		throw new RuntimeException('Invalid translation source or identity entered an approved plan.');
	}
	catch (OperationException $error)
	{
		$check($error->getIdentifier() === 'INVALID_INPUT' && $bad['http']->requests === []
			&& $bad['store']->find('plan') === [] && $bad['store']->find('lease') === [], 'Invalid creation data fails before any API call or lease.');
	}
}
$createConfig = $f['catalogue']->action('generated.widgets.create')['binding']['configuration'];
foreach ([$translationForm, [], ['source_create_disabled' => false, 'provenance' => ['form' => 'other']]] as $unknown)
{
	$check(JcbLanguageTranslation::blocksCreate(['api_form' => $unknown] + $createConfig),
		'Unknown or stale native form evidence cannot authorize a translation create.');
}
foreach ([['body_defaults' => ['source' => 'Injected']], ['body_policy' => 'optional']] as $override)
{
	try
	{
		(new ApiRequestBuilder())->build(['data' => ['source' => 'Approved']], $override + $createConfig);
		throw new RuntimeException('A binding cannot replace a translation source.');
	}
	catch (OperationException $error)
	{
		$check($error->getIdentifier() === 'BINDING_INVALID', 'A customized binding must still require the approved source.');
	}
}

$configuration = $f['catalogue']->action('generated.widgets.update')['binding']['configuration'];
foreach ([['route' => '/v1/example/language_translations/:id'], ['method' => 'PUT'], ['authentication' => 'other-token'],
	['api_form' => array_replace_recursive($translationForm, ['provenance' => ['form' => 'other']])],
	['api_form' => array_replace_recursive($translationForm, ['fields' => ['source' => ['disabled' => false]]])],
	['api_form' => array_replace_recursive($translationForm, ['fields' => ['source' => ['readonly' => false]]])],
	['route_parameters' => [['name' => 'id', 'kind' => 'unique-key']]]] as $foreign)
{
	$check(!JcbLanguageTranslation::preservesSource(array_replace($configuration, $foreign)),
		'A foreign or changed native binding never inherits source preservation by its display name.');
}

// Customized verification controls cannot waive immutable source read-back.
$f = $fixture('integer', ['id' => 87, 'source' => 'Sent to %s', 'name' => 'Translation'], ['id' => 87], false, [], $translationForm);
$resolved = $f['catalogue']->action('generated.widgets.update');
$config = $resolved['binding']['configuration'];
$config['api_form']['verification']['request_only'][] = 'source';
$f['store']->update('binding', ['configuration' => Json::encode($config)], ['id' => $resolved['binding']['id']]);
$f['catalogue']->refresh();
$plan = $f['executor']->plan('generated.widgets.update', ['id' => 87, 'data' => ['name' => 'Translation']], Json::uuid());
$f['http']->afterWrite = static function () use ($f): void { $f['http']->record['source'] = 'Changed'; };
$result = $f['executor']->apply($plan['confirmationToken']);
$check($result['verification']['status'] === 'uncertain' && $result['verification']['differentFields'] === ['source'],
	'Even a request-only descriptor cannot suppress preservation verification for the source.');

// Primary GUID generation is part of the approved input, never an apply-time effect.
$generation = ['guid' => ['kind' => 'guid', 'on' => 'create', 'format' => 'uuid-v4']];
$f = $fixture('guid', [], [], false, $generation);
$key = '4c6d8985-7dc1-7e6d-b197-c2f732f3559d';
$input = ['data' => ['name' => 'Example']];
$dry = $f['executor']->plan('generated.widgets.create', $input, $key, true);
$generated = $dry['operation']['generatedFields']['guid']['value'];
$check(preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/D', $generated) === 1
	&& $dry['operation']['generatedFields']['guid']['source'] === 'installed-native-form'
	&& $f['http']->writes === 0 && $f['store']->find('plan') === [], 'Dry planning discloses a v4 primary GUID without storing a plan or mutating.');
$first = $f['executor']->plan('generated.widgets.create', $input, $key);
$second = $f['executor']->plan('generated.widgets.create', $input, strtoupper($key));
$check($first['operation']['generatedFields'] === $second['operation']['generatedFields']
	&& $first['operation']['fingerprint'] === $second['operation']['fingerprint'],
	'Repeated planning with the same normalized operation key binds the same identity and fingerprint.');
$stored = $f['state']->resolve($first['confirmationToken']);
$check($stored['payload']['input']['data']['guid'] === $generated,
	'The generated primary GUID is frozen in the encrypted approved form input.');
$f['http']->record = $f['http']->mutation = ['guid' => $generated, 'name' => 'Example'];
$result = $f['executor']->apply($first['confirmationToken']);
$count = count($f['http']->requests);
$replay = $f['executor']->apply($second['confirmationToken']);
$check($result['verification']['status'] === 'verified' && $result['verification']['id'] === $generated
	&& $replay['idempotentReplay'] && $f['http']->writes === 1 && count($f['http']->requests) === $count,
	'Two approved plans with the same generated identity execute once and replay the same independent verification.');
$other = $f['executor']->plan('generated.widgets.create', $input, Json::uuid(), true);
$check($other['operation']['generatedFields']['guid']['value'] !== $generated, 'A new operation key creates a different primary GUID.');
$explicit = $f['executor']->plan('generated.widgets.create', ['data' => ['name' => 'Example', 'guid' => $guid]], Json::uuid(), true);
$check(!isset($explicit['operation']['generatedFields']), 'An explicitly supplied primary GUID is preserved and never regenerated.');
$update = $f['executor']->plan('generated.widgets.update', ['guid' => $generated, 'data' => ['name' => 'Example']], Json::uuid(), true);
$check(!isset($update['operation']['generatedFields']), 'Updates never generate a new identity even when create generation metadata is present.');
$description = $f['executor']->describe('generated.widgets.create');
$check($description['nativeForm']['generation'] === $generation && isset($description['inputSchema']),
	'Generated action descriptions expose the installed native form and generation contract.');
$relations = $fixture('guid', ['guid' => $guid], ['guid' => $guid], false, ['parent_guid' => ['kind' => 'guid', 'on' => 'create', 'format' => 'uuid-v4']]);
$relation = $relations['executor']->plan('generated.widgets.create', ['data' => ['name' => 'Example']], Json::uuid(), true);
$check(!isset($relation['operation']['generatedFields']), 'Relationship GUID policies can never create or guess another resource identity.');

// A real wire JSON object remains an object through the generic tool schema.
$f = $fixture('guid', [], [], false, $generation);
$wire = Json::native(Json::decode(Json::encode(['action' => 'generated.widgets.create', 'transport' => 'api',
	'idempotencyKey' => Json::uuid(), 'input' => ['data' => new stdClass()]]), false));
$check($wire['input']['data'] instanceof stdClass, 'Empty wire data is retained as an object rather than a JSON list.');
$dry = $f['dispatcher']->call('joomla_action_write_plan', $wire + ['dryRun' => true]);
$generated = $dry['operation']['generatedFields']['guid']['value'];
$check($f['http']->writes === 0 && $f['store']->find('plan') === [],
	'An empty native form with only a required primary GUID is fully prepared through the tool schema without mutation.');
$plan = $f['dispatcher']->call('joomla_action_write_plan', $wire);
$stored = $f['state']->resolve($plan['confirmationToken']);
$check($stored['payload']['input']['data'] === ['guid' => $generated],
	'Empty-object tool planning freezes precisely the required generated GUID.');
$f['http']->record = $f['http']->mutation = ['guid' => $generated];
$result = $f['dispatcher']->call('joomla_write_apply', ['confirmationToken' => $plan['confirmationToken']]);
$count = count($f['http']->requests);
$replay = $f['dispatcher']->call('joomla_write_apply', ['confirmationToken' => $plan['confirmationToken']]);
$check($result['verification']['status'] === 'verified' && $result['verification']['matchedFields'] === ['guid']
	&& $replay['idempotentReplay'] && $f['http']->writes === 1 && count($f['http']->requests) === $count,
	'The empty-object wire tool plan applies once, independently verifies its GUID and replays without new I/O.');

// The native item exposes the GUID lists and named translation rows as attributes.
// A POST echo alone cannot prove the approved source or its associations survived.
$createForm = $translationForm + ['source_create_disabled' => false];
foreach (['missing', 'mismatched', 'wrong type', 'wrong route'] as $broken)
{
	$f = $fixture('integer', [], [], false, [], $createForm);
	$binding = $f['catalogue']->action('generated.widgets.create')['binding'];
	$config = $binding['configuration'];
	$params = $binding['params'];

	if ($broken === 'missing')
	{
		unset($config['read_action']);
		$params = (object) [];
	}
	elseif ($broken === 'mismatched')
	{
		$config['read_action'] = 'other.get';
	}
	elseif ($broken === 'wrong type')
	{
		$params['verification']['identity_type'] = 'guid';
	}
	else
	{
		$binding = $f['catalogue']->action('generated.widgets.get')['binding'];
		$config = $binding['configuration'];
		$config['route'] = '/v1/other/widgets/:id';
		$params = $binding['params'];
	}

	$f['store']->update('binding', ['configuration' => Json::encode($config), 'params' => Json::encode($params)], ['id' => $binding['id']]);
	$f['catalogue']->refresh();

	try
	{
		$f['executor']->plan('generated.widgets.create', ['data' => ['source' => 'Read this back']], Json::uuid());
		throw new RuntimeException('An invalid item read entered an approved plan.');
	}
	catch (OperationException $error)
	{
		$check($error->getIdentifier() === 'PREFLIGHT_FAILED' && $f['http']->requests === []
			&& $f['store']->find('lease') === [] && $f['store']->find('plan') === [], 'Reject unsafe translation verification before claim: ' . $broken);
	}
}

foreach (['create', 'update'] as $operation)
{
	$f = $fixture('integer', ['id' => 87, 'source' => 'Message', 'components' => [$guid]], ['id' => 87], false, [], $createForm);
	$input = $operation === 'create' ? ['data' => ['source' => 'Message']] : ['id' => 87];
	foreach (['components' => [42], 'plugins' => [null], 'modules' => ['invalid']] as $name => $invalid)
	{
		$input['data'][$name] = $invalid;
		try
		{
			$f['executor']->plan('generated.widgets.' . $operation, $input, Json::uuid());
			throw new RuntimeException('Invalid translation selector entered an approved plan.');
		}
		catch (OperationException $error)
		{
			$check($error->getIdentifier() === 'INVALID_INPUT' && $f['http']->writes === 0, 'Reject malformed GUIDs in ' . $name);
		}
		unset($input['data'][$name]);
	}
	$input['data']['components'] = [strtoupper($guid)];
	$run($f, $operation, $input, 'verified');
	$write = array_values(array_filter($f['http']->requests, static fn (array $request): bool => $request['method'] !== 'GET'))[0];
	$check(Json::decode($write['body'])['components'] === [$guid], 'Canonicalize a translation selector before the native ' . $operation);
}

$createData = ['source' => 'Sent to %s', 'components' => [$guid], 'modules' => [Json::uuid()], 'plugins' => [Json::uuid()],
	'translation' => ['translation0' => ['language' => 'nl-NL', 'translation' => 'Verstuurd naar %s']]];
$created = ['id' => 87] + $createData;
$f = $fixture('integer', $created, $created, false, [], $createForm);
$result = $run($f, 'create', ['data' => $createData], 'verified');
$check(array_diff(array_keys($createData), $result['verification']['matchedFields']) === []
	&& !isset($result['verification']['preservedFields'])
	&& array_column($f['http']->requests, 'method') === ['POST', 'GET'],
	'Creation independently verifies the new source, translation and each GUID list without claiming to preserve an existing source.');
foreach (['source' => 'Sent to %d', 'translation' => array_values($createData['translation']), 'components' => [Json::uuid()]] as $name => $changed)
{
	$f = $fixture('integer', [$name => $changed] + $created, $created, false, [], $createForm);
	$result = $run($f, 'create', ['data' => $createData], 'uncertain');
	$check($result['verification']['differentFields'] === [$name], 'A changed translation field remains uncertain: ' . $name);
}
foreach ([[], ['source' => 'Filtered']] as $observedSource)
{
	$observed = $observedSource + array_diff_key($created, ['source' => true]);
	$f = $fixture('integer', $observed, $created, false, [], $createForm);
	$binding = $f['catalogue']->action('generated.widgets.create')['binding'];
	$config = $binding['configuration'];
	$config['api_form']['verification']['request_only'][] = 'source';
	$f['store']->update('binding', ['configuration' => Json::encode($config)], ['id' => $binding['id']]);
	$f['catalogue']->refresh();
	$result = $run($f, 'create', ['data' => $createData], 'uncertain');
	$check($result['verification'][$observedSource === [] ? 'unobservableFields' : 'differentFields'] === ['source'],
		'Even a customized request-only control cannot waive independent verification of a created source.');
}

echo Json::encode(['checks' => $checks, 'generatedApiVerification' => 'passed with recording API and transactional state doubles',
	'liveJoomla' => 'not run by this unit suite']) . PHP_EOL;
restore_error_handler();
