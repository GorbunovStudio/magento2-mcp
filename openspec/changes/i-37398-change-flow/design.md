# Design

## Context

The module already provides what the flow builds on:

- the write gate: a `WriteMode::WRITE` tool needs `magebit_mcp/general/allow_writes` and the token's `allow_writes`. `getConfirmationRequired()` sets `destructiveHint`;
- the per-call checks in `ToolsCallHandler`: the token's tool selection (`getScopes()`, where `null` means every tool) for the called tool only, the tool's ACL resource, `UnderlyingAclAwareInterface` and `ContextualAclAwareInterface`. It publishes a `LocalizedException` message as is, and answers any other exception with a generic "Tool execution failed" and a log entry;
- `AuthenticatedContextProvider`, which gives `execute()` the token and the Admin user, and `ForbiddenException` for a refusal at run time;
- the request log, whose `PiiRedactor` already fingerprints an `email` argument.

A token is replaced on every refresh, so its ID changes while its `oauth_client_id` stays. A connection created on the Admin Connections form has no client and is never refreshed. The first consumers are the email-change tools of `Budsies_Mcp` (change `i-37398-magento-mcp-support-email` in the Magento repository). They supply the handlers and the preview tools.

## Goals / Non-Goals

**Goals:**

- A module adds a kind of change with one handler class and one preview tool, without touching the flow.
- The flow is additive: no existing class changes, so upstream rebases stay simple.

**Non-Goals:**

- A tool that lists change records, an Admin Revert button, and purging of change records.
- Converting the module's existing write tools, such as `system.cache.flush`, to the flow.
- Telling apart two connections of one Admin user to one client. The requirements count them as one connection: the same person approved both, and the applying connection must still allow changes and offer the preview tool.

## Decisions

### Contracts in `Api/`

`Api/ChangeHandlerInterface`, one implementation per kind of change:

- `getAclResources(): string[]` — the Magento resources of the Admin action it mirrors;
- `getLockNames(int $entityId, array $payload): string[]` — named locks in the order to take them (the order of the Admin flow for the same records), read from the database before the transaction;
- Optional `AppliedChangeResolverInterface::resolveChanges(array $changes, array $after): array` — replaces values the preview could not know, such as the ID of a created record, from the snapshot taken right after `apply()`. `change.apply` stores the result as the row's `diff_json` and returns it;
- `snapshot(int $entityId, array $payload): array` — a fresh read of every field the change writes and of every input its outcome depends on, for example the account a record moves to, or the absence of an account with an email. It reads its main rows with locking reads (`SELECT … FOR UPDATE`), in a fixed order that the handler documents. Inside the apply transaction, this holds those rows against a second apply until commit. Outside a transaction, at the preview, the locks end with the statement. A missing row cannot be locked: Magento's connections run at READ COMMITTED, where a locking read reserves no gap. A handler whose outcome depends on a row being absent must check that input again in `apply()`, against the payload, right before it writes. The same state gives the same array;
- `diff(array $snapshot, array $payload): array` — the changes, as `{record, field, old, new}` with records named for staff, computed from that snapshot alone. It throws `ValidationException` when the snapshot no longer supports the payload, for example when the account the payload moves a record to is gone;
- `getRevertRefusal(array $snapshot, array $payload): ?string` — why the change could not be reverted, or null. The handler decides it from the state before the change. A change is reversible only when `restore()` gives every record exactly its before value. Examples of a refusal are an account that would have to be deleted, and a restore that Magento would also apply to records the change does not touch, or apply with other values than they had;
- `apply(int $entityId, array $payload, ChangeActor $actor): void` and `restore(int $entityId, array $before, array $payload, ChangeActor $actor): void`.

`Api/ChangePlannerInterface::plan(ToolInterface $previewTool, string $entityType, int $entityId, array $payload): array` returns `change_id`, `expires_at`, `reversible`, `revert_refusal` and `changes`, ready for the preview tool's result.

`Api/Data/ChangeActor` is a readonly value like `Api/Data/PromptArgument`. It holds the Admin username, the client name or null, and the reverted change ID or null, so a handler can name them in its own history entries.

Handlers are registered by modules in `di.xml` in the `handlers` argument of `Model/Change/ChangeHandlerPool`, keyed by entity type. The module's preview tool validates its input and puts everything the outcome needs into the payload, such as a resolved option and the ID of the account a record moves to. It returns `valid: false` with `errors` and calls no planner when its validation fails.

### One table for pending and applied changes

`magebit_mcp_change`:

