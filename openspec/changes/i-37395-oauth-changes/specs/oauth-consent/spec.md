# Spec Delta

## Purpose

Defines what the OAuth consent page shows an Admin user and which choices it records, and how those choices bound the tokens issued and refreshed for the connection.

## ADDED Requirements

### Requirement: Consent page names the client and the return address
The consent page SHALL show the client's name and the exact redirect URI, port included, that the user is sent back to after the decision.

#### Scenario: Consent for a hosted client
- **WHEN** an Admin user opens the consent page for a client named "Claude" whose request uses `https://claude.ai/api/mcp/auth_callback`
- **THEN** the page names "Claude" and shows `https://claude.ai/api/mcp/auth_callback`

### Requirement: Consent page lists only served tools
The consent page SHALL list only tools the server serves: tools that are registered, available, and not turned off in the disabled-tools configuration. Tools the user's role does not allow SHALL stay listed but not selectable, as before.

#### Scenario: A disabled tool
- **WHEN** `system.log.tail` is listed in `magebit_mcp/tools/disabled` and an Admin user opens the consent page
- **THEN** the page does not list `system.log.tail`

### Requirement: Tool choice
The consent page SHALL offer two tool choices: all tools the user's role allows, now and later, which is selected by default, and a selection of the listed tools. A connection granted all tools SHALL get every tool that the user's current role allows on each call, including tools added after the consent. A connection granted a selection SHALL get only the selected tools that the user's current role allows.

#### Scenario: All tools, then a new tool is deployed
- **WHEN** a user approves with "all tools my role allows" and a later deployment adds a tool their role allows
- **THEN** the connection's next `tools/list` includes the new tool, without reconnecting

#### Scenario: A selection
- **WHEN** a user chooses a selection, ticks only `system.whoami` and approves
- **THEN** the connection's `tools/list` contains `system.whoami` only, even after tools are added later

#### Scenario: Empty selection
- **WHEN** a user chooses a selection, ticks no tool and approves
- **THEN** the user is redirected back to the client with `error=access_denied`

#### Scenario: Client limited to a tool list
- **WHEN** the client was created with a list of allowed tools rather than all tools, and the user approves with "all tools my role allows"
- **THEN** the connection gets the listed tools that are served and that the user's role allows, and no tools added later

### Requirement: Changes choice
The consent page SHALL offer "Allow changes through this connection", checked by default and shown whether or not any write tool is served, with a note that each change still needs the user's role permission and a preview before it is applied. Write tools SHALL run on the connection only when the box was checked and writes are allowed store-wide.

#### Scenario: Changes allowed before any write tool exists
- **WHEN** no write tool is served and a user approves with all tools and the box checked
- **THEN** the issued token allows writes and its granted scope is `mcp:read mcp:write`
- **AND** a write tool deployed later can run on the connection when the user's role allows it and writes are allowed store-wide

#### Scenario: Read-only connection
- **WHEN** a user unchecks "Allow changes through this connection" and approves
- **THEN** the issued token does not allow writes
- **AND** every write tool call on that connection is refused, whatever tools are selected or added later

### Requirement: Refresh keeps the user's choices
Refreshing a token SHALL never widen the tool choice or the changes choice recorded at consent. A full grant SHALL stay a full grant with its changes choice, a selection SHALL never gain tools, and a refresh SHALL never turn writes on. To change either choice the user SHALL reconnect.

#### Scenario: Full grant refreshed
- **WHEN** a connection granted all tools with changes allowed refreshes its token
- **THEN** the new token still covers all tools the role allows, now and later, and still allows changes

#### Scenario: Read-only connection refreshed
- **WHEN** a read-only connection refreshes its token
- **THEN** the new token still does not allow writes
