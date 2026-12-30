# Spec Delta

## Purpose

Lets the module supply pages that MCP clients show in the chat, and give each reader of a tool result what it needs: content for the person on the page, and data for the assistant.

## ADDED Requirements

### Requirement: Clients can read the module's pages
The server SHALL offer its pages as MCP resources with `ui://` addresses and the MCP Apps media type, and SHALL declare that it has resources. A page SHALL hold no store data. Reading a page SHALL need an authenticated connection, like every other call.

#### Scenario: A client opens the page
- **WHEN** a client reads the address that a tool definition names
- **THEN** the server returns the page

#### Scenario: Unknown address
- **WHEN** a client reads an address the server never offered
- **THEN** the call fails with a message that the resource was not found

### Requirement: Page addresses keep working after an update
When a page changes, its address SHALL change with it, and every earlier address SHALL return the current page. The current page SHALL be able to show the result of the current tools.

#### Scenario: A client kept an earlier address
- **WHEN** a client that saved the tool list before an update reads the earlier address
- **THEN** the server returns the current page and the change can be approved on it

### Requirement: A tool result separates the page's content from the assistant's data
A tool SHALL be able to return data for the assistant as structured data, and content for its page in the result's `_meta`. Content that is meant only for the page SHALL NOT appear in the structured data or in the text of the result. A tool that returns structured data SHALL NOT have to repeat it as text.

#### Scenario: Result with page content
- **WHEN** a tool returns data and page content
- **THEN** the structured data holds only the data, `_meta` holds the page content, and the text content is empty

#### Scenario: Existing tools
- **WHEN** a client calls a tool that returns text only
- **THEN** its result is the same as before this change

### Requirement: A tool can be meant for the page only
A tool definition SHALL be able to name the page that shows its result, and to say that only a page may call the tool. The server SHALL NOT rely on the client to hide such a tool from the assistant.

#### Scenario: Tool definitions
- **WHEN** a client lists the tools
- **THEN** a change tool names its page, and the decision tool is marked for pages only
