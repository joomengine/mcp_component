# Native language translation creation and edits

[Issue #46](https://github.com/joomengine/mcp_component/issues/46) covered two ways
to hit a disabled source field. Joomla fills in missing columns on PATCH.
[Component PR #47](https://github.com/joomengine/mcp_component/pull/47) suppresses
that backfill with a transport-only null and verifies the existing source.
POST needs the actual source text. A null cannot create it.

## Supported installations

Install JCB with [the native API change](https://github.com/extension-builder/joomla/pull/82),
then refresh Operations or run `php cli/joomla.php joomla:mcp:jcb-sync`.
The administrator XML remains locked. Only a new API POST makes the source
writable and required. The existing safe HTML filter and controller permissions
still apply. On edit, JCB removes the source from form binding, including any
backfilled or explicitly submitted value.

The PHP synchronizer inspects the exact component, controller, form and model.
It requires the declared create policy and literal form adjustments. The
[TypeScript MCP](https://github.com/joomengine/joomla-mcp/pull/95) checks the
authenticated collection's `X-JCB-Translation-Source: create` response header.
Neither client tests availability with a write. The unmodified JCB 6.2.1
package does not provide this capability. Never resubmit an uncertain write
before reconciling it in Operations.

## Installed regression

The golden-image workflow runs three independent checks against disposable rows.

1. `language-translations.php` reproduces the legacy PATCH failure, checks
   that blocked creation does not claim a write and verifies the original
   edit adapter, replay and cleanup.
2. After the native JCB upgrade and synchronization, `translation-create-acl.php`
   checks the native API with a non-administrator. Read access alone yields
   no capability and cannot create. Check the dispatcher’s API grant on
   Joomla 6.2.1 and compatibility with older dispatchers. After granting
   create, missing, empty
   and blank sources must fail without a row. The test saves, reads, edits,
   trashes and deletes a translation, then restores the account and ACLs.
3. `translation-create.php` uses authenticated MCP plans and approvals. It
   checks the exact source, an uppercase component GUID normalized to lowercase
   and a named Dutch translation in
   the database, including the %s placeholder. Each operation requires
   verified read-back, lease release and idempotent replay.

Local reproduction on Joomla 6.2.1 with PHP 8.4.27 and MariaDB 11.8 gave HTTP
500 on the original JCB 6.2.1 create. Installing the component at
`a1d39ada76aadf1c5d461bea302e6f8dd8d5354e` passed 43 native checks and 16 MCP
checks. Both TypeScript transports also completed the lifecycle against that
installation, including the restricted reader. This verifies the tested source
revision. Distribution still requires releases of the affected projects.
