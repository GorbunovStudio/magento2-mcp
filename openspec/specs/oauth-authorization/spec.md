# oauth-authorization Specification

## Purpose

Defines how the module's OAuth 2.1 authorization server accepts MCP clients, validates authorization and token requests, and answers them, so that standard MCP clients can connect with only the server URL and a client ID.

## Requirements

### Requirement: Public clients without a secret
An admin SHALL be able to create an OAuth client without a secret. The token endpoint SHALL accept such a client by its client ID alone; PKCE stays required for every authorization code. A client created with a secret SHALL still have to present it.

#### Scenario: Admin creates a public client
- **WHEN** an admin creates a client in the Admin and chooses that it has no secret
- **THEN** the client is saved and the Admin shows its client ID, and states that the client has no secret

#### Scenario: Public client exchanges a code without a secret
- **WHEN** a public client posts a valid authorization code, its `code_verifier`, its redirect URI and its `client_id`, with no client secret
- **THEN** the token endpoint issues an access token and a refresh token

#### Scenario: Public client refreshes without a secret
- **WHEN** a public client posts a valid refresh token and its `client_id`, with no client secret
- **THEN** the token endpoint issues a new token pair and revokes the presented refresh token

#### Scenario: Confidential client omits its secret
- **WHEN** a client that was created with a secret posts a token request without that secret
- **THEN** the token endpoint answers `invalid_client` with HTTP 401

### Requirement: Shared organization connectors can be turned off
The module SHALL have a setting, `magebit_mcp/oauth/allow_shared_connectors`, at default scope and on by default. While it is off, saving an OAuth client in shared organization connector mode SHALL be refused, in the Admin and on the command line, with a message that shared connectors are turned off.

#### Scenario: Setting on
- **WHEN** the setting is on and an admin saves a client in shared mode with a service Admin user
- **THEN** the client is saved as before

#### Scenario: Setting off
- **WHEN** the setting is off and an admin creates or edits a client in shared mode, in the Admin or with `magebit:mcp:oauth:client:create`
- **THEN** the save is refused with the message and the client is not saved in shared mode

#### Scenario: Personal clients while the setting is off
- **WHEN** the setting is off and an admin saves a client in personal mode
- **THEN** the client is saved as before

### Requirement: Discovery metadata advertises public clients and `iss`
The authorization server metadata SHALL list `none` in `token_endpoint_auth_methods_supported`, together with the secret-based methods, and SHALL set `authorization_response_iss_parameter_supported` to `true`.

#### Scenario: Client reads the metadata
- **WHEN** a client fetches the authorization server metadata for the issuer named in the protected resource metadata
- **THEN** `token_endpoint_auth_methods_supported` contains `none`, `client_secret_basic` and `client_secret_post`
- **AND** `authorization_response_iss_parameter_supported` is `true`

### Requirement: Tokens only for this MCP server
The authorization and token endpoints SHALL refuse a `resource` parameter that is not this server's MCP URL with `invalid_target`. A trailing slash SHALL NOT make a difference. A request without `resource` SHALL be accepted.

#### Scenario: Authorization request for another resource
- **WHEN** an authorization request carries a valid client and redirect URI and `resource=https://other.example/mcp`
- **THEN** the user is redirected back to the client with `error=invalid_target`, the request's `state` and `iss`
- **AND** no consent page is shown

#### Scenario: Token request for another resource
- **WHEN** a token request carries a `resource` other than this server's MCP URL
- **THEN** the token endpoint answers `invalid_target` and issues no token

#### Scenario: Request for this server
- **WHEN** an authorization or token request carries `resource` equal to the MCP URL in the protected resource metadata, with or without a trailing slash, or no `resource` at all
- **THEN** the request proceeds as before

### Requirement: `iss` in every authorization response
Every redirect from the authorization flow back to the client's redirect URI, with a code or with an error, SHALL carry `iss` equal to the issuer named in the protected resource metadata's `authorization_servers`.

#### Scenario: Approved authorization
- **WHEN** the user approves the consent page
- **THEN** the redirect to the client carries `code`, `state` and `iss`

#### Scenario: Denied or failed authorization
- **WHEN** the user denies the consent page, or the request fails a protocol check after the redirect URI was validated
- **THEN** the redirect to the client carries `error`, `state` and `iss`

### Requirement: Any port on a loopback redirect URI
A registered redirect URI starting with `http://127.0.0.1` or `http://localhost` SHALL match a requested URI only if it equals the registered string once a port is put directly after the host, replacing any registered port. The port SHALL be a decimal number from 1 to 65535 without a leading zero, so a requested loopback URI without a port does not match. A registered URI of any other form SHALL match only byte for byte.

#### Scenario: Local client picks a free port
- **WHEN** the client's registered redirect URI is `http://127.0.0.1/callback` and the authorization request asks for `http://127.0.0.1:49152/callback`
- **THEN** the redirect URI is accepted and the consent page shows `http://127.0.0.1:49152/callback`

#### Scenario: Registered port replaced
- **WHEN** the registered redirect URI is `http://localhost:3000/callback` and the request asks for `http://localhost:51000/callback`
- **THEN** the redirect URI is accepted

#### Scenario: Requests that only resemble a loopback callback
- **WHEN** the registered redirect URI is `http://127.0.0.1/callback` and the request asks for any of `http://127.0.0.1/callback` (no port), `http://attacker.example\@127.0.0.1:49152/callback`, `http://user@127.0.0.1:49152/callback`, `http://127.0.0.2:49152/callback`, `http://127.0.0.1:49152/other`, `http://127.0.0.1:49152/callback?x=1`, `http://127.0.0.1:49152/callback#x`, `http://127.0.0.1:0/callback`, `http://127.0.0.1:65536/callback`, `http://127.0.0.1:049152/callback` or `http://localhost:49152/callback`
- **THEN** the authorization endpoint refuses the redirect URI and shows the error on its own page, without redirecting

#### Scenario: Non-loopback redirect URI
- **WHEN** the registered redirect URI is `https://claude.ai/api/mcp/auth_callback` and the request asks for `https://claude.ai:8443/api/mcp/auth_callback`
- **THEN** the redirect URI is refused

### Requirement: Exact redirect URI at the code exchange
The token endpoint SHALL keep comparing the redirect URI of a code exchange with the one stored on the authorization code byte for byte, port included.

#### Scenario: Exchange with another port
- **WHEN** a code was issued for `http://127.0.0.1:49152/callback` and the client exchanges it with `redirect_uri=http://127.0.0.1:49153/callback`
- **THEN** the token endpoint answers `invalid_grant` and issues no token

### Requirement: Ten-minute authorization handoff
An authorization request SHALL stay valid for 10 minutes between the authorization endpoint and the consent decision, long enough for an Admin sign-in with two-factor authentication. It SHALL stay single-use and bound to its client, redirect URI and PKCE challenge.

#### Scenario: User signs in to the Admin first
- **WHEN** a user who is not signed in to the Admin starts an authorization, signs in with two-factor authentication and reaches the consent page within 10 minutes
- **THEN** the consent page is shown and approving it redirects to the client with a code

#### Scenario: Handoff expired or reused
- **WHEN** the consent page is opened or submitted more than 10 minutes after the authorization request, or its decision was already submitted once
- **THEN** the page says the authorization request has expired and asks the user to restart the connection from the client
