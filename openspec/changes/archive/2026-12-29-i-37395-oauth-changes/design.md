# Design

## Context

The module already has the parts this change builds on: per-admin OAuth 2.1 with PKCE S256, single-use authorization handoffs, hashed opaque tokens, rotating refresh tokens with replay detection, a check of the caller's current Admin permissions on every call, the wildcard grant (`scopes_json` NULL means "every tool the role allows"), and discovery metadata built by `Model/Url/PublicUrlBuilder`. A refresh already keeps a wildcard grant and its write flag (`RefreshTokenRotator`), and it narrows a wildcard to the client's tool list when the client has one. For a selection it clears the write flag when no selected tool writes, and `AccessTokenIssuer` derives a selection's granted scope from the selected tools; both change below.

The token grid (`Controller/Adminhtml/Token/*`, `TokenGridCollection`, `magebit_mcp_token_listing.xml`) sits behind `Magebit_Mcp::mcp_tokens` and shows every user's connections. `TokenRepository::revoke()` is idempotent, and the grid's single revoke reports success even for a row a refresh has already revoked. `ConfigGet` reads one field at one scope, refuses secret paths with `forbidden`, and returns values of any length. `Model/Tool/Schema/Preset/Pagination` declares `page` and `page_size` for tools that list.

What blocks standard MCP clients, and what the store needs beyond that, is described in proposal.md. Each fork change below is the smallest edit of the existing class that owns the behaviour, because the fork is rebased on every upstream release.

## Goals / Non-Goals

**Goals:**

- Local and hosted MCP clients connect with the MCP URL and a client ID, and no user fixes a callback port.
- The consent page records the user's tool and changes choices, and only served tools are offered.
- Users who may connect manage their own connections on the existing Connections page, and no revoke reports success for a connection that still works.
- `system.whoami` and `system.config.get` cover the store's everyday reads, and tools get shared result limits.

**Non-Goals:**

- Client ID Metadata Documents, Dynamic Client Registration and protocol revisions after `2025-06-18`.
- Any change to the per-call request log, rate limiting or the bearer pipeline.
- Removing the shared-connector mode or Admin-issued tokens. Shared mode gets a setting; refusing Admin-issued tokens for other users stays in the consuming store.
- Moving the other `system.*` tools to the shared result limits or to compact JSON. The consuming store turns them off.
- Hiding prompts by the caller's permissions or the connection's tool grant. A prompt is hidden only when its tools are turned off or not registered.
- A command-line option for public clients. Admins create them in the Admin.

## Decisions

### Public client = empty secret hash

A client is public when `client_secret_hash` is the empty string. The Admin "new client" form gets a choice between a client with a secret (the default, as now) and a public client. For a public client the save action stores an empty hash and the created page shows the client ID and says there is no secret. The token endpoint's `authenticateClient()` reads `client_id` from HTTP Basic or the body as now, then returns a public client without checking a secret. A client with a hash still needs the matching secret, and a missing secret is still `invalid_client`.

Alternative: a new `is_public` column. Rejected: a schema change for a flag the existing column already expresses. Rotating the secret of a public client gives it a secret and so makes it confidential; that is an explicit admin action and is accepted.

### `resource` check in the two endpoints

Both controllers compare `resource`, when present, with `PublicUrlBuilder::getResourceUrl()`, ignoring a trailing slash. The public authorize controller does it in `validateProtocolParams()`, after the redirect URI is validated, so the error goes back to the client by redirect. The token controller does it before dispatching the grant type, so it covers both grants. Tokens stay opaque and are only accepted by this server's bearer pipeline, so refusing another `resource` is all the binding RFC 8707 needs here.

### `iss` from the issuer the resource metadata advertises

`iss` is `PublicUrlBuilder::getIssuerUrl()`, the value in `authorization_servers`. It is added in both redirect helpers: the public authorize controller's error redirect and the Admin consent controller's `redirectToClient()`, which serves approval, denial and gate refusals. Both get `PublicUrlBuilder` through their constructors.

