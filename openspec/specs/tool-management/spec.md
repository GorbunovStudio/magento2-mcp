# tool-management Specification

## Purpose

Defines what the Admin's MCP Tool Management page lists and changes when the list of turned-off tools is set in the deployment configuration, and how the ACL check treats turned-off tools, so a store can hide tools it does not serve without deleting their code.

## Requirements

### Requirement: A pinned list of turned-off tools is read-only on the Tool Management page
While `magebit_mcp/tools/disabled` is set in the deployment configuration (`app/etc/config.php`, `app/etc/env.php` or an environment variable), the Tool Management page SHALL leave out the tools that list turns off, SHALL show a note that the list is set in the deployment configuration and cannot be changed on the page, and SHALL offer no Enable or Disable button. While the list is not pinned, the page SHALL list every registered tool with its button, as before.

#### Scenario: Pinned list
- **WHEN** the deployment configuration turns off 17 of 20 tools and an admin opens System > MCP > Tools
- **THEN** the page lists the other 3 tools as enabled, with the note and without Enable or Disable buttons

#### Scenario: List not pinned
- **WHEN** an admin turned a tool off on the page and nothing pins the list
- **THEN** the page still lists that tool as disabled with an Enable button, and enabling it works and is confirmed

### Requirement: A toggle reports only a change it made
While the list of turned-off tools is pinned, a request to enable or disable a tool SHALL be refused with an error saying that the list is set in the deployment configuration, and nothing SHALL be saved or confirmed. A request for the state a tool already has SHALL be answered with a notice that the tool is already in that state, and SHALL NOT be confirmed as a change.

#### Scenario: Toggle request against a pinned list
- **WHEN** the list is pinned and an enable or disable request for any tool reaches the page's toggle action
- **THEN** the page shows that error and no success message, and the tool's state does not change

#### Scenario: Toggle from a stale page
- **WHEN** nothing pins the list, an admin disables a tool in one browser tab, then clicks Disable for the same tool in a second tab loaded before that
- **THEN** the page shows a notice that the tool is already disabled and no success message

### Requirement: The ACL check ignores turned-off tools
`bin/magento magebit:mcp:tools:validate-acl` SHALL NOT report or fail on a tool that the list of turned-off tools turns off, so a store can mark such a tool's ACL resource disabled to hide it from role and tool trees. Every other tool SHALL still need its ACL resource declared.

#### Scenario: Turned-off tool with a disabled resource
- **WHEN** a store turns off `system.log.tail` and marks `Magebit_Mcp::tool_system_log_tail` disabled in its `acl.xml`
- **THEN** the command exits successfully, does not name `system.log.tail`, and its success message says that every tool that is not turned off has its ACL resource declared

#### Scenario: Served tool with an undeclared resource
- **WHEN** a tool that is not turned off references an ACL resource no `acl.xml` declares
- **THEN** the command lists it and fails, as before
