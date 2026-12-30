# mcp-app-pages Specification

## Purpose

Lets the module supply pages that MCP clients show in the chat, and give each reader of a tool result what it needs: content for the person on the page, and data for the assistant.

## Requirements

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
A tool SHALL be able to return structured data for the assistant and page content in `_meta`. Page-only content SHALL NOT appear in structured data or text. Change tools using chat approval SHALL also return their structured data as one JSON text block so a client that reads only text gets the same result.

#### Scenario: Result with page content
- **WHEN** a tool returns data and page content
- **THEN** the structured data holds only the data, `_meta` holds the page content, and the text content is empty

#### Scenario: Chat approval in a text-only client
- **WHEN** a client reads only `content` from the change tool on a chat connection
- **THEN** one JSON text block gives the same preview text, change ID, instructions and other data as `structuredContent`, without an approval code or page content
- **AND** the approval result is also available in both forms

#### Scenario: Existing tools
- **WHEN** a client calls a tool that returns text only
- **THEN** its result is the same as before this change

### Requirement: A tool can be meant for the page only
A tool definition SHALL be able to name the page that shows its result, and to say that only a page may call the tool. The server SHALL NOT rely on the client to hide such a tool from the assistant.

#### Scenario: Tool definitions
- **WHEN** a client lists the tools on a page connection with a change tool
- **THEN** a change tool names its page, and the decision tool is marked for pages only