### Loopback matching on the string

`RedirectUriValidator::isAllowed()` treats each registered URI by its form. A registered URI that starts with `http://127.0.0.1` or `http://localhost` followed by `:`, `/` or the end gets only the port rule: the validator splits it into the part up to the host and the rest, drops a registered `:port` from the rest, and accepts the requested URI only if it is `<prefix>:<port><rest>` with `<port>` matching `[1-9][0-9]{0,4}` and at most 65535. The byte-exact comparison is not tried for these registrations, so a requested loopback URI without a port is refused. Every other registered URI keeps the byte-exact comparison. Nothing is parsed with `parse_url`, so PHP and a browser cannot read the requested URI differently. The validator is the only redirect check of the authorize and consent controllers, so both get the rule. The token endpoint keeps its own byte-exact comparison with the URI stored on the code.

### Handoff lifetime constant

`AuthorizeHandoffStorage::DEFAULT_TTL_SECONDS` becomes 600. The handoff stays single-use: it is consumed on the consent decision.

### Consent choices on the form, written to the existing columns

- **Served and selectable tools.** `ConsentViewModel::getTreeForRender()` removes tool leaves that are disabled (`DisabledTools`) or unavailable (`ToolAvailability`), and groups left without tools. It also marks a leaf not selectable when the user's role lacks the tool's underlying resource (`UnderlyingAclAwareInterface`), the static check `ToolsListHandler` already applies; the tree itself only checks the MCP resource. `ToolGrantResolver::intersect()` applies the same served and underlying-resource checks next to its MCP resource check, so a crafted form post or a client's tool list cannot grant such a tool. Argument-dependent resources (`ContextualAclAwareInterface`) stay a call-time check. `ToolResourceTree` is also used by the token form and stays unchanged.
- **Tool choice.** The form posts `tool_choice=all|selected`. For `all`, the auth code gets the wildcard sentinel when the client allows all tools, and otherwise the client's listed tools that are served and allowed by the role. For `selected`, it gets the ticked tools through `intersect()`, as now. The current automatic upgrade of a complete selection to a wildcard (`grantsAllAdminAccessibleTools()`) is removed: the user's choice decides.
- **Tool choice, defaults.** A post without `tool_choice` counts as a selection, which grants nothing unless tools are ticked.
- **Changes choice.** The form posts `allow_changes`, checked by default. The auth code scope becomes `mcp:read`, plus `mcp:write` when the box is checked. The token controller then takes `allow_writes` from that scope for every grant, instead of from the granted write tools for a selection.
- **Granted scope from the write flag.** `AccessTokenIssuer` computes the granted scope from `allowWrites` for every grant, as it already does for a wildcard (`wildcardProtocolScope()`), instead of from a selection's tools. The returned scope then always matches the recorded choice.
- **Refresh keeps the write flag.** `RefreshTokenRotator` passes the old token's `allow_writes` through unchanged instead of clearing it for a selection without write tools. The tool list is still narrowed to the client's cap, and a read-only connection's write tools are still filtered out, so the flag never grants more than the consent did. `RefreshTokenRotatorTest`'s expectation of the cleared flag changes accordingly. This reverts the effect of upstream commit `7157a79` for the fork; it is a one-line conflict to watch on rebase.

The note under the changes box says that each change still needs the user's role permission and a preview before it is applied. The store that uses this fork applies every write through a preview tool, and the base write tools are turned off there.

### Shared connectors behind a setting

`etc/config.xml` adds `magebit_mcp/oauth/allow_shared_connectors = 1` and `etc/adminhtml/system.xml` a Yes/No field for it in the OAuth 2.1 group, at default scope only. `AuthorizationOptionsValidator::validate()`, which both the Admin save action and `magebit:mcp:oauth:client:create` already call, returns a refusal for shared mode while the setting is off. The validator is the intake point for every client save, so no other check is added. A shared client saved before the setting was turned off keeps working; a store that wants none pins the setting off before any client exists.

