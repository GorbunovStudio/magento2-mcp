# Proposal

## Why

The module can mark a tool as a write tool and gate it on the store-wide switch and the connection's "Allow changes" choice. A write tool still changes data in the same call that asks for it, with no preview, no record of what changed and no way back. The Budsies store's first write tools, which correct customer and order emails (#37398), need a preview of every change, one clear approval by the user, a record of each change and a revert. The other write areas (#37396, #37399, #37400, #37402, #37403, #37407, #37529) need the same.

The first version of this change had separate preview, apply and revert-preview tools. The approval then depended on the assistant: it chose what to show, passed a change ID to `change.apply`, and staff had to ask for a preview. This revision keeps the saved change and its checks, and moves the approval to a page that the store supplies.

## What Changes

- **One tool per action.** A change tool, such as `order_update_email`, saves the requested change and asks for approval. There are no separate preview tools, and no apply tool for the assistant.
- **Approval on the page (default).** The tool opens a page in the chat (an MCP App). The page shows what will change, and only its button applies the change. The button's call needs a one-time approval code that the page receives and the assistant does not.
- **Approval in the chat (fallback).** If the page does not appear, staff reconnect the store and choose **In the chat** on the consent page. For manual connections they choose the method on the New Connection form. The same tool returns the preview and change ID as structured data and JSON text, then applies the change after agreement when called with the same arguments and `approved_change_id`.
- **`change.revert`** replaces `change.revert_preview`. It undoes an applied change through the same approval.
- **MCP Apps support in the module:** pages as MCP resources, and data and `_meta` in tool definitions and results.
- **Unchanged:** the saved pending change and its lifetime setting, single use, the binding to user and connection, the permission recheck, locks, stale check, change records and the read-only System > MCP > Changes grid.
- **Fixed:** a failed apply rolls back every transaction level it opened, and an unlock error no longer reports a saved change as failed.
- **An extension point for modules.** A module registers a handler for its kind of change: its Magento permissions, locks, snapshot, preview, apply, restore, and whether it can be reverted.

Possible next iterations, not part of this change: an assistant that may approve changes by itself, and one page that approves a batch of changes.

## Capabilities

### New Capabilities

- `change-review`: The shared flow for changing store data through MCP: a pending change from a change tool, its approval on the page or in the chat, its single apply, the change record and its Admin grid, and revert.
- `mcp-app-pages`: Pages that the module supplies to MCP clients, and the tool data they use.

### Modified Capabilities

None.

## Impact

- Code: `Api/` (the handler, planner and change tool contracts, the preview and actor values), `Model/Change/` (planner, applier, handler pool, resource model), `Tool/Change/` (the page's decision tool and `change.revert`), new resource handlers in `Model/JsonRpc/Handler/`, additions to `ToolsListHandler`, `ToolsCallHandler` and `InitializeHandler`, the page file, OAuth consent, code exchange and refresh, `ToolResourceTree`, the New Connection form, the Connections and Changes grids, `etc/`.
- Database: the table `magebit_mcp_change`, and `approval_method` on both `magebit_mcp_oauth_auth_code` and `magebit_mcp_token`.
- Existing tools: their definitions and results do not change.
- Upstream: existing classes now change in the listed places, so an upstream release takes more work to rebase than with new files only.
- Access: `Magebit_Mcp::tool_change_apply` (apply approved changes, for both methods), `Magebit_Mcp::tool_change_revert` and `Magebit_Mcp::mcp_changes`. `Magebit_Mcp::tool_change_revert_preview` is removed.
- Docs: `README.md`, `docs/EXTENDING.md` and the resources, OAuth and database descriptions in `CLAUDE.md`.