| Column | Purpose |
| --- | --- |
| `change_id` | auto-increment ID: returned by the preview, taken by apply, shown in the grid |
| `admin_user_id`, `admin_username` | the user, with a foreign key that sets NULL and the name kept |
| `oauth_client_id`, `client_name`, `token_id` | the connection: the client binds; the token binds only when there is no client. Both foreign keys set NULL |
| `tool` | the preview tool's name; for a revert, `change.revert_preview` |
| `entity_type`, `entity_id` | the handler key and the main record ID |
| `payload_json` | the validated change; for a revert, the original change's payload |
| `diff_json` | the changed values shown by the preview and the grid |
| `before_json`, `after_json` | the snapshots at the preview and after the apply |
| `acl_resources_json` | the preview tool's resource and the handler's resources, which apply needs again |
| `revert_refusal` | null when reversible, otherwise the reason |
| `reverts_change_id` | the reverted change, for a revert |
| `created_at`, `expires_at`, `applied_at` | pending while `applied_at` is NULL |

Rows are plain arrays that `Model/ResourceModel/Change` reads and writes, with no model or collection class: nothing needs them. Indexes go on `applied_at`, on (`entity_type`, `entity_id`) and on `reverts_change_id`. `ChangePlanner` deletes pending rows past their `expires_at` before it saves a new one, so no cron is needed. Applied rows are kept. One table avoids a plan model and a copy step on every apply. A stale-check hash is not needed either, because `before_json` is compared directly.

`diff_json` is what the grid shows, because the area names the records. It comes from the same snapshot as `before_json`, and apply refuses any other state, so the stored diff is also what was applied.

### `ChangePlanner`

1. It takes the handler from the pool, then `snapshot($entityId, $payload)` and `diff()` and `getRevertRefusal()` on that one snapshot, and the connection from `AuthenticatedContextProvider`.
2. It stores the row with `acl_resources_json` = the preview tool's `getAclResource()` plus the handler's `getAclResources()`, and `expires_at` one pending-change lifetime ahead (see "Pending-change lifetime setting").

An unknown entity type is a programming error and throws.

### Pending-change lifetime setting

A field next to **Allow Write Tools**, following the existing **Max Request Body (KB)** field:

- **Path:** `magebit_mcp/general/change_lifetime_minutes`.
- **Admin:** Stores > Configuration > Magebit > MCP Server > General > **Pending Change Lifetime (minutes)**. It is a text field with `sortOrder="22"`, at default scope only (`showInDefault="1" showInWebsite="0" showInStore="0"`). The comment reads: "How long a previewed change can be applied with `change.apply`. Default `15`. Clamped to 1–60. Changing it affects only previews made afterwards."
- **Default:** `<change_lifetime_minutes>15</change_lifetime_minutes>` under `general` in `etc/config.xml`.
- **Reading:** `ModuleConfig::getChangeLifetimeSeconds()`, with the constants `XML_PATH_CHANGE_LIFETIME_MINUTES`, `DEFAULT_CHANGE_LIFETIME_MINUTES = 15`, `MIN_CHANGE_LIFETIME_MINUTES = 1` and `MAX_CHANGE_LIFETIME_MINUTES = 60`. A non-scalar value counts as the default, and the result is clamped like `getMaxBodyBytes()`. `ChangePlanner` uses it in place of `LIFETIME_SECONDS`.
- **Limits:** one minute is the shortest useful window between a preview and its confirmation. An hour keeps a confirmation close to the state staff reviewed, and bounds how long the personal data of a pending row waits for deletion.

Apply keeps comparing the stored `expires_at`, so nothing else changes.

### `change.apply` (`Tool/Change/Apply`)

It is `WriteMode::WRITE` with `getConfirmationRequired() = true`, and it implements `ContextualAclAwareInterface`.

1. **Permissions before the call.** `getContextualAclResources()` loads the row by `change_id` and returns `acl_resources_json`, and `ToolsCallHandler` checks them against the current role. An unknown or malformed ID returns `[]`, and `execute()` refuses it.
2. **Early refusals in `execute()`**, before any lock, for a row that:
   - belongs to another Admin user;
   - belongs to another client, or, without a client, to another token;
   - is outside a non-null token tool selection. Both the row's `tool` and, for a revert, the original row's `tool` must be in it;
   - is already applied or has expired.

   They are `ForbiddenException` for the connection and selection, and `LocalizedException` for state.
