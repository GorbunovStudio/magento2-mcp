# Proposal

## Why

The module can mark a tool as a write tool and gate it on the store-wide switch and the connection's "Allow changes" choice. A write tool still changes data in the same call that asks for it, with no preview, no record of what changed and no way back. The Budsies store's first write tools, which correct customer and order emails (#37398), need a preview of every change, a separate apply, a record of each change and a revert. The cart rule tools after them (#37396) need the same. This flow is general MCP behaviour and belongs with the write gate it builds on. Each module then adds only its own kind of change.

## What Changes

- **Pending changes.** A preview tool of any module validates its change and passes it to a shared planner. The planner saves a pending change for the Admin user and the connection, valid for a lifetime set in the Admin (15 minutes by default), and returns its change ID with the list of changed values.
- **`change.apply`.** A new write tool that asks for confirmation. It takes only a change ID and applies a pending change once, for the same Admin user and connection; a renewed token of that connection still counts as the same connection. Before the change, it rechecks the permissions under the user's current role, takes the locks the kind of change names, and refuses when the records changed since the preview. A failure rolls everything back and keeps the pending change usable.
- **Change records.** Every applied change is recorded with the user, client, tool, records, changed values, and the before and after state.
- **`change.revert_preview`.** A new read tool. It prepares a revert of an applied change that can be reverted and whose records are unchanged since. `change.apply` then applies the revert.
- **A read-only System > MCP > Changes grid**, behind a new `Magebit_Mcp::mcp_changes` permission, since records can hold personal data.
- **An extension point for modules.** A module registers a handler for its kind of change: its Magento permissions, locks, snapshot, apply, restore, and whether it can be reverted.
- New ACL resources: `Magebit_Mcp::tool_change_apply`, `Magebit_Mcp::tool_change_revert_preview` and `Magebit_Mcp::mcp_changes`.
- A new table, `magebit_mcp_change`.
- A new setting, **Pending Change Lifetime (minutes)**, in Stores > Configuration > Magebit > MCP Server > General.

## Capabilities

### New Capabilities

- `change-review`: The shared flow for changing store data through MCP: a pending change from a preview, its single apply, the change record and its Admin grid, and revert.

### Modified Capabilities

None.

## Impact

- Code: `Api/` (the handler and planner contracts and the actor value), `Model/Change/` (planner, handler pool, model and resource model), `Tool/Change/` (the two tools), the Changes grid (controller, listing, menu), `etc/acl.xml`, `etc/di.xml`, `etc/db_schema.xml` and its whitelist.
- Database: the new table `magebit_mcp_change`, with foreign keys to `admin_user`, `magebit_mcp_oauth_client` and `magebit_mcp_token` that set NULL on delete, like the request log.
- Behaviour of existing tools: unchanged. The write gate, the per-call permission checks and the request log are used as they are.
- Upstream: more code to rebase at each upstream release. It is new files plus additions to `etc/` and the documentation, with no change to existing classes.
- Docs: `README.md` (tools, permissions), `docs/EXTENDING.md` (adding a kind of change) and the database section of `CLAUDE.md`.
