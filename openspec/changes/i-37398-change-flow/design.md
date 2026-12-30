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
- `snapshot(int $entityId, array $payload): array` — a fresh read of every field the change writes and of every input its outcome depends on. It reads its main rows with locking reads (`SELECT … FOR UPDATE`), in a fixed order that the handler documents. A missing row cannot be locked: Magento's connections run at READ COMMITTED. A handler whose outcome depends on a row being absent must check that again in `apply()`, right before it writes. The same state gives the same array;
- `diff(array $snapshot, array $payload): array` — every changed field, as `{record, field, old, new}`, for the change record and the grid. It throws `ValidationException` when the snapshot no longer supports the payload;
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
- `notice`: one line about emails sent and undo;
- `target`, `data` and `emailsSentTo`: the assistant's data, with records that change in the same way in one entry.

A preview may read values that are not in the snapshot, such as the customer's name or a newsletter subscription. Putting them into the snapshot would refuse a change, or its later undo, for an edit that has nothing to do with it. A handler checks the user's permission with `AclChecker` before it names other records, and gives their number otherwise.

`Api/ChangeToolInterface` extends `ToolInterface` with `prepare(array $arguments): PreparedChange`. `PreparedChange` holds the entity type, entity ID and payload, or the validation errors. `Tool/Change/AbstractChangeTool` implements `execute()`, the write mode and the shared permission, so a module writes only the schema, the description and `prepare()`.

### The flow of a change tool

`AbstractChangeTool::execute()`:

1. With `approved_change_id`: see "Approval in the chat".
2. Otherwise it calls `prepare()`. On errors it returns `{"status": "invalid", "errors": […]}` and saves nothing.
3. `ChangePlanner::plan()` takes one `snapshot()`, builds `diff()`, `getRevertRefusal()` and `getPreview()` from it, deletes pending and cancelled rows past their expiry, and saves the row with the connection's approval method and the arguments.
4. It returns the result for that method.

A saved change that is never approved expires. Asking again saves another one; the stale check stops the second when both are approved.

### Results

