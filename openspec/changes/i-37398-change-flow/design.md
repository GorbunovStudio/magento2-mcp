# Design

## Context

The first version of this change is built and reviewed: the table `magebit_mcp_change`, `ChangePlanner`, the handler contract, `change.apply`, `change.revert_preview`, the lifetime setting and the Changes grid. The review kept the saved change and its checks and changed who approves it. The module already provides:

- the write gate: a `WriteMode::WRITE` tool needs `magebit_mcp/general/allow_writes` and the token's `allow_writes`. `getConfirmationRequired()` sets `destructiveHint`, which is only a hint;
- the per-call checks in `ToolsCallHandler`: the token's tool selection (`getScopes()`, where `null` means every tool), the tool's ACL resource, `UnderlyingAclAwareInterface` and `ContextualAclAwareInterface`. It publishes a `LocalizedException` message as is, and answers any other exception with a generic "Tool execution failed" and a log entry;
- `AuthenticatedContextProvider`, which gives `execute()` the token and the Admin user;
- the request log, whose `PiiRedactor` replaces the values of sensitive argument names.

It does not provide MCP resources, structured data or `_meta`. `ToolsCallHandler` returns only `content` and `isError`, and `InitializeHandler` declares only `tools` and `prompts`. It supports the MCP versions `2025-06-18` and `2025-03-26`.

A token is replaced on every refresh, so its ID changes while its `oauth_client_id` stays. `RefreshTokenRotator` copies `allow_writes` to the new token.

### What the prototype showed

A throwaway MCP server with invented orders was tested in Claude Web, ChatGPT and OpenChamber (OpenCode) on 29 and 30 December 2026:

- In all three, the page opened, its button applied the change, and the undo worked the same way.
- `_meta` of a tool result reached the page and was not needed by the assistant. Structured data reached the assistant. An empty text content was enough.
- When a result had both text and structured data, OpenCode gave the assistant only the data. A change ID that was only in the text was lost, and the assistant undid the change by requesting the old value again.
- ChatGPT kept reading the page address from its saved tool list after the address changed.
- One ChatGPT connection declared MCP Apps support and never loaded the page. A server-side guess that switched to another method after an unopened page broke clients that worked.
- OpenCode stores tool results, `_meta` included, in its local database. An assistant that can run commands on that computer could read the approval code there.

The prototype used the MCP version `2026-07-28` with Claude Web and ChatGPT. The page with the older versions, the chat method, and a preview with more than one other order in a real client were not tested.

## Goals / Non-Goals

**Goals:**

- The user asks once and approves once, on a preview that the store wrote.
- The server decides whether a call may apply a change. Nothing depends on the client hiding a tool or showing a prompt, except the user's agreement in the chat method.
- A module adds a kind of change with one handler and one change tool, without touching the flow.

**Non-Goals:**

- An assistant that approves by itself, and one page for a batch of changes.
- MCP forms (elicitation). The module's MCP versions do not support them over its transport, and clients showed them inconsistently.
- Detecting whether a client shows pages.
- Converting the module's existing write tools, such as `system.cache.flush`, to the flow.
- A tool that lists change records, an Admin Revert button, and purging of change records.
- Telling apart two connections of one Admin user to one client.

## Decisions

### Overview

| | On the page (default) | In the chat |
| --- | --- | --- |
| First call | saves the change, returns data and page content | saves the change, returns data, preview text and instructions |
| The user approves | with the page's button | by answering the assistant |
| Applied by | `change.decide` with the approval code | the same tool with the same arguments and `approved_change_id` |
| Hints of the change tool | read-only | destructive |

Both end in the same `ChangeApplier`.

### Contracts in `Api/`

`Api/ChangeHandlerInterface`, one implementation per kind of change, keeps `getAclResources()`, `getLockNames()`, `snapshot()`, `diff()`, `getRevertRefusal()`, `apply()` and `restore()`:

- `getAclResources(): string[]` — the Magento resources of the Admin action it mirrors;
- `getLockNames(int $entityId, array $payload): string[]` — named locks in the order to take them, read from the database before the transaction;
- `snapshot(int $entityId, array $payload): array` — a fresh read of every field the change writes and of every input its outcome depends on. It reads its main rows with locking reads (`SELECT … FOR UPDATE`), in a fixed order that the handler documents. A missing row cannot be locked: Magento's connections run at READ COMMITTED. A handler whose outcome depends on a row being absent must check that again in `apply()`, right before it writes. The same state gives the same array. It throws `ValidationException` when the record does not exist, and an approval is then refused as `outdated`;
- `diff(array $snapshot, array $payload): array` — the fields recorded in the grid, as `{record, field, old, new}`. Omit derived fields that follow another field and are not restored independently. It throws `ValidationException` when the snapshot no longer supports the payload;
- `getRevertRefusal(array $snapshot, array $payload): ?string` — why the change could not be reverted, or null, decided from the state before the change;
- `apply(int $entityId, array $payload, ChangeActor $actor): void` and `restore(int $entityId, array $before, array $payload, ChangeActor $actor): void`;
- optional `AppliedChangeResolverInterface::resolveChanges(array $changes, array $after): array` — replaces values the preview could not know, such as the ID of a created record.

It gains two methods:

- `getPreview(array $snapshot, array $payload): ChangePreview`;
- `getRevertPreview(array $before, array $current, array $payload): ChangePreview`.

`Api/Data/ChangePreview` is a readonly value with everything that people and the assistant see. Its texts are written for staff and are complete sentences or labels, not field names:

- `title`, `subject`, `applyLabel`;
- `changes`: `{label, old, new}`, what the user asked to change;
- `effectsTitle` and `effects`: `{text, records}`, where `records` is an optional list of names such as order numbers;
- `notice`: who gets an email and, except on an undo preview, whether the change can be undone;
- `target`, `data` and `emailsSentTo`: the assistant's data, grouping only records of the same kind with the same field, old value and new value.

A preview may read values outside the snapshot, such as the customer's name or a newsletter subscription. A change to these details alone must not block an approval or undo. A handler checks the user's permission with `AclChecker` before it names other records, and gives their count otherwise. The saved refusal reason can reach another user through `change.revert`, so it must also be safe to show without access to those records.

`Api/ChangeToolInterface` extends `ToolInterface` with `prepare(array $arguments): PreparedChange`. `PreparedChange` holds the entity type, entity ID and payload, or the validation errors. `Tool/Change/AbstractChangeTool` implements `execute()`, the write mode and the shared permission, so a module writes only the schema, the description and `prepare()`.

### The flow of a change tool

`AbstractChangeTool::execute()`:

1. With `approved_change_id`: see "Approval in the chat".
2. Otherwise it calls `prepare()`. On errors it returns `{"status": "invalid", "errors": […]}` and saves nothing.
3. `ChangePlanner::plan()` takes one `snapshot()`, builds `diff()`, `getRevertRefusal()` and `getPreview()` from it, deletes pending and cancelled rows past their expiry, and saves the row with the connection's approval method and the arguments.
4. It returns the result for that method.

A saved change that is never approved expires. Asking again saves another one; the stale check stops the second when both are approved.

### Results

The first call gives the assistant the following data in `structuredContent` for both methods (page example):

```json
{
  "status": "waiting_for_user",
  "change_id": 5,
  "expires_at": "2026-12-30T14:15:00Z",
  "action": "customer_update_email",
  "customer": {"id": 81, "name": "Anna Smith", "website": "Petsies"},
  "changes": [
    {"record": "customer", "id": 81, "field": "email", "old": "anna.old@example.com", "new": "anna.new@example.com"},
    {"record": "order", "order_numbers": ["3000146643", "3000146201"], "field": "email", "old": "anna.old@example.com", "new": "anna.new@example.com"}
  ],
  "emails_sent_to": ["anna.old@example.com", "anna.new@example.com"],
  "can_undo": true,
  "instructions": "Nothing has changed yet. The user reviews and applies this on the page above. Reply with one short sentence saying so, and do not repeat the changes. If the user says that no page appeared, tell them to disconnect and connect the store again, choose \"In the chat\" under \"Confirm changes\" on the consent page, then ask for the change again."
}
```

