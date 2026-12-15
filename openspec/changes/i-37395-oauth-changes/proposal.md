# Proposal

## Why

The Budsies store connects staff AI clients (Claude, ChatGPT, Claude Code, OpenCode, Cursor) to Magento through this module, each user signing in with their own Admin account. As shipped, the module's OAuth server makes every client hold a secret, accepts tokens for any `resource`, sends no `iss`, gives an Admin sign-in with two-factor authentication only 60 seconds, and matches loopback redirect URIs byte for byte, so local clients that pick a free port cannot connect. Its consent page also lists tools the server does not serve and cannot record "every tool my role allows, now and later" or "allow changes" as the user's own choices.

## What Changes

- **Public clients.** An admin can create a client without a secret. The token endpoint accepts such a client by its client ID alone, with PKCE still required, and the metadata advertises `none` next to the secret methods. Clients with a secret keep working as before.
- **Tokens for this server only (RFC 8707).** A `resource` that is not this server's MCP URL is refused with `invalid_target` at the authorization and token endpoints.
- **The redirect URI on the consent page.** The page shows the exact redirect URI it will send the user back to, port included.
- **`iss` in the authorization response (RFC 9207).** Every redirect back to the client carries `iss` equal to the advertised authorization server, and the metadata says so with `authorization_response_iss_parameter_supported`.
- **Consent choices.** The consent page lists only the tools the server serves. It records two choices of the user: the tools ("all tools my role allows, now and later" or a selection) and "Allow changes through this connection", checked by default. The changes choice alone sets the token's write flag and granted scope, and a refresh keeps it. A full grant stays full on refresh, and a selection never grows. A tool whose Magento permission the user's role lacks is not offered for selection.
- **`GET /mcp` answers 405** with `Allow: POST`, as the Streamable HTTP transport requires from a server without an SSE stream.
- **A 10-minute authorization handoff**, instead of 60 seconds, so an Admin sign-in with two-factor authentication fits in it.
- **Any port on a loopback redirect URI (RFC 8252 §7.3).** A registered `http://127.0.0.1/...` or `http://localhost/...` URI matches the same URI with any port. Every other redirect URI stays an exact match.
- **No `magebitcom/magento2-core` dependency.** The module declares its own `Magebit` configuration tab, the only thing it used from that package.
- **Package version.** `composer.json` declares `1.4.1`, the upstream version this fork is based on, so consumers can alias the fork's branches to it.

## Capabilities

### New Capabilities

- `oauth-authorization`: How the OAuth authorization server accepts clients, validates authorization and token requests, and answers them: public clients, the `resource` check, `iss`, loopback redirect URI matching, the handoff lifetime and the discovery metadata.
- `oauth-consent`: What the consent page shows and records, and how the recorded choices bound the issued and refreshed tokens.
- `mcp-endpoint`: How the `/mcp` endpoint answers HTTP methods other than POST.
- `module-packaging`: The module's Composer metadata and the packages it needs.

### Modified Capabilities

None. The repository has no specs yet.

## Impact

- Code: the public and Admin `authorize` controllers, the `token` controller, `RedirectUriValidator`, `AuthorizeHandoffStorage`, the authorization server metadata, the consent template and its view model, `ToolGrantResolver`, `AccessTokenIssuer`, `RefreshTokenRotator`, the OAuth client create form and its save action, `Controller/Index/Index.php`, `etc/adminhtml/system.xml` and `composer.json`.
- No database schema change: a public client stores an empty secret hash in the existing column.
- Behaviour for existing confidential clients and existing tokens is unchanged, apart from the consent page and the stricter `resource` check.
- Dependency: `magebitcom/magento2-core` is no longer required.