The data for the assistant, in `structuredContent` for both methods:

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
  "instructions": "Nothing has changed yet. The user reviews and applies this on the page above. Reply with one short sentence saying so, and do not repeat the changes. If the user says that no page appeared, tell them to set \"Confirm changes\" to \"In the chat\" for this connection in Magento Admin."
}
```

- **On the page**, `_meta["magebit-mcp/change"]` holds the preview for the page and the approval code. `content` is empty. The preview texts are not in the data.
- **In the chat**, `status` is `needs_approval_in_chat`, and the data also has `preview_text` and `instructions`: "Show preview_text to the user as written and ask whether to apply it. Only if they agree, call order_update_email again with the same arguments and approved_change_id: 5." There is no `_meta` content.
- After an apply in the chat, the status is `applied`, with the change ID, the changes and `can_undo`.

`preview_text` is Markdown that one renderer makes from the same `ChangePreview`, with the total and the first five records of a longer list. It is written by the store because an assistant that words the preview can leave out an effect.

`Api/StructuredToolResultInterface` extends `ToolResultInterface` with `getStructuredContent()` and `getMeta()`. `ToolsCallHandler` adds `structuredContent` and `_meta` only for such results, so other tools answer as before. The audit summary holds only the change ID, entity type and entity ID.

The prototype worked without a text copy in all three clients. The MCP specification recommends one for older clients; none that staff use needs it.

### The approval code

`random_bytes(32)`, base64url. The row stores only its SHA-256 hash, compared with `hash_equals()`. The code finds the row and is not enough by itself: the user, connection, permissions and state are checked as well. The argument is named `approval_code` and is added to the sensitive names of `PiiRedactor`.

The code keeps the assistant from approving in clients that hide `_meta` from it. It is not a protection against an assistant that can read the client's local files; see Risks.

### `change.decide` (`Tool/Change/Decide`)

The page calls it with `approval_code` and `decision`: `apply`, `cancel` or `status`. It answers with structured data: `status` (`waiting`, `applied`, `cancelled`, `expired`, `outdated`, `refused`, `failed`, `unknown`) and `message`, a sentence that the page shows.

- It is `WriteMode::WRITE` and destructive, and its definition has `_meta.ui.visibility: ["app"]`.
- A refusal that the user can read, such as a changed record, is a normal result with its status, not a JSON-RPC error, because clients do not pass errors to the page in the same way.
- After `failed` and a busy record, the change is still pending, so the page keeps its buttons.
- It is not part of the tool selection on the consent page. The token's selection must hold the change tool that saved the row, which `ChangeApplier` checks. `ToolsCallHandler` skips only the selection check for it.
- `ToolsListHandler` leaves it out on connections that use the chat, and a call there is refused.

### Approval in the chat

With `approved_change_id`, `AbstractChangeTool` loads the row and refuses it unless:

- the connection's method and the row's method are both the chat;
- the row's `tool` is this tool;
- the other arguments equal the row's `arguments_json`, after the same coercion as the first call.

It then calls `ChangeApplier`. `prepare()` does not run again. On a connection that uses the page, `approved_change_id` is not in the input schema, and a call that sends it is refused.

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

- **Column:** `approval_method` on `magebit_mcp_token`, `page` by default. `RefreshTokenRotator` copies it to the new token together with `allow_writes`.
- **Where a person sets it:** the consent page, under "Allow changes through this connection", and the connection's form in System > MCP > Connections. The label is **Confirm changes** with **On the page (recommended)** and **In the chat**. The note says: "Use the chat only when your app does not show the page. The assistant can then apply a change without asking you."
- **Effect:** the next call uses the new value. A client that saved the tool list may need a refresh to see `approved_change_id`.
- `Token` listing: a column with the method.

### Tool definitions per connection

A change tool is `WriteMode::WRITE`, so the write gate offers and runs it only where changes are allowed. `ToolsListHandler` builds the hints and `_meta` of an `Api/ChangeToolInterface` from the connection's method:

- page: `readOnlyHint: true`, `_meta.ui.resourceUri`, no `approved_change_id`. The assistant's call saves only a request, as the hint describes. With a destructive hint, clients could ask for permission before the page asks again;
- chat: `readOnlyHint: false`, `destructiveHint: true`, `approved_change_id` added to the schema.

The first version let a connection without changes allowed preview a change. A tool named `order_update_email` that can never update is confusing, so such a connection no longer gets change tools.

`Magebit_Mcp::tool_change_apply` becomes the shared permission to apply approved changes, for both methods. Change tools return it as a contextual resource, so a role without it is refused at the first call. `ToolsListHandler` leaves the change tools out for such a role.

### Pages

- `Model/App/PageRegistry`, filled through `di.xml`, maps a page to its file and its addresses: the current one and all earlier ones. `ResourcesListHandler` (`resources/list`) returns the current addresses, and `ResourcesReadHandler` (`resources/read`) serves any of them. `InitializeHandler` declares `resources`.
- The approval page is one self-contained HTML file, `view/base/web/mcp/change.html`, at `ui://magebit-mcp/change-v1.html`, with the media type `text/html;profile=mcp-app`. It loads nothing from the network. A change of the page raises the number, and the earlier address stays in the list.
- It shows the preview with `textContent` only, never as HTML, since emails and names come from customers.
- It asks `change.decide` for the `status` when it opens, so a reopened page shows the outcome. When a decision gets no answer, it asks for the status before it offers the buttons again.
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
| `cancelled_at` | set by Cancel |

`tool` holds the change tool's name. No data needs migrating: the module is not in use yet. Rows of the first version on development machines are deleted.

### Grid

As built, with an "Approved" column: "On the page" or "In the chat". It shows the technical `diff_json` lines, which the preview no longer shows.

### MCP version

The first task checks the page with the current versions in the three clients, with one fixed test tool. If a client needs a newer version, `2026-07-28` is added next to the older ones: `server/discover`, the version and client data in each request's `_meta`, and the new result envelope. That is a larger part of the work, so the result is reported before the rest is built.

## Risks / Trade-offs

- [In the chat method, the assistant can apply a change without asking.] → Off by default, set by a person who reads the note, visible in the grid, and only for the arguments that were previewed.
- [An assistant that can run commands on the user's computer could read the approval code from the client's files.] → Accepted. The user, connection and permission checks still apply, and the change is recorded.
- [Refunds and remakes use the same two methods and cannot be undone.] → The user decided to treat them the same. Their previews say that they cannot be undone.
- [A client can stop showing pages after an update.] → Nothing is applied without the page, and the connection can be set to the chat.
- [Large previews were tested only in a simulated client.] → A task checks a change with many orders in the three clients. If a client drops large `_meta`, the preview can move to `structuredContent`; the code must stay in `_meta`.
- [Existing classes of the module change.] → The changes are small and additive, and other tools keep their definitions and results.
- [Locking reads can deadlock with other writers of the same rows.] → One side is rolled back, the change stays pending, and the user can press the button again.
- [A handler's external effects, such as a customer email, are not rolled back.] → Handlers send them after their database writes and before commit. A commit failure after sending is accepted.
- [Change records grow without purging, and pending rows keep personal data until the next request deletes them.] → Both are behind the grid permission and the database.

## Migration Plan

`setup:upgrade` creates or extends the table, adds the token column and the ACL resources. No role gets them, except roles with all resources. Clients that connected to a development version must refresh their tool list. Rollback: the previous module version; the table and the column can stay.