- **On the page**, `_meta["magebit-mcp/change"]` holds the preview for the page and the approval code. `content` is empty. The preview texts are not in the data.
- **In the chat**, `status` is `needs_approval_in_chat`. Add `preview_text` and give the instruction for the actual tool and ID: "Show preview_text to the user as written and ask whether to apply it. Only if they agree, call customer_update_email again with the same arguments and approved_change_id: 5." There is no page content or approval code.
- After a successful chat approval, return only `status: applied`, `change_id` and `can_undo` (false for an undo). The assistant already received the permitted changes. Never send the grid's `diff_json` to the assistant.

`preview_text` is Markdown that one renderer makes from the same `ChangePreview`, with the total and the first five records of a longer list. It is written by the store because an assistant that words the preview can leave out an effect.

`Api/StructuredToolResultInterface` extends `ToolResultInterface` with `getStructuredContent()` and `getMeta()`. `ToolsCallHandler` adds `structuredContent` and `_meta` only for such results, so other tools answer as before. The audit summary holds only the change ID, entity type and entity ID.

For every chat change tool result, put the same data in one JSON text block in `content` as well. This gives clients that read only text, including clients using `2025-03-26`, the complete result. Page results need no text copy.

### The approval code

`random_bytes(32)`, base64url. The row stores only its SHA-256 hash. The code finds the row and is not enough by itself: the user, connection, permissions and state are checked as well. The argument is named `approval_code` and is added to the sensitive names of `PiiRedactor`.

The code keeps the assistant from approving in clients that hide `_meta` from it. It is not a protection against an assistant that can read the client's local files; see Risks.

### `change.decide` (`Tool/Change/Decide`)

The page calls it with `approval_code` and `decision`: `apply`, `cancel` or `status`. It is `WriteMode::WRITE`, destructive, with `_meta.ui.visibility: ["app"]` and ACL resource `Magebit_Mcp::tool_change_apply`. Once the tool runs it returns `status` and a readable `message` as structured data, including for refusals. Assign the status where the outcome is known; carry it with `ChangeRefusedException` instead of inferring it from a translated message.

| Outcome | Status | Show buttons |
| --- | --- | --- |
| Pending and still eligible on a status check | `waiting` | Yes |
| Applied or already applied | `applied` | No |
| Cancelled or already cancelled | `cancelled` | No |
| Expired, including while waiting for locks | `expired` | No |
| Snapshot changed, record deleted, original missing or already reverted | `outdated` | No |
| Wrong user, connection or method; missing permission, disabled or unselected change tool | `refused` | No |
| Unknown code or missing change row | `unknown` | No |
| Busy record, Magento validation or duplicate-email rejection, or unexpected apply failure after rollback | `failed` | Yes, while pending |

An `apply` refused as `outdated` closes the change like Cancel does, after the rollback, so a page that is opened again shows `cancelled` without buttons.

For `failed`, show the retry message for a busy record, the reasons for a Magento rejection and a generic message for an unexpected failure. No failure state needs persisting: a later `status` reads the saved change. A refusal before the tool executes follows the existing JSON-RPC path (see Pages).

`ToolsCallHandler` skips only the direct tool-selection check for `change.decide`. It retains the write, availability, permission and rate checks. A chat connection cannot use it. For each decision, check the page method on the row and connection, the user, client and the selection of the saved tool (also the original tool for an undo) before disclosing the state or acting. Reuse the corresponding checks in `ChangeApplier`.

The change row is read with `FOR UPDATE`, here and for an approval in the chat. An approval holds the row until it commits, so a call during it waits and then reports the committed outcome, not "expired" or "waiting". If the database gives up waiting (50 seconds by default), the call fails and the page shows the outcome as unconfirmed.

### Approval in the chat

With `approved_change_id`, `AbstractChangeTool` loads the row and refuses it unless:

- the connection's method and the row's method are both the chat;
- the row's `tool` is this tool;
- the other arguments equal the row's `arguments_json`, after the same coercion as the first call.

It then calls `ChangeApplier`. `prepare()` does not run again. Every change tool's `getInputSchema()` includes optional integer `approved_change_id`, so `ToolsCallHandler` can coerce and validate it with the other arguments. `AbstractChangeTool` refuses the argument on page connections even though the underlying schema accepts it.

Magento cannot prove here that the user agreed. The client's permission prompt for a destructive tool is the only other barrier, and "always allow" removes it for both calls. The method is therefore off by default and set by a person.

### `ChangeApplier`

The logic moves from `Tool/Change/Apply` and keeps its order:

