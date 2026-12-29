# Proposal

## Why

The Budsies store connects staff AI clients (Claude, ChatGPT, Claude Code, OpenCode, Cursor) to Magento through this module, each user signing in with their own Admin account. As shipped, the module's OAuth server makes every client hold a secret, accepts tokens for any `resource`, sends no `iss`, gives an Admin sign-in with two-factor authentication only 60 seconds, and matches loopback redirect URIs byte for byte, so local clients that pick a free port cannot connect. Its consent page lists tools the server does not serve and cannot record "every tool my role allows, now and later" or "allow changes" as the user's own choices.

Beyond OAuth, the store needs a few general changes that belong with the code they change rather than in a store module patching it: users who may connect should see and revoke their own connections, a revoke must not report success for a connection that a refresh has already renewed, `system.whoami` should name the user's role, `system.config.get` should be usable for everyday settings reads without ever returning secrets, and tools need shared rules that keep results bounded.

## What Changes

- **Public clients.** An admin can create a client without a secret. The token endpoint accepts such a client by its client ID alone, with PKCE still required, and the metadata advertises `none` next to the secret methods. Clients with a secret keep working as before.
- **Tokens for this server only (RFC 8707).** A `resource` that is not this server's MCP URL is refused with `invalid_target` at the authorization and token endpoints.
- **The redirect URI on the consent page.** The page shows the exact redirect URI it will send the user back to, port included.
- **`iss` in the authorization response (RFC 9207).** Every redirect back to the client carries `iss` equal to the advertised authorization server, and the metadata says so with `authorization_response_iss_parameter_supported`.
- **Consent choices.** The consent page lists only the tools the server serves. It records two choices of the user: the tools ("all tools my role allows, now and later" or a selection) and "Allow changes through this connection", checked by default. The changes choice alone sets the token's write flag and granted scope, and a refresh keeps it. A full grant stays full on refresh, and a selection never grows. A tool whose Magento permission the user's role lacks is not offered for selection.
- **A setting that turns off shared organization connectors.** On by default, as upstream; when off, no OAuth client can be saved in shared mode.
- **Own connections on the Connections page.** Users with the connect permission open the existing MCP Connections page and see and revoke only their own connections that are not revoked, so the entries each token renewal leaves behind do not bury them; users who also have the MCP Connections permission keep seeing and managing everyone's.
- **No false revoke confirmation.** Revoking a connection row that a refresh renewed, or that was revoked meanwhile, says so and asks to revoke the current entry; a mass revoke leaves such rows out and says so once.
- **Turned-off tools out of the way.** While the list of turned-off tools is pinned in the deployment configuration, the Tool Management page leaves those tools out and changes nothing, instead of confirming toggles that have no effect. `magebit:mcp:tools:validate-acl` ignores turned-off tools, so a store can hide their ACL resources from the role editor and the tool trees.
- **No ignored revoke failure.** A mass revoke that fails for some connections says how many and logs each failure, instead of confirming only the ones that worked.
- **`system.whoami` names the role.**
- **`system.store.list` points to the right arguments.** Its description says that website and store view codes go into `website_code` and `scope_code`, instead of naming a tool the module does not ship.
- **`system.config.get` for everyday reads.** It reads one field, a group, or one field across a section's groups, at one scope or across every website or store view, with summary and full detail levels and option labels keyed by their values. A `scope_code` without a website or store view scope is refused instead of silently reading the default. Encrypted, password and secret-like settings come back only as set or not set. Long values come back in parts. The reading is a service other modules can build named settings reads on.
- **Shared result limits.** Next to the existing `Pagination` schema preset, helpers for page defaults, `count_only`, paged result fields and long values in parts, used by `system.config.get` and available to every tool. `system.whoami`, `system.store.list` and `system.config.get` return compact JSON.
- **Only prompts the server can finish.** A built-in prompt is not offered while a tool it asks the client to call is turned off, and the default server description and instructions no longer promise catalog, sales or other tool areas the server may not serve.
- **`GET /mcp` answers 405** with `Allow: POST`, as the Streamable HTTP transport requires from a server without an SSE stream.
- **A 10-minute authorization handoff**, instead of 60 seconds, so an Admin sign-in with two-factor authentication fits in it.
- **Any port on a loopback redirect URI (RFC 8252 §7.3).** A registered `http://127.0.0.1/...` or `http://localhost/...` URI matches the same URI with any port. Every other redirect URI stays an exact match.
- **No `magebitcom/magento2-core` dependency.** The module declares its own `Magebit` configuration tab, the only thing it used from that package.
- **Package version.** `composer.json` declares `1.4.1`, the upstream version this fork is based on, so consumers can alias the fork's branches to it.

## Capabilities

### New Capabilities

- `oauth-authorization`: How the OAuth authorization server accepts clients, validates authorization and token requests, and answers them: public clients, shared connectors, the `resource` check, `iss`, loopback redirect URI matching, the handoff lifetime and the discovery metadata.
- `oauth-consent`: What the consent page shows and records, and how the recorded choices bound the issued and refreshed tokens.
- `connection-management`: Who sees and revokes which connections on the MCP Connections page, and what a revoke reports.
- `tool-management`: What the Tool Management page lists and changes while the list of turned-off tools is pinned, and how the ACL check treats turned-off tools.
- `system-tools`: What `system.whoami`, `system.store.list` and `system.config.get` return and who may call them.
- `tool-result-limits`: The shared rules that keep tool results bounded: paging, counts, detail levels, long values and compact JSON.
- `server-info`: What the server tells a client it offers: the default description and instructions, and which built-in prompts it lists.
- `mcp-endpoint`: How the `/mcp` endpoint answers HTTP methods other than POST.
- `module-packaging`: The module's Composer metadata and the packages it needs.

### Modified Capabilities

None. The repository has no specs yet.

## Impact

- Code: the public and Admin `authorize` controllers, the `token` controller, `RedirectUriValidator`, `AuthorizeHandoffStorage`, the authorization server metadata, the consent template and its view model, `ToolGrantResolver`, `AccessTokenIssuer`, `RefreshTokenRotator`, the OAuth client create form and its save action, `AuthorizationOptionsValidator`, the token grid's index, revoke and mass-revoke controllers, its collection and actions column, `ConnectionOwnerGuard`, the Admin menu, the Tool Management view model, template and toggle action, `ValidateAclCommand`, `Tool/System/WhoAmI`, `Tool/System/StoreList`, `Tool/System/ConfigGet` and a new `Model/Config/ConfigReader` service, the prompt list and get handlers, the four `Prompt/System` prompts and a new optional prompt interface, new result helpers next to `Model/Tool/Schema/Preset/Pagination`, `Controller/Index/Index.php`, `etc/adminhtml/system.xml`, `etc/config.xml` and `composer.json`.
- No database schema change: a public client stores an empty secret hash in the existing column.
- Behaviour changes for existing installs: the consent page, the stricter `resource` check, the shape of `system.config.get` results, the revoke messages, the default server description and instructions, and built-in prompts hidden while their tools are turned off. Existing confidential clients and existing tokens keep working.
- Dependency: `magebitcom/magento2-core` is no longer required.
