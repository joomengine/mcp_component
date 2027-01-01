<?php
/**
 * @package    JoomEngine.Mcp
 * @created    29 October 2026
 * @author     Llewellyn van der Merwe <https://dev.vdm.io>
 * @copyright  Copyright (C) 2026 Vast Development Method. All rights reserved.
 * @license    GNU General Public License version 3 or later; see LICENSE
 */
namespace VDM\Component\JoomEngineMcp\Administrator\Service;


use VDM\Component\JoomEngineMcp\Administrator\Domain\OperationException;


/**
 * Accept a source once on native creation and preserve it on subsequent edits.
 *
 * Joomla's API backfills omitted table columns before form validation. An explicit
 * null suppresses that backfill, then Registry/Form filtering omits the disabled
 * source entirely. The native model loads the existing row before binding the
 * filtered data, so the source remains unchanged and must be verified afterwards.
 *
 * @since 1.0.11
 */
final class JcbLanguageTranslation
{
	/** @var string[] Native multi-select fields that store ordered GUIDs. @since [[[NEXT_VERSION]]] */
	public const SELECTORS = ['components', 'modules', 'plugins'];

	/**
	 * Preserve selection order while normalizing the case of native JCB GUIDs.
	 *
	 * @param mixed $values Submitted or independently read selector values.
	 * @return ?array Canonical GUID list or null for an invalid selector.
	 * @since [[[NEXT_VERSION]]]
	 */
	public static function guids(mixed $values): ?array
	{
		if (!is_array($values) || !array_is_list($values) || count($values) > 1000)
		{
			return null;
		}

		foreach ($values as $index => $value)
		{
			$guid = ApiWriteVerification::identity($value, 'guid');

			if ($guid === null)
			{
				return null;
			}

			$values[$index] = $guid;
		}

		return $values;
	}

	/**
	 * Identify the native JCB collection POST independently of its form version.
	 *
	 * @param array $configuration Source-fingerprinted native API configuration.
	 * @return bool Whether this request creates a translation.
	 * @since [[[NEXT_VERSION]]]
	 */
	public static function isCreate(array $configuration): bool
	{
		return ($configuration['method'] ?? '') === 'POST'
			&& ($configuration['operation'] ?? '') === 'create'
			&& ($configuration['route'] ?? '') === '/v1/componentbuilder/language_translations'
			&& ($configuration['authentication'] ?? '') === 'joomla-api-token';
	}

	/**
	 * Require affirmative support from the synchronized native form.
	 *
	 * @param array $configuration Installed API configuration.
	 * @return bool Whether the create contract is absent or unsupported.
	 * @since 1.0.11
	 */
	public static function blocksCreate(array $configuration): bool
	{
		$form = $configuration['api_form'] ?? [];

		return self::isCreate($configuration)
			&& (($form['source_create_disabled'] ?? true) !== false
				|| ($form['provenance']['form'] ?? '') !== 'language_translation'
				|| strtolower($form['provenance']['model'] ?? '') !== 'language_translation');
	}

	/**
	 * Validate the actual outgoing body even for administrator-customized schemas.
	 *
	 * @param array $configuration Installed API configuration.
	 * @param ?array $body Native create data after binding defaults.
	 * @throws OperationException When the source or record identity is invalid.
	 * @return void
	 * @since [[[NEXT_VERSION]]]
	 */
	public static function validateCreate(array $configuration, ?array $body): void
	{
		if (self::blocksCreate($configuration))
		{
			throw new OperationException('PREFLIGHT_FAILED', 'The installed JCB API form has no confirmed support for creating source strings. Install JCB with API source creation support and synchronize the installed API catalogue.');
		}

		if (($configuration['body_policy'] ?? '') !== 'required' || array_key_exists('source', (array) ($configuration['body_defaults'] ?? [])))
		{
			throw new OperationException('BINDING_INVALID', 'Translation source must come from the approved request body.');
		}

		if (!is_string($body['source'] ?? null) || preg_match('/\S/u', $body['source']) !== 1)
		{
			throw new OperationException('INVALID_INPUT', 'Creating a language translation requires a nonblank source string.');
		}

		if (array_key_exists('id', $body) || array_key_exists('a_id', $body))
		{
			throw new OperationException('INVALID_INPUT', 'Omit record identifiers when creating a language translation.');
		}
	}

	/**
	 * Limit the compatibility rule to the observed native translation form.
	 *
	 * @param array $configuration Authorized, installed API binding configuration.
	 * @return bool Whether this PATCH needs immutable-source preservation.
	 * @since 1.0.11
	 */
	public static function preservesSource(array $configuration): bool
	{
		$form = $configuration['api_form'] ?? [];

		return ($configuration['method'] ?? '') === 'PATCH'
			&& preg_match('~\A/v1/componentbuilder/language_translations?/:id\z~D', $configuration['route'] ?? '') === 1
			&& ($configuration['route_parameters'] ?? []) === [['name' => 'id', 'kind' => 'positive-integer']]
			&& ($configuration['operation'] ?? '') === 'update'
			&& ($configuration['authentication'] ?? '') === 'joomla-api-token'
			&& ($configuration['response_shape'] ?? '') === 'jsonapi'
			&& ($form['provenance']['form'] ?? '') === 'language_translation'
			&& strtolower($form['provenance']['model'] ?? '') === 'language_translation'
			&& ($form['fields']['source']['disabled'] ?? false) === true
			&& ($form['fields']['source']['readonly'] ?? false) === true;
	}

	/**
	 * Suppress native API backfill without turning null into an intended write.
	 *
	 * @param array $body Approved mutable form values.
	 * @param array $current Independently read and approval-bound existing record.
	 * @return array Native request body; the source is not a requested mutation.
	 * @throws OperationException When the source cannot be safely preserved.
	 * @since 1.0.11
	 */
	public static function body(array $body, array $current): array
	{
		if (array_key_exists('source', $body) && $body['source'] !== null)
		{
			throw new OperationException('INVALID_INPUT', 'The language translation source is read-only. Omit source when editing its translations.');
		}

		if (!isset($current['source']) || !is_string($current['source']))
		{
			throw new OperationException('PREFLIGHT_FAILED', 'The native language translation read did not expose its source string; this update cannot safely preserve it.');
		}

		$body['source'] = null;

		return $body;
	}
}
