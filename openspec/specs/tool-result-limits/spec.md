# tool-result-limits Specification

## Purpose

Defines the shared rules that keep MCP tool results bounded: paging and counts for lists, detail levels for reads, partial long values and oversized results, so every tool that adopts them behaves alike.

## Requirements

### Requirement: Paged lists
A list tool that uses the shared paging SHALL take `page`, from 1 and defaulting to 1, and `page_size`, defaulting to 50 with a maximum the tool sets, at most 200. It SHALL return the page's items in a stable order that ends with a unique key, with `page`, `page_size` and the `total_count` of matching records.

#### Scenario: Second page
- **WHEN** a list tool with 130 matching records is called with `page=2` and `page_size=50`
- **THEN** it returns records 51 to 100 and `total_count` 130

#### Scenario: Page size above the maximum
- **WHEN** a list tool with a maximum of 200 is called with `page_size=500`
- **THEN** the call is refused as invalid arguments

### Requirement: Count without the list
A list tool that uses the shared paging SHALL take `count_only`. With `count_only=true` it SHALL return only `total_count`.

#### Scenario: How many rows match
- **WHEN** a list tool is called with `count_only=true`
- **THEN** the result contains `total_count` and no items

### Requirement: Summary and full reads
A tool that reads records or settings with the shared detail levels SHALL take `detail` with the values `summary`, the default, and `full`, and SHALL define what its summary leaves out.

#### Scenario: Default detail
- **WHEN** such a read tool is called without `detail`
- **THEN** it returns the summary level

### Requirement: Long values in parts
A text value longer than the level's cap, 200 characters for `summary` and 4,000 for `full`, SHALL be returned cut to the cap with its full `length` and the `next_offset` to continue from. A tool that returns such a value for one named item SHALL take `offset` to return the next part.

#### Scenario: Reading a long setting in parts
- **WHEN** a 9,000-character setting is read alone with `detail=full`
- **THEN** the result gives its first 4,000 characters, `length` 9,000 and `next_offset` 4,000
- **AND** reading it again with `offset=4000` gives the next 4,000 characters and `next_offset` 8,000

### Requirement: Oversized results say how to narrow
A result without paging that would hold more than 200 entries SHALL return the first 200 with `truncated: true` and a message naming the arguments that narrow the request.

#### Scenario: A very wide settings read
- **WHEN** a `system.config.get` call would return more than 200 entries
- **THEN** it returns 200 entries, `truncated: true`, and a message suggesting a narrower path or a `scope_code`

### Requirement: Compact JSON results
A tool that follows the shared result rules SHALL return its JSON text without indentation or line breaks between values. `system.whoami`, `system.store.list` and `system.config.get` follow this rule.

#### Scenario: Compact settings read
- **WHEN** a connection calls `system.config.get`, `system.whoami` or `system.store.list`
- **THEN** the result's text is JSON on one line, with no indentation, and decodes to the same data as before

### Requirement: Short fixed lists are not paged
A list whose length is fixed by store setup and stays small, such as websites and store views, SHALL be returned whole, without paging.

#### Scenario: Store list
- **WHEN** a connection calls `system.store.list`
- **THEN** it returns every website, store and store view in one result