### Own connections on the existing Connections page

The grid is reused rather than a second page built:

- **Access.** The token grid's `Index`, `Revoke` and `MassRevoke` controllers, the listing's `aclResource` and the "Connections" menu entry use the connect permission `Magebit_Mcp::mcp_oauth_authorize` instead of `Magebit_Mcp::mcp_tokens`. `New`, `Save`, `Delete` and `MassDelete` keep `Magebit_Mcp::mcp_tokens`.
- **Scope.** The grid collection gets its guard through a `di.xml` argument on the virtual type, because Magento does not inject optional constructor arguments by type. `ConnectionOwnerGuard` gets `ownOnlyUserId(): ?int`, the signed-in user's ID when the session lacks `Magebit_Mcp::mcp_tokens`, and null otherwise. `TokenGridCollection` and `MassRevoke`'s collection add `admin_user_id = <id>` when it is not null, and `Revoke` refuses a token of another user in that case. `TokenGridCollection` also adds `revoked_at IS NULL` in that case: every refresh revokes the previous row and adds a new one, so without it a client in daily use buries the user's other connections under revoked rows. `MassRevoke`'s collection does not need the filter: Magento's mass-action `Filter` keeps IDs the user ticked, so a ticked row renewed after the list was loaded still reaches the loop and gets the notice. "Select All" posts `excluded` and the grid's `filters` instead of IDs, and `Filter` reruns the grid query. Without grid filters, that query includes the renewed connection's current entry, which the action then revokes. With grid filters, the current entry can fall outside them and the hidden revoked row is gone, so nothing would report the renewal. For an own-only user, `MassRevoke` therefore adds one notice when the request has `excluded` (Select All) and `filters` holds any key besides `placeholder`: "Renewed connections may have moved outside your filters. Clear the filters and revoke any current entries you still want to end." It is a hint that does not check whether a renewal happened, which is cheaper than snapshotting the selection or following the refresh chain. Users with `Magebit_Mcp::mcp_tokens` keep the full history and do not get the hint. So "grid access" in the base's sense needs both permissions; roles with all resources have both.
- **Actions column and button.** The status column replaces `revoked_at` with its badge, so the row Revoke action never appeared; `TokenStatus` now leaves an `is_revoked` flag that `TokenActions` reads. `TokenActions` leaves out the Delete link for a user without `Magebit_Mcp::mcp_tokens`, and the listing's `add` button gets `<aclResource>Magebit_Mcp::mcp_tokens</aclResource>`, which Magento's UI context checks before rendering a button, so such a user does not see "New Connection". Mass actions have no such setting, so the Delete mass action stays visible and leads to Magento's access-denied response for such a user.

### Revoke reports only what it ended

`TokenRepository::revoke()` stays idempotent: `RefreshTokenRotator`, `AccessTokenIssuer` and `TokenRevokeCommand` rely on that. The two grid controllers check the row instead. `Revoke` loads the token and, when it is already revoked, adds one error, "Connection #%1 was renewed or revoked after the list was loaded. Reload the list and revoke the connection's current entry.", and redirects without revoking. `MassRevoke` skips already-revoked rows, counts only the rows it revoked, and adds one notice when it skipped any: "Some selected connections were renewed or already revoked after the list was loaded. Reload the list and revoke their current entries." Neither follows the refresh chain or locks rows.

### Turned-off tools on the Tool Management page and in the ACL check

The Tool Management page and its `Toggle` action write `magebit_mcp/tools/disabled` to the database through `DisabledTools::setDisabled()`. When the deployment configuration sets that path, Magento reads the pinned value and ignores the database. A toggle then changes nothing but still confirms the change, and the page keeps listing tools the store has turned off for good. Without a pin, a toggle posted from a stale page asks for the state the tool already has. `setDisabled()` then saves nothing, and the action still confirms the change.