1. Early refusals before any lock: another user; another client, or another token without a client; a change tool, or for a revert the original change tool, that is disabled or outside the tool selection; a cancelled, applied or expired row. Then the ACL resources in `acl_resources_json`, under the current role.
2. Named locks from `getLockNames()`, waiting 30 seconds, then the transaction.
3. The row again with `SELECT … FOR UPDATE`, and for a revert the original row, which must have no other applied revert.
4. `snapshot()` compared with `before_json`, then the expiry again.
5. `apply()`, or `restore()` with the original `before_json`; then the new `snapshot()` in `after_json`, the resolved diff and `applied_at`.
6. Commit, and release of the locks.

Two fixes, both as the Admin Edit Email controller does it (`Controller/Adminhtml/Edit/Index.php` in `magento2-edit-order-email`):

- It remembers `getTransactionLevel()` before it begins, and on failure rolls back until that level is reached. A failed rollback is logged and does not replace the original error.
- It releases each lock in its own `try`. A failure is logged, the other locks are still released, and the result of a committed change stays "applied".

Failures are mapped as before: the reasons of `InputException` and `ValidationException`, and the messages of `InputMismatchException` and `AlreadyExistsException`, reach the user; everything else becomes a generic failure that is logged.

### `change.revert` (`Tool/Change/Revert`)

It is a change tool with `change_id`. Before it returns any change values it refuses an unknown or pending change, a revert, a change with an applied revert, a change with a `revert_refusal`, a change whose current `snapshot()` differs from its `after_json`, and a connection that does not offer the original change tool. Otherwise it saves a revert row with the original payload, the current snapshot as `before_json`, the swapped diff, `reverts_change_id`, and the original's resources plus its own. The preview comes from `getRevertPreview()`. A revert cannot be reverted, so the chain stays one step long.

Its description says to use it for every undo, and never to request the old value as a new change.

### Approval method of a connection

- **Choice at creation:** on the consent page under "Allow changes through this connection", or in **New Connection** for manual connections. Label: **Confirm changes** with **On the page (recommended)** (default) and **In the chat**. Note: "Use the chat only when your app does not show the page. The assistant can then apply a change without asking you."
- **OAuth:** `Controller/Adminhtml/Oauth/Authorize` passes the choice to `AuthCodeIssuer::issue()` for `magebit_mcp_oauth_auth_code.approval_method`. At code exchange `Controller/OAuth/Token` reads it from that row and passes it to `AccessTokenIssuer::issue()` for `magebit_mcp_token.approval_method`. Both columns default to `page`. The choice stays out of OAuth `scope`. `RefreshTokenRotator` passes the old token's method to the issuer together with `allow_writes`.
- **Manual:** the New Connection save writes the method directly to the token. The Connections grid shows a read-only column. There is no action to edit the method.
- **Switching:** disconnect and connect the store again, select **In the chat** at consent and request a fresh preview. An earlier pending change keeps its method, even for the same user and client. A client with a cached tool list may need to refresh it.

### Tool definitions per connection

A change tool is `WriteMode::WRITE`, so the write gate offers and runs it only where changes are allowed. `ToolsListHandler` builds the hints and `_meta` of an `Api/ChangeToolInterface` from the connection's method:

- page: `readOnlyHint: true`, `destructiveHint: false`, `_meta.ui.resourceUri`. Remove `approved_change_id` only from the advertised schema. The assistant's call saves only a request; a destructive hint could prompt twice;
- chat: `readOnlyHint: false`, `destructiveHint: true`, keep `approved_change_id` in the schema and omit the page address.

The first version let a connection without changes allowed preview a change. A tool named `order_update_email` that can never update is confusing, so such a connection no longer gets change tools.

`Magebit_Mcp::tool_change_apply` is **Apply Approved Changes** for both methods. Change tools return it as a contextual resource, so a role without it is refused at the first call. `ToolsListHandler` leaves the change tools out for such a role. `change.revert` and its permission `Magebit_Mcp::tool_change_revert` are titled **Undo a Change**.

`ToolResourceTree` skips `Magebit_Mcp::tool_change_apply` when it builds the consent, New Connection and OAuth client tool pickers. The role editor keeps the permission. `ToolsListHandler` considers `change.decide` separately from the token's selection: include it only on a page connection with at least one change tool left after selection and the usual filters, and only if the decision tool itself passes the other filters. This works for both unrestricted and explicit tool lists, regardless of registry order.

