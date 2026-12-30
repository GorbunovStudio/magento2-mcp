# mcp-endpoint Specification

## Purpose

Defines how the `/mcp` endpoint answers HTTP requests outside its JSON-RPC POST pipeline, so that Streamable HTTP clients can tell that the server offers no SSE stream.

## Requirements

### Requirement: GET on the MCP endpoint
The `/mcp` endpoint SHALL answer a GET request with HTTP 405 and an `Allow: POST` header, without authentication and without running the JSON-RPC pipeline.

#### Scenario: Client probes for an SSE stream
- **WHEN** a client sends `GET /mcp`, with or without a bearer token
- **THEN** the response is HTTP 405 with `Allow: POST`

#### Scenario: POST is unchanged
- **WHEN** a client sends `POST /mcp` with a JSON-RPC request
- **THEN** the request goes through the existing pipeline as before