- `ToolManagement` and `Toggle` ask `DisabledToolsPin::isPinned()`. It asks Magento's `SettingChecker::isReadOnly('magebit_mcp/tools/disabled', 'default')`, which covers `config.php` and `env.php`, and also looks for any environment variable that Magento's environment config source resolves to that path. The checker finds only the upper-case spelling of the variable, while the source accepts any case, so `CONFIG__DEFAULT__magebit_mcp__tools__disabled` is a pin too, even when empty. `ToolManagement` exposes the result as `isListPinned()`, and `getModules()` skips tools in `DisabledTools::getAll()` while it is true. The template then shows the note above the tables and no Enable or Disable form. `Toggle` adds one error and redirects before `setDisabled()` while it is true.
- `DisabledTools::setDisabled()` takes a lock, reads the stored list from `core_config_data` inside it instead of using the request's copy, and returns whether the list changed; when the lock is busy for 10 seconds it throws `ToolListBusyException`, which `Toggle` answers with its "try again" error and the usual redirect. Two overlapping changes then neither overwrite each other nor both report success. After the pin and unknown-tool checks, `Toggle` adds the notice 'Tool "%1" is already disabled.' or 'Tool "%1" is already enabled.' when `setDisabled()` returns false, and the success message otherwise.
- `ValidateAclCommand` skips a tool for which `DisabledTools::isDisabled()` is true before checking its resources. A turned-off tool cannot be served, so its resource is irrelevant. Its description and success message say that only tools that are not turned off were checked: "OK — every MCP tool that is not turned off has its ACL resource declared." A store can then mark the resource `disabled="true"` in its own `acl.xml`. Magento's `TreeBuilder` drops such a resource from the resource provider, which the role editor, the client and connection forms (`ToolResourceTree`) and the consent page all read, and from the merged ACL.
- No runtime guard is needed for such a tool. `AclChecker` denies a resource the merged ACL does not have before Magento's policy is asked, so the tool stays refused to every role, Administrators included, even if it is removed from the turned-off list alone. While it is on that list, `ToolsListHandler` and `ToolsCallHandler` answer it as an unknown tool before any ACL check. To serve the tool again, the store re-enables its resource as well as removing it from the list. The README's `validate-acl` step says so.
- The README's "Managing tools" section describes the read-only page while the list is pinned. `docs/AGENTS.md` expects the new success message.

### `role` in `system.whoami`

`WhoAmI::execute()` adds `role`, the role name from the Admin user on the authenticated context (`User::getRole()->getRoleName()`), to its payload.

### `system.config.get` reads groups, scopes and levels

The reading lives in a service, `Model/Config/ConfigReader`, and `ConfigGet` is a thin tool on it. The consuming store builds named settings reads on the same service, so path expansion, scopes, secrets, option labels and caps behave the same everywhere. The service takes a path, scope, scope code, level and offset, and returns the entries with the `truncated` flag; a second method returns the section resources a path needs, or null when the read must be refused. Both are public and covered by the fork's tests.

