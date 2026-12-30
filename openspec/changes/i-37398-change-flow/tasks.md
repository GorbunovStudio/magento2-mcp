# Tasks

Unit tests and PHPStan run in a Magento project that has this branch installed as `magebitcom/magento2-mcp-module`: `vendor/bin/phpunit -c dev/tests/unit/phpunit.xml.dist <module-path>/Test/Unit` and `vendor/bin/phpstan analyse <module-path> -c <module-path>/phpstan.neon`. New tests are written for the store's PHPUnit 12.

Checked tasks are finished work of the first version that stays. The first version's `change.apply` and `change.revert_preview` tasks are replaced by sections 4 and 5.

## 1. Finished and kept

- [x] 1.1 The table `magebit_mcp_change` and its resource model.
- [x] 1.2 `Api/ChangeHandlerInterface`, `Api/ChangePlannerInterface`, `Api/Data/ChangeActor`, `ChangeHandlerPool` and `ChangePlanner`.
- [x] 1.3 The **Pending Change Lifetime (minutes)** setting.
- [x] 1.4 The System > MCP > Changes grid with its permission and column renderers.

## 2. Check the page with the current MCP versions

- [ ] 2.1 On a development branch, return a fixed page and a fixed preview from one test tool, with `resources/list`, `resources/read`, `structuredContent` and `_meta`, on the versions `2025-06-18` and `2025-03-26`. In Claude Web, ChatGPT and OpenChamber, check that the page opens, shows content from `_meta`, and can call a tool that is marked for pages only. Report the result on #37398 with the MCP version each client used, before the next sections. If a client needs `2026-07-28`, add its support to the design and to these tasks first.

## 3. Pages and tool results

- [ ] 3.1 Add `Model/App/PageRegistry`, `ResourcesListHandler` and `ResourcesReadHandler`, and declare `resources` in `InitializeHandler`, as design.md describes. Unit tests: the list with current addresses only; reading the current and an earlier address; an unknown address; the declared capability.
- [ ] 3.2 Add `Api/StructuredToolResultInterface` and its use in `ToolsCallHandler`, and the page and visibility `_meta` in `ToolsListHandler`. Unit tests: a structured result with empty text; a text-only tool whose definition and result are unchanged.
- [ ] 3.3 Add `approval_code` to the sensitive names of `PiiRedactor`. Unit test: the code is not in the logged arguments.

## 4. Approval

- [ ] 4.1 Add `approval_method` to `magebit_mcp_token`, copy it in `RefreshTokenRotator`, and add **Confirm changes** to the consent page, the connection form and the Connections grid. Unit tests: the default, the copy on refresh, and saving both values. In the Admin, check both forms.
- [ ] 4.2 Add the columns `approval_method`, `approval_code_hash`, `arguments_json` and `cancelled_at` to `magebit_mcp_change` and the whitelist. Verify with `setup:upgrade`.
- [ ] 4.3 Add `Api/Data/ChangePreview`, `getPreview()` and `getRevertPreview()` to the handler contract, and the renderer of `preview_text`. Unit tests for the renderer: effects with none, five and six records, a change that cannot be undone, and Markdown characters in customer values.
- [ ] 4.4 Add `Api/ChangeToolInterface`, `PreparedChange` and `AbstractChangeTool`, and extend `ChangePlanner`. Unit tests: validation errors save nothing; the page result holds the code and the preview only in `_meta`; the chat result holds the preview text and no code; the row's method, arguments and code hash; deletion of expired pending and cancelled rows only.
- [ ] 4.5 Move the logic of `Tool/Change/Apply` to `ChangeApplier` and remove the tool. Keep its unit tests, and add: a cancelled row; the ACL recheck; a handler that leaves a nested transaction open, with every level rolled back and the original error reported; a failed rollback that is logged; an unlock error after the commit, with the result "applied", the other locks released and the error logged.
- [ ] 4.6 Add `change.decide`. Unit tests: apply, cancel and status; a wrong code; another user and another client; status after each outcome; refusals returned as results with their message; the call refused on a connection that uses the chat; a tool selection without the change tool.
- [ ] 4.7 Add the approval in the chat. Unit tests: the same arguments apply the change; other arguments, another tool, a row saved for the page, and a connection that uses the page are refused; `prepare()` is not called again.
- [ ] 4.8 Build the definitions of change tools per connection in `ToolsListHandler`. Unit tests: hints, page address and `approved_change_id` for both methods; no change tools without changes allowed or without `Magebit_Mcp::tool_change_apply`; `change.decide` only for the page.
- [ ] 4.9 Add the approval page as design.md describes. In a browser with a simulated client, check at 700 and 340 pixels wide, light and dark: approve, cancel, reopen after a decision, an expired and an outdated change, a missing preview, an answer that does not arrive, "Show all" with 149 orders, and a customer name that contains HTML.

## 5. Revert

- [ ] 5.1 Replace `change.revert_preview` with `change.revert` and its ACL resource. Keep the unit tests of its refusals, and add the page and the chat approval, with `approved_change_id` naming the revert's own ID.

## 6. Grid and documentation

- [ ] 6.1 Add the "Approved" column to the Changes grid. In a browser, check the columns, the revert states, the filters and the alignment with rows from the store's checks, that a role without the permission is denied, and that the consent page and the role editor do not offer the grid permission as a tool.
- [ ] 6.2 Update `docs/EXTENDING.md` (a handler with its preview, and a change tool), `README.md` (tools, permissions, both approval methods, page addresses) and the database section of `CLAUDE.md`. Check that the example's class and argument names match the code.

## 7. Checks

- [ ] 7.1 Run the module's PHPStan, the unit tests, `bin/magento magebit:mcp:tools:validate-acl` and `magebit:mcp:tools:list`. All pass apart from the baseline failures recorded in `i-37395-oauth-changes`.
