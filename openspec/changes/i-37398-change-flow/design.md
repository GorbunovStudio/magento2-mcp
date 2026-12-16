# Design

## Context

The module already provides what the flow builds on:

- the write gate: a `WriteMode::WRITE` tool needs `magebit_mcp/general/allow_writes` and the token's `allow_writes`. `getConfirmationRequired()` sets `destructiveHint`;
- the per-call checks in `ToolsCallHandler`: the token's tool selection (`getScopes()`, where `null` means every tool), the tool's ACL resource, `UnderlyingAclAwareInterface` and `ContextualAclAwareInterface`;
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

## Decisions

### Contracts in `Api/`

- `Api/ChangeHandlerInterface`, one implementation per kind of change:
  - `getAclResources(): string[]` — the Magento resources of the Admin action it mirrors;
  - `getLockNames(int $entityId): string[]` — read from the database before the transaction;
  - `snapshot(int $entityId): array` — a fresh read of every field the change can touch, the same array for the same state;
  - `apply(int $entityId, array $payload, ChangeActor $actor): void` and `restore(int $entityId, array $snapshot, ChangeActor $actor): void`;
  - `isReversible(array $before, array $payload): bool`.
- `Api/ChangePlannerInterface::plan(ToolInterface $previewTool, string $entityType, int $entityId, array $payload, array $diff): array`. It returns `change_id`, `expires_at`, `reversible` and `changes`, ready for the preview tool's result. The diff is a list of `{record, field, old, new}`, with records named for staff.
- `Api/Data/ChangeActor`, a readonly value like `Api/Data/PromptArgument`. It holds the Admin username, the client name or null, and the reverted change ID or null, so a handler can name them in its own history entries.

Handlers are registered by modules in `di.xml` in the `handlers` argument of `Model/Change/ChangeHandlerPool`, keyed by entity type. Validation, the payload and the diff belong to the module's preview tool. It returns `valid: false` with `errors` and calls no planner when its validation fails.

### One table for pending and applied changes

`magebit_mcp_change`:

| Column | Purpose |
| --- | --- |
| `change_id` | auto-increment ID: returned by the preview, taken by apply, shown in the grid |
| `admin_user_id`, `admin_username` | the user, with a foreign key that sets NULL and the name kept |
| `oauth_client_id`, `client_name`, `token_id` | the connection: the client binds; the token binds only when there is no client. Both foreign keys set NULL |
| `tool` | the preview tool's name |
| `entity_type`, `entity_id` | the handler key and the main record ID |
| `payload_json` | the validated change, or for a revert the snapshot to restore |
| `diff_json` | the changed values shown by the preview and the grid |
| `before_json`, `after_json` | the snapshots at the preview and after the apply |
| `acl_resources_json` | the preview tool's resource and the handler's resources, which apply needs again |
| `is_reversible`, `reverts_change_id` | the revert data |
| `created_at`, `expires_at`, `applied_at` | pending while `applied_at` is NULL |

Indexes go on `applied_at`, on (`entity_type`, `entity_id`) and on `reverts_change_id`. `ChangePlanner` deletes pending rows past their `expires_at` before it saves a new one, so no cron is needed. Applied rows are kept. One table avoids a plan model and a copy step on every apply. A stale-check hash is not needed either, because `before_json` is compared directly.

`diff_json` is what the grid shows, because the area names the records. Apply refuses any state other than the previewed one, so the preview diff is also what was applied. For a revert, the planner swaps old and new in the original diff.

### `ChangePlanner`

It takes the handler from the pool, its snapshot and `isReversible()`, and the connection from `AuthenticatedContextProvider`. It stores the row with `acl_resources_json` = the preview tool's `getAclResource()` plus the handler's `getAclResources()`, and `expires_at` 15 minutes ahead. An unknown entity type is a programming error and throws.

### `change.apply` (`Tool/Change/Apply`)

It is `WriteMode::WRITE` with `getConfirmationRequired() = true`, and it implements `ContextualAclAwareInterface`.

