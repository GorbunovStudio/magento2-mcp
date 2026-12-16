# Tasks

Unit tests and PHPStan run in a Magento project that has this branch installed as `magebitcom/magento2-mcp-module`, as in `i-37395-oauth-changes`: `vendor/bin/phpunit -c dev/tests/unit/phpunit.xml.dist <module-path>/Test/Unit` and `vendor/bin/phpstan analyse <module-path> -c <module-path>/phpstan.neon`. In the Budsies store, this branch is installed by task 1.2 of `i-37398-magento-mcp-support-email`. New tests are written for the store's PHPUnit 12.

## 1. Storage and contracts

- [x] 1.1 Add `magebit_mcp_change` to `etc/db_schema.xml` with the columns, indexes and set-NULL foreign keys of design.md, and update `etc/db_schema_whitelist.json`. Add the resource model under `Model/ResourceModel/`. Verify with `setup:upgrade` creating the table.
- [x] 1.2 Add `Api/ChangeHandlerInterface`, `Api/ChangePlannerInterface`, `Api/Data/ChangeActor`, `Model/Change/ChangeHandlerPool` and `Model/Change/ChangePlanner`, with the preferences in `etc/di.xml`. Cover `ChangePlanner` with unit tests: one snapshot passed to `diff()` and `getRevertRefusal()`; the stored row (user, client, or token without a client, tool, snapshot, payload, diff, resources from the tool and the handler, `revert_refusal`, `expires_at` 15 minutes ahead); a `ValidationException` from `diff()` passed through with no row stored; deletion of expired pending rows only; the returned fields; and an unknown entity type throwing.

- [ ] 1.3 Add the **Pending Change Lifetime (minutes)** field, its `config.xml` default and `ModuleConfig::getChangeLifetimeSeconds()` as design.md describes, and use it in `ChangePlanner` in place of `LIFETIME_SECONDS`. Mention the setting where `README.md` describes the change tools. Cover with unit tests: the getter for an unset value (15 minutes), 5, 0 and 120 (clamped to 1 and 60) and a non-scalar value; and `ChangePlanner` storing `expires_at` from the getter. In the local Admin, check that the field shows under MCP Server > General at default scope only. Set it to 1, preview a change, and check that applying it after a minute is refused with "preview again". Set it back to 15.

## 2. Tools

- [x] 2.1 Add `Tool/Change/Apply` (`change.apply`) as design.md describes, with `Magebit_Mcp::tool_change_apply` in `etc/acl.xml`, its `ToolRegistry` entry and the `change` domain label. Cover it with unit tests:
  - `getContextualAclResources()` for a known, unknown and malformed ID;
  - refusal of another user, another client, another token without a client, a tool outside the token selection, an expired row and an applied row;
  - refusal by the locked reread of a row applied or deleted while waiting for the locks;
  - refusal of a row that expires while waiting for the locks, and of one that expires while `snapshot()` waits, with the handler's `apply()` not called;
  - for a revert row, refusal when the original preview tool is outside the token selection or the original already has another applied revert;
  - an apply with a renewed token of the same client;
  - a stale snapshot refused;
  - a lock timeout refused with the row still pending;
  - a handler failure rolled back with the locks released and the row still pending;
  - an aggregate `InputException` with two field errors returning both reasons, and `InputMismatchException` and `AlreadyExistsException` messages passed through;
  - another `LocalizedException` and a `RuntimeException` rolled back and rethrown as a non-localized exception, so the generic answer is returned;
  - `restore()` called for a revert row with the original `before_json`, the payload and its actor;
  - `after_json` and `applied_at` set, and the result fields, on success.
- [x] 2.2 Add `Tool/Change/RevertPreview` (`change.revert_preview`) with `Magebit_Mcp::tool_change_revert_preview` and its `ToolRegistry` entry. Cover it with unit tests: refusal of unknown and pending rows, of a revert row, of a row with an applied revert (also when its records are back at its after state), of a row with a `revert_refusal` (with that reason), of a changed-since row, and of an original preview tool outside the token selection, each before any change values are returned; a pending revert not blocking a new one; and the revert row's payload, before snapshot, swapped diff, link, resources and `revert_refusal`.
- [x] 2.3 Check that `bin/magento magebit:mcp:tools:validate-acl` passes and that `magebit:mcp:tools:list` shows `change.apply` as a write tool and `change.revert_preview` as a read tool.

## 3. Changes grid

- [ ] 3.1 Add `Magebit_Mcp::mcp_changes`, the System > MCP > Changes menu entry, its controller and `magebit_mcp_change_listing` as design.md describes, following the audit log grid. Cover the changes and revert column renderers with unit tests ("Reversible", "Not reversible: <reason>", "Reverted by #N", "Reverts #N"), and the collection's join with a pending and an applied revert. In a browser against the local store, with rows from the store's task 5.2, check the columns, the revert states, the filters and the alignment. Check that a role without the permission is denied, and that the consent page and the role editor offer the two tools but not the grid permission as a tool.

## 4. Documentation

- [x] 4.1 Describe adding a kind of change (handler, `di.xml` pool entry, preview tool calling the planner) with a short example in `docs/EXTENDING.md`. Add the two tools and `Magebit_Mcp::mcp_changes` to `README.md`, and the table to the database section of `CLAUDE.md`. Check that the example's class and argument names match the code.

## 5. Checks

- [x] 5.1 Run the module's PHPStan and the new and changed unit tests in the store project; both pass apart from the baseline failures recorded in `i-37395-oauth-changes`.