- **Wiring.** `ConfigGet` itself has no `Structure` today; only `SensitiveFieldGuard`, `ConfigReadAcl` and `ConfigPathWriter` are bound to the `AdminhtmlLazy` virtual type. `ConfigReader` takes `Structure` and gets its own `AdminhtmlLazy` binding in `etc/di.xml`, because the plain structure is empty on the frontend `/mcp` route. `ConfigStructureWiringTest` lists the bound consumers in a fixed provider; `ConfigReader` is added there, and the affected provider uses PHPUnit 12's `#[DataProvider]` attribute.
- **Paths.** `ConfigReader` expands `path` against the keys of `Structure::getFieldPaths()`: a field path must be a key, a group path takes the keys under it, and `section/*/field` takes the keys with that section and last segment. A path under a blocked prefix (`magebit_mcp`) is refused as now.
- **Permissions.** `getContextualAclResources()` returns the union of `ConfigReadAcl::resourcesFor()` over the expanded paths, and `[]` when the arguments are malformed or a path has no resource; `execute()` then refuses with `ForbiddenException`, so every `[]` is backed by a refusal.
- **Secrets.** For a path where `SensitiveFieldGuard::rejectionFor()` gives a type, encrypted-backend or keyword reason, the entry carries `is_set` instead of a value. A blocked-prefix or non-field path is refused as before.
- **Scopes.** Without `scope_code`, `websites` and `stores` read every website or store view through the existing `WebsiteStoreResolver` or `StoreManagerInterface`, without the admin website and store.
- **Levels.** `detail` and `offset` follow the shared result limits; at `full` an entry adds the field label and, for a field with options, the labels from `Field::getOptions()` of the comma-separated selected values. The result becomes `{"entries": [...], "truncated": bool}`, with a hint when truncated.

- **Scope code needs a scope.** `ConfigReader::scopesFor()` throws "`scope_code` needs `scope` = `websites` or `stores`." when the scope is `default` and a scope code is given. The check sits in the service, so the store's named settings reads built on it refuse the same request. `ConfigGet` already passes an empty `scope_code` as null, so an empty string is not refused.
- **Option labels keyed by value.** `labels()` returns `option_labels` as a map from each selected value that has an option to its label, and leaves out values without an option, instead of a list that shifts every later label. The map is encoded as a JSON object even when its only key is `0` (for example `(object)` on the map), so a Yes/No field set to `0` does not become a list. `labels()` also accepts an `int` or `float` value by casting it to a string before the lookup, so a select value set as a number in `config.php` keeps its label; a boolean is not a select value and stays without labels.

### Compact JSON in the served module tools

`WhoAmI`, `StoreList` and `ConfigGet` drop `JSON_PRETTY_PRINT` from their `json_encode()` flags and keep the others. Indentation roughly doubles what a client reads, and new tools copy these three. The other `system.*` tools stay as upstream: the consuming store turns them off, and changing them would only add rebase conflicts.

### `system.store.list` description

`StoreList::getDescription()` replaces the `sales_order_list` example, a tool the module does not ship, with: use the website codes in `website_code` and the website or store view codes in `scope_code` of other tools. Admin scope stays excluded and `website_id` stays the narrowing argument.

### Prompts only with their tools, and a neutral default description

- **Declared tools.** A new optional interface `Magebit\Mcp\Api\ToolDependentPromptInterface` declares `getRequiredTools(): list<string>`, the canonical names the prompt body asks the client to call. Adding a method to `PromptInterface` instead would break every satellite and Admin prompt; an optional interface leaves them as they are. The four `Prompt/System` prompts implement it: `system.health_check` needs `system.cache.list`, `system.index.list` and `system.notification.list`; `system.refresh_after_edit` needs `system.cache.flush`, `system.index.list` and `system.index.reindex`; `system.list_stores` needs `system.store.list`; `system.find_setting` needs `system.config.get`.
- **Check.** `PromptsListHandler` skips, and `PromptsGetHandler` answers with its existing `PROMPT_NOT_FOUND` "Prompt "%s" is not registered." response, a prompt for which any declared tool is missing from `ToolRegistryInterface::has()` or reported by `DisabledTools::isDisabled()`. Answering like an unregistered prompt keeps the existing rule that probing tells a client nothing about turned-off tools. The check sits in one small shared helper next to the registry (for example `Model/Prompt/PromptToolsCheck::isServed(PromptInterface)`) used by both handlers. It does not check the caller's permissions or the connection's tool grant; those are call-time refusals of the tools, as for any prompt, and the existing write filter still applies to write prompts.
- **Default description and instructions.** `etc/config.xml` changes the default `description` to "MCP server for this Magento store." and drops the product-by-SKU example from the default `instructions`, keeping the general advice and the write rule. A store describes its own tools by setting both fields, as the system.xml comment already suggests. The README line saying that a prompt body goes on naming a turned-off tool is replaced by the new rule.