1. **Permissions before the call.** `getContextualAclResources()` loads the row by `change_id` and returns `acl_resources_json`; `ToolsCallHandler` checks them against the current role. An unknown or malformed ID returns `[]`, and `execute()` refuses it.
2. **Refusals in `execute()`**, as `ForbiddenException` for the connection and `LocalizedException` for state, for a row that:
   - belongs to another Admin user;
   - belongs to another client, or, without a client, to another token;
   - names a tool outside a non-null token tool selection;
   - is already applied or has expired.
3. **Locks.** It takes the handler's lock names with `LockManagerInterface`, waiting 30 seconds, then begins the transaction. A timeout refuses the call and leaves the row pending. The tool is the entry point of the write, so it owns the transaction.
4. **Single use.** It rereads the row with `SELECT … FOR UPDATE` and refuses it when `applied_at` is set, so a concurrent apply that waited sees it applied.
5. **Stale check.** It compares `snapshot()` with `before_json` and refuses with "preview again" when they differ.
6. **Change.** It calls `apply()`, or `restore()` when `reverts_change_id` is set, and passes a `ChangeActor` built from the row. Then it stores the new `snapshot()` in `after_json` and sets `applied_at`.
7. **Finish.** It commits and releases the locks in `finally`. On failure it rolls back, and the row stays pending. Magento validation errors (`InputException`, `ValidationException`, `AlreadyExistsException` without a previous cause) come back as a `LocalizedException` with their messages. Anything else reaches the generic "Tool execution failed" answer of `ToolsCallHandler` and the module log.

The result is `change_id`, `reversible` and `changes`. The audit summary holds only the change ID, entity type and entity ID.

### `change.revert_preview` (`Tool/Change/RevertPreview`)

It is `WriteMode::READ`, and `getContextualAclResources()` returns the original row's `acl_resources_json`. It refuses a row that is unknown, pending, or `is_reversible = 0`, and a row whose current `snapshot()` differs from its `after_json`. A reverted change fails that check, so it is not reverted twice. Otherwise it stores a revert row with:

- `payload_json` = the original's `before_json`;
- `before_json` = the current snapshot;
- `diff_json` = the original diff with old and new swapped;
- `reverts_change_id` set;
- `acl_resources_json` = the original's resources plus `Magebit_Mcp::tool_change_revert_preview`;
- `is_reversible` = 1.

It returns the same fields as a preview.

### ACL, domain and grid

- `etc/acl.xml`:
  - `Magebit_Mcp::tool_change_apply` and `Magebit_Mcp::tool_change_revert_preview` under `Magebit_Mcp::tools`, so the consent page and the role editor offer them;
  - `Magebit_Mcp::mcp_changes` beside `Magebit_Mcp::mcp_audit`, not under `Magebit_Mcp::tools`.
- `etc/di.xml`:
  - registers the two tools in `ToolRegistry`;
  - adds the label "Changes" for the `change` domain to `ToolDomain`.
- The grid follows the audit log grid:
  - a `Changes` controller with `ADMIN_RESOURCE = 'Magebit_Mcp::mcp_changes'`, and a menu entry under `Magebit_Mcp::mcp`;
  - a `magebit_mcp_change_listing` whose collection loads applied rows only and left-joins the reverting row;
  - the columns ID, applied at, Admin user, client, tool, record (`entity_type` and `entity_id`), changes (the `diff_json` lines "record — field: old → new") and revert ("Can be reverted", "Not reversible", "Reverted by #N" or "Reverts #N");
  - filters and no actions.

The alternative was the flow in `Budsies_Mcp`. It needs no fork code, but every write area of any module would then depend on a store module. The operator chose the fork. The cost is the extra files to rebase at each upstream release.

## Risks / Trade-offs

- [More fork code to rebase.] The change only adds files, `etc/` entries and documentation, and changes no existing class.
- [Integer change IDs are guessable.] Apply is bound to the user and connection, and a revert needs the original change's permissions. The ID grants nothing by itself.
- [A handler's external effects, such as a customer email, are not rolled back.] Handlers send them after their database writes and before commit, as the store's standards require. A commit failure after sending is accepted.
- [Change records grow without purging, and pending rows keep personal data until the next preview deletes them.] Both are behind the grid permission and the database. A purge setting can be added when the volume calls for it.

## Migration Plan

`setup:upgrade` creates the table and the ACL resources. No role gets them, except roles with all resources. Rollback: the previous module version. The table can stay.
