# Design

## Context

The module already has the parts this change builds on: per-admin OAuth 2.1 with PKCE S256, single-use authorization handoffs, hashed opaque tokens, rotating refresh tokens with replay detection, a check of the caller's current Admin permissions on every call, the wildcard grant (`scopes_json` NULL means "every tool the role allows"), and discovery metadata built by `Model/Url/PublicUrlBuilder`. A refresh already keeps a wildcard grant and its write flag (`RefreshTokenRotator`), and it narrows a wildcard to the client's tool list when the client has one. For a selection it clears the write flag when no selected tool writes, and `AccessTokenIssuer` derives a selection's granted scope from the selected tools; both change below.

What blocks standard MCP clients is described in proposal.md. Each fork change below is the smallest edit of the existing class that owns the behaviour, because the fork is rebased on every upstream release.

## Goals / Non-Goals

**Goals:**

- Local and hosted MCP clients connect with the MCP URL and a client ID, and no user fixes a callback port.
- The consent page records the user's tool and changes choices, and only served tools are offered.

**Non-Goals:**

- Client ID Metadata Documents, Dynamic Client Registration and protocol revisions after `2025-06-18`.
- Any change to the per-call request log, rate limiting, the bearer pipeline or the Admin token grid.
- Removing the shared-connector mode or Admin-issued tokens. The consuming store turns those off in its own module.
- A command-line option for public clients. Admins create them in the Admin.

## Decisions

### Public client = empty secret hash

A client is public when `client_secret_hash` is the empty string. The Admin "new client" form gets a choice between a client with a secret (the default, as now) and a public client. For a public client the save action stores an empty hash and the created page shows the client ID and says there is no secret. The token endpoint's `authenticateClient()` reads `client_id` from HTTP Basic or the body as now, then returns a public client without checking a secret. A client with a hash still needs the matching secret, and a missing secret is still `invalid_client`.

Alternative: a new `is_public` column. Rejected: a schema change for a flag the existing column already expresses. Rotating the secret of a public client gives it a secret and so makes it confidential; that is an explicit admin action and is accepted.

### `resource` check in the two endpoints

Both controllers compare `resource`, when present, with `PublicUrlBuilder::getResourceUrl()`, ignoring a trailing slash. The public authorize controller does it in `validateProtocolParams()`, after the redirect URI is validated, so the error goes back to the client by redirect. The token controller does it before dispatching the grant type, so it covers both grants. Tokens stay opaque and are only accepted by this server's bearer pipeline, so refusing another `resource` is all the binding RFC 8707 needs here.

### `iss` from the issuer the resource metadata advertises

`iss` is `PublicUrlBuilder::getIssuerUrl()`, the value in `authorization_servers`. It is added in both redirect helpers: the public authorize controller's error redirect and the Admin consent controller's `redirectToClient()`, which serves approval, denial and gate refusals. Both get `PublicUrlBuilder` through their constructors.

### Loopback matching on the string

`RedirectUriValidator::isAllowed()` treats each registered URI by its form. A registered URI that starts with `http://127.0.0.1` or `http://localhost` followed by `:`, `/` or the end gets only the port rule: the validator splits it into the part up to the host and the rest, drops a registered `:port` from the rest, and accepts the requested URI only if it is `<prefix>:<port><rest>` with `<port>` matching `[1-9][0-9]{0,4}` and at most 65535. The byte-exact comparison is not tried for these registrations, so a requested loopback URI without a port is refused. Every other registered URI keeps the byte-exact comparison. Nothing is parsed with `parse_url`, so PHP and a browser cannot read the requested URI differently. The validator is the only redirect check of the authorize and consent controllers, so both get the rule. The token endpoint keeps its own byte-exact comparison with the URI stored on the code.

### Handoff lifetime constant

`AuthorizeHandoffStorage::DEFAULT_TTL_SECONDS` becomes 600. The handoff stays single-use: it is consumed on the consent decision.

### Consent choices on the form, written to the existing columns

- **Served and selectable tools.** `ConsentViewModel::getTreeForRender()` removes tool leaves that are disabled (`DisabledTools`) or unavailable (`ToolAvailability`), and groups left without tools. It also marks a leaf not selectable when the user's role lacks the tool's underlying resource (`UnderlyingAclAwareInterface`), the static check `ToolsListHandler` already applies; the tree itself only checks the MCP resource. `ToolGrantResolver::intersect()` applies the same served and underlying-resource checks next to its MCP resource check, so a crafted form post or a client's tool list cannot grant such a tool. Argument-dependent resources (`ContextualAclAwareInterface`) stay a call-time check. `ToolResourceTree` is also used by the token form and stays unchanged.
- **Tool choice.** The form posts `tool_choice=all|selected`. For `all`, the auth code gets the wildcard sentinel when the client allows all tools, and otherwise the client's listed tools that are served and allowed by the role. For `selected`, it gets the ticked tools through `intersect()`, as now. The current automatic upgrade of a complete selection to a wildcard (`grantsAllAdminAccessibleTools()`) is removed: the user's choice decides.
- **Changes choice.** The form posts `allow_changes`, checked by default. The auth code scope becomes `mcp:read`, plus `mcp:write` when the box is checked. The token controller then takes `allow_writes` from that scope for every grant, instead of from the granted write tools for a selection.
- **Granted scope from the write flag.** `AccessTokenIssuer` computes the granted scope from `allowWrites` for every grant, as it already does for a wildcard (`wildcardProtocolScope()`), instead of from a selection's tools. The returned scope then always matches the recorded choice.
- **Refresh keeps the write flag.** `RefreshTokenRotator` passes the old token's `allow_writes` through unchanged instead of clearing it for a selection without write tools. The tool list is still narrowed to the client's cap, and a read-only connection's write tools are still filtered out, so the flag never grants more than the consent did. `RefreshTokenRotatorTest`'s expectation of the cleared flag changes accordingly. This reverts the effect of upstream commit `7157a79` for the fork; it is a one-line conflict to watch on rebase.

The note under the changes box says that each change still needs the user's role permission and a preview before it is applied. The store that uses this fork applies every write through a preview tool, and the base write tools are turned off there.

### `GET /mcp` before the pipeline

`Controller/Index/Index` also implements `HttpGetActionInterface` and returns 405 with `Allow: POST` at the start of `execute()` for GET, before the audit and authentication stages.

### Own configuration tab

`etc/adminhtml/system.xml` declares `<tab id="magebit">` with the label "Magebit", and `composer.json` drops `magebitcom/magento2-core` and declares `"version": "1.4.1"`.

## Risks / Trade-offs

- [The root-path authorization server metadata (`/.well-known/oauth-authorization-server` without a path) keeps naming the base URL as issuer, while `iss` names the `/mcp` issuer.] A client that skips the protected resource metadata and reads only the root form would see a mismatch. All probed clients follow `authorization_servers`; this is accepted and not handled.
- [The `magebit:mcp:oauth:client:create` command still creates only clients with a secret.] Admins create public clients in the Admin; a client with a secret keeps working for clients that send one.
- [The consent note mentions a preview that the base write tools do not have.] The base write tools stay turned off in the consuming store; the wording is accepted for this fork.
- [`composer.json` declares a fixed version.] It must be updated when the fork is rebased on a newer upstream release.

## Migration Plan

No data migration. Existing clients keep their secrets and existing tokens keep their grants. Deploying the module and running `setup:upgrade` is enough; rolling back restores the previous behaviour.