### Mass revoke reports failures

`MassRevoke` counts a revoke that throws as failed instead of ignoring it, logs it through the module's `Magebit\Mcp\Api\LoggerInterface` with the token ID and the exception message, and adds one warning when any failed: "%1 connection(s) could not be revoked. Try again, and check the MCP log if it keeps failing." The success count stays the revoked rows only. The single `Revoke` already reports its own failure.

### Shared result limits next to `Pagination`

`Pagination` gains an option to also declare `count_only`. A small `Model/Tool/Result` helper parses `page`, `page_size` and `count_only` with the defaults (1 and 50) and builds the `page`, `page_size` and `total_count` fields; a second one cuts a text value to the level's cap with `length` and `next_offset` and serves `offset`. `ConfigGet` uses the text helper and the 200-entry cap. Existing tools are not migrated.

### `GET /mcp` before the pipeline

`Controller/Index/Index` also implements `HttpGetActionInterface` and returns 405 with `Allow: POST` at the start of `execute()` for GET, before the audit and authentication stages.

### Own configuration tab

`etc/adminhtml/system.xml` declares `<tab id="magebit">` with the label "Magebit", and `composer.json` drops `magebitcom/magento2-core` and declares `"version": "1.4.1"`.

## Risks / Trade-offs

- [The root-path authorization server metadata (`/.well-known/oauth-authorization-server` without a path) keeps naming the base URL as issuer, while `iss` names the `/mcp` issuer.] A client that skips the protected resource metadata and reads only the root form would see a mismatch. All probed clients follow `authorization_servers`; this is accepted and not handled.
- [The `magebit:mcp:oauth:client:create` command still creates only clients with a secret.] Admins create public clients in the Admin; a client with a secret keeps working for clients that send one.
- [The consent note mentions a preview that the base write tools do not have.] The base write tools stay turned off in the consuming store; the wording is accepted for this fork.
- [`composer.json` declares a fixed version.] It must be updated when the fork is rebased on a newer upstream release.
- [The fork now changes more upstream files: the token grid controllers, its collection and listing, `ConnectionOwnerGuard`, the menu, `WhoAmI`, `StoreList`, `ConfigGet`, `Pagination`, the prompt handlers and the four system prompts.] Each change stays inside the class that owns the behaviour; the rebase cost is the price of not patching them from the store module.
- [`system.config.get` returns a list of entries instead of one object.] Clients read the tool's schema and description on each connection; no stored client depends on the old shape.
- [A user without the MCP Connections permission still sees the Delete mass action.] Using it leads to Magento's access-denied response; hiding it needs a mass-action modifier, which is not worth the extra fork code.
- [A refresh that lands in the milliseconds between a revoke's check and its write can still issue a successor while the page confirms the revoke.] The window is the length of one request; the successor then shows as active and can be revoked. Accepted rather than locking around the refresh.
- [Shared clients saved while the setting was on keep working after it is turned off.] The consuming store pins the setting off from the start.
- [A built-in prompt stays offered to a user whose role lacks one of its tools.] The client then gets that tool's permission refusal. Filtering prompts per user would repeat the tool list's checks for a menu entry; not worth it.
- [`option_labels` changes from a list to an object.] As with the entry list, clients read the shape from each answer; nothing stored depends on the old one.

## Migration Plan

No data migration. Existing clients keep their secrets and existing tokens keep their grants. Roles that used the Connections page with `Magebit_Mcp::mcp_tokens` alone need the connect permission too. Deploying the module and running `setup:upgrade` is enough; rolling back restores the previous behaviour.