### Pages

- `Model/App/PageRegistry`, filled through `di.xml`, maps a page to its file and its addresses: the current one and all earlier ones. `ResourcesListHandler` (`resources/list`) returns the current addresses, and `ResourcesReadHandler` (`resources/read`) serves any of them. `InitializeHandler` declares `resources`.
- The approval page is one self-contained HTML file, `view/base/web/mcp/change.html`, at `ui://magebit-mcp/change-v1.html`, with the media type `text/html;profile=mcp-app`. It loads nothing from the network. A change of the page raises the number, and the earlier address stays in the list.
- It shows the preview with `textContent` only, never as HTML, since emails and names come from customers.
- Ask `change.decide` for `status` on opening and once after an apply or cancel with no usable result. No reply within 60 seconds counts as no usable result, and a later reply is ignored. Keep the buttons hidden until a result permits them. Never repeat the decision automatically.
- Write, permission or rate checks may return a JSON-RPC error before the tool runs. If the status check also gives no usable result, or says `waiting`, since the store may not have started on the decision, show the error message the client supplied, or "The store did not confirm the change. Check the record before trying again." Show no buttons and claim no outcome.
- After a decision it sends the outcome to the assistant with `ui/update-model-context` where the client supports it. The assistant may still learn of it only by reading the record.
- It accepts the answer of `change.decide` from `structuredContent`, which is where the tested clients put it.
- When the page content is missing, it says that the preview did not arrive and offers no buttons.

One page serves every kind of change, because the store writes all texts.

### Table `magebit_mcp_change`

The columns stay as they are, with these additions:

| Column | Purpose |
| --- | --- |
| `approval_method` | `page` or `chat`, fixed when the change is saved |
| `approval_code_hash` | the hash of the code, unique; null for the chat |
| `arguments_json` | the arguments of the first call |
| `cancelled_at` | set by Cancel, and when an approval finds the change outdated |

`tool` holds the change tool's name. No data needs migrating: the module is not in use yet. Rows of the first version on development machines are deleted.

### Grid

As built, with an "Approved" column: "On the page" or "In the chat". It shows the technical `diff_json` lines, which the preview no longer shows.

### MCP version

The first task checks the page with the current versions in the three clients, with one fixed test tool. If a client needs a newer version, `2026-07-28` is added next to the older ones: `server/discover`, the version and client data in each request's `_meta`, and the new result envelope. That is a larger part of the work, so the result is reported before the rest is built.

## Risks / Trade-offs

- [In the chat method, the assistant can apply a change without asking.] → Off by default, set by a person who reads the note, visible in the grid, and only for the arguments that were previewed.
- [An assistant that can run commands on the user's computer could read the approval code from the client's files.] → Accepted. The user, connection and permission checks still apply, and the change is recorded.
- [Refunds and remakes use the same two methods and cannot be undone.] → The user decided to treat them the same. Their previews say that they cannot be undone.
- [A client can stop showing pages after an update.] → Nothing is applied without the page. Staff can reconnect and choose the chat method at consent.
- [A client may drop large page content.] → Check a change with many orders in all three clients. A missing preview leaves the page without buttons. Keep page content and the code in `_meta`.
- [Existing classes of the module change.] → The changes are small and additive, and other tools keep their definitions and results.
- [Locking reads can deadlock with other writers of the same rows.] → One side is rolled back, the change stays pending, and the user can press the button again.
- [A handler's external effects, such as a customer email, are not rolled back.] → Handlers send them after their database writes and before commit. A commit failure after sending is accepted.
- [A preview that became outdated still shows its buttons when it is opened again before anyone tried to apply it.] → Accepted. Pressing Apply changes nothing, says that the records changed and closes the change.
- [Change records grow without purging, and pending rows keep personal data until the next request deletes them.] → Both are behind the grid permission and the database.

## Migration Plan

`setup:upgrade` creates or extends the change table and adds the approval method to authorization codes and tokens. Existing connections default to the page. Only roles with all resources get the new permissions automatically. Clients that connected to a development version must refresh their tool list. Rollback: the previous module version; the table and columns can stay.
