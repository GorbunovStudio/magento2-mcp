# Tasks

Unit tests and PHPStan run in a Magento project that has this branch installed as `magebitcom/magento2-mcp-module`: `vendor/bin/phpunit -c dev/tests/unit/phpunit.xml.dist <module-path>/Test/Unit` and `vendor/bin/phpstan analyse <module-path> -c <module-path>/phpstan.neon`. New tests are written for the store's PHPUnit 12.

Checked tasks are finished work of the first version that stays. The first version's `change.apply` and `change.revert_preview` tasks are replaced by sections 4 and 5.

## 1. Finished and kept

- [x] 1.1 The table `magebit_mcp_change` and its resource model.
- [x] 1.2 `Api/ChangeHandlerInterface`, `Api/ChangePlannerInterface`, `Api/Data/ChangeActor`, `ChangeHandlerPool` and `ChangePlanner`.
- [x] 1.3 The **Pending Change Lifetime (minutes)** setting.
- [x] 1.4 The System > MCP > Changes grid with its permission and column renderers.

## 2. Check the page with the current MCP versions

- [x] 2.1 On a development branch, return a fixed page and a fixed preview from one test tool, with `resources/list`, `resources/read`, `structuredContent` and `_meta`, on the versions `2025-06-18` and `2025-03-26`. In Claude Web, ChatGPT and OpenChamber, check that the page opens, shows content from `_meta`, and can call a tool that is marked for pages only. Report the result on #37398 with the MCP version each client used, before the next sections. If a client needs `2026-07-28`, add its support to the design and to these tasks first. Result: all three clients use `2025-06-18`, so no version is added.

## 3. Pages and tool results

- [x] 3.1 Add `Model/App/PageRegistry`, `ResourcesListHandler` and `ResourcesReadHandler`, and declare `resources` in `InitializeHandler`, as design.md describes. Unit tests: the list with current addresses only; reading the current and an earlier address; an unknown address; the declared capability.
- [x] 3.2 Add `Api/StructuredToolResultInterface` and its use in `ToolsCallHandler`, and the page and visibility `_meta` in `ToolsListHandler`. Unit tests: a page result with empty text; chat preview and approval results with one JSON text block equal to the structured data, including the preview, instructions and ID where applicable, without page content or a code; an unchanged text-only tool.
- [x] 3.3 Add `approval_code` to the sensitive names of `PiiRedactor`. Unit test: the code is not in the logged arguments.

## 4. Approval

- [x] 4.1 Add **Confirm changes** to consent and New Connection and a read-only column to Connections. Store `approval_method` on `magebit_mcp_oauth_auth_code` and `magebit_mcp_token` (default `page`). Pass the choice through `AuthCodeIssuer`, code exchange, `AccessTokenIssuer` and `RefreshTokenRotator`, and save it directly for manual connections. Unit tests: default and both choices on each path, including a code exchange and refresh that preserve `chat` without changing scope. Inspect both forms and the read-only grid in the Admin.
- [x] 4.2 Add `approval_method`, `approval_code_hash`, `arguments_json` and `cancelled_at` to `magebit_mcp_change`. Update the whitelist for all three tables and verify with `setup:upgrade`.
- [x] 4.3 Add `Api/Data/ChangePreview`, `getPreview()` and `getRevertPreview()` to the handler contract, and the renderer of `preview_text`. Unit tests for the renderer: effects with none, five and six records, a change that cannot be undone, and Markdown characters in customer values.
- [x] 4.4 Add `Api/ChangeToolInterface`, `PreparedChange` and `AbstractChangeTool`, and extend `ChangePlanner`. Unit tests: validation errors save nothing; the page result holds the code and the preview only in `_meta`; the chat result holds the preview text and no code; the row's method, arguments and code hash; deletion of expired pending and cancelled rows only.
- [x] 4.5 Move the logic of `Tool/Change/Apply` to `ChangeApplier` and remove the tool. Keep its unit tests, and add: a cancelled row; the ACL recheck; a handler that leaves a nested transaction open, with every level rolled back and the original error reported; a failed rollback that is logged; an unlock error after the commit, with the result "applied", the other locks released and the error logged.
- [x] 4.6 Add `change.decide` with `Magebit_Mcp::tool_change_apply` (**Apply Approved Changes**). In `ToolsCallHandler` exempt only the decision tool from direct selection; check the saved tool and, on undo, the original tool. Unit tests: apply, cancel, status and the status/message table in design.md, including wrong code, another user/client, chat method, lost permission, busy records and Magento rejections. Exercise decisions with and without the required tools selected.
- [x] 4.7 Include optional `approved_change_id` in each change tool's schema. Test chat approval through `ToolsCallHandler`, including coercion and validation: identical arguments apply without repeating `prepare()` and return only `status`, `change_id` and `can_undo`. Refuse other arguments, another tool, a page row or the argument on a page connection.
- [x] 4.8 In `ToolsListHandler`, remove `approved_change_id` from the advertised page schema only. Test both methods' hints, arguments and page address; no change tools without writes or the shared permission; `change.decide` only on page connections offering a change tool, including explicit selections with one change tool or only reads. Exclude the shared permission from `ToolResourceTree`. In the browser check consent, New Connection and OAuth client pickers and verify that the role editor retains the permission.
- [x] 4.9 Add the approval page as design.md describes. In a browser with a simulated client, check at 700 and 340 pixels wide, light and dark: approve, cancel, reopen, buttons for each status in the table, a missing preview, "Show all" with 149 orders and a customer name that contains HTML. Lose a decision reply: check status once without replaying the decision. When both calls fail, check the supplied error and the fallback text without buttons.

## 5. Revert

- [x] 5.1 Replace `change.revert_preview` with `change.revert` and its ACL resource, both titled **Undo a Change**. Keep the refusal tests and add page and chat approvals: no undoability line in the preview, `can_undo: false` in the data and `approved_change_id` naming the revert's own ID.

## 6. Grid and documentation

- [x] 6.1 Add the "Approved" column to the Changes grid. In a browser, check the columns, the revert states, the filters and the alignment with rows from the store's checks, that a role without the permission is denied, and that the consent page and the role editor do not offer the grid permission as a tool.
- [x] 6.2 Update `docs/EXTENDING.md` (a handler with its preview, and a change tool), `README.md` (tools, permissions, approval methods and reconnect instructions, page addresses) and `CLAUDE.md` (replace the statement that resources are unimplemented, include them in initialization, update OAuth and database descriptions). Remove the obsolete `change.apply` reference from the lifetime setting's help. Check the example's class and argument names against the code.

## 7. Checks

- [x] 7.1 Run the module's PHPStan, the unit tests, `bin/magento magebit:mcp:tools:validate-acl` and `magebit:mcp:tools:list`. All pass apart from the baseline failures recorded in `i-37395-oauth-changes`.