3. **Locks.** It takes `getLockNames()` in the returned order with `LockManagerInterface`, waiting 30 seconds, then begins the transaction. A timeout refuses the call and leaves the row pending. The tool is the entry point of the write, so it owns the transaction.
4. **Authoritative row check.** It rereads the row with `SELECT … FOR UPDATE` and refuses it when the row is gone, `applied_at` is set, or `expires_at` has passed. A concurrent apply that waited sees the row applied. The row stays locked until commit, so no other apply or expired-row deletion can touch it. For a revert, it also locks the original row and refuses when another applied revert links to it.
5. **Stale check.** It compares `snapshot($entityId, $payload)` with `before_json` and refuses with "preview again" when they differ. The snapshot's locking reads now hold the records until commit. A second pending change of the same records that waited is then refused here, because its `before_json` no longer matches. The snapshot's reads can wait for other transactions, up to InnoDB's lock wait timeout.
6. **Expiry before mutation.** Right after `snapshot()` returns, it compares `expires_at` with the current time again and refuses an expired row. A call that waited past the expiry on the named locks, the row or the snapshot's records changes nothing.
7. **Change.** It calls `apply()`, or for a revert `restore()` with the original row's `before_json`, passing a `ChangeActor` built from the row. Then it stores the new `snapshot()` in `after_json` and sets `applied_at`.
8. **Finish.** It commits and releases the named locks in `finally`. On failure it rolls back, and the row stays pending. It maps failures as Edit Email does:
   - `InputException` and `ValidationException` without a previous cause become one `LocalizedException`. Its message joins every reason from `getErrors()`, or the exception's own message when there are none.
   - `InputMismatchException` and `AlreadyExistsException` without a previous cause pass their message.
   - Every other throwable, other `LocalizedException`s included, is rethrown as a `RuntimeException` with the original as previous. `ToolsCallHandler` then logs it and answers "Tool execution failed".

The result is `change_id`, `reversible`, `revert_refusal` and `changes`. The audit summary holds only the change ID, entity type and entity ID.

### `change.revert_preview` (`Tool/Change/RevertPreview`)

It is `WriteMode::READ`, and `getContextualAclResources()` returns the original row's `acl_resources_json`. Before it returns any change values, it refuses:

- an original row outside a non-null token tool selection;
- a row that is unknown or pending;
- a revert row ("preview the change again instead");
- a row with an applied revert linked to it ("already reverted by #N");
- a row with a `revert_refusal`, with that reason;
- a row whose current `snapshot()` differs from its `after_json`.

The snapshot uses the original payload. Otherwise it stores a revert row with:

- `payload_json` = the original payload;
- `before_json` = the current snapshot;
- `diff_json` = the original diff with old and new swapped, which is accurate because the current state equals the original after state;
- `reverts_change_id` set;
- `acl_resources_json` = the original's resources plus `Magebit_Mcp::tool_change_revert_preview`;
- `revert_refusal` = "A revert cannot be reverted; preview the change again."

It returns the same fields as a preview. A revert is not reversible, so the chain stays one step long and "already reverted" needs only the link.

### ACL, domain and grid

- `etc/acl.xml`:
  - `Magebit_Mcp::tool_change_apply` and `Magebit_Mcp::tool_change_revert_preview` under `Magebit_Mcp::tools`, so the consent page and the role editor offer them;
  - `Magebit_Mcp::mcp_changes` beside `Magebit_Mcp::mcp_audit`, not under `Magebit_Mcp::tools`.
- `etc/di.xml`:
  - registers the two tools in `ToolRegistry`;
  - adds the label "Changes" for the `change` domain to `ToolDomain`.
- The grid follows the audit log grid:
  - a `Changes` controller with `ADMIN_RESOURCE = 'Magebit_Mcp::mcp_changes'`, and a menu entry under `Magebit_Mcp::mcp`;
  - a `magebit_mcp_change_listing` whose collection loads applied rows only and left-joins the applied revert (`reverts_change_id` and `applied_at IS NOT NULL` in the join condition);
  - the columns ID, applied at, Admin user, client, tool, record (`entity_type` and `entity_id`), changes (the `diff_json` lines "record — field: old → new") and revert ("Reversible", "Not reversible: <reason>", "Reverted by #N" or "Reverts #N");
  - filters and no actions.

The alternative was the flow in `Budsies_Mcp`. It needs no fork code, but every write area of any module would then depend on a store module. The operator chose the fork. The cost is the extra files to rebase at each upstream release.

## Risks / Trade-offs

- [More fork code to rebase.] The change only adds files, `etc/` entries and documentation, and changes no existing class.
- [Two connections of one user to one client can apply each other's previews.] The requirements accept it: the same person approved both, and the applying connection must allow changes and offer the preview tool.
- [Integer change IDs are guessable.] Apply is bound to the user and client, and a revert needs the original change's permissions and tool. The ID grants nothing by itself.
- [Locking reads can deadlock with other writers of the same rows.] MySQL rolls one side back. The apply fails, the row stays pending, and the user applies again.
- [A handler's external effects, such as a customer email, are not rolled back.] Handlers send them after their database writes and before commit, as the store's standards require. A commit failure after sending is accepted.
- [Change records grow without purging, and pending rows keep personal data until the next preview deletes them.] Both are behind the grid permission and the database. A purge setting can be added when the volume calls for it.

## Migration Plan

`setup:upgrade` creates the table and the ACL resources. No role gets them, except roles with all resources. Rollback: the previous module version. The table can stay.
