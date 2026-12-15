# Tasks

Unit tests and PHPStan run in a Magento project that has this branch installed as `magebitcom/magento2-mcp-module`: `vendor/bin/phpunit -c dev/tests/unit/phpunit.xml.dist <module-path>/Test/Unit` and `vendor/bin/phpstan analyse <module-path> -c <module-path>/phpstan.neon`. The Budsies store runs PHPUnit 12, and some unchanged upstream tests use APIs it no longer has (for example `MockBuilder::addMethods()` and docblock data providers). Run both checks once on the unchanged `budsies` revision in the same project to record the baseline. New and changed tests are written for that PHPUnit version; porting unrelated upstream tests is not part of this change.

## 1. Packaging

- [ ] 1.1 In `composer.json`, remove `magebitcom/magento2-core` and add `"version": "1.4.1"`; declare `<tab id="magebit">` with the label "Magebit" in `etc/adminhtml/system.xml`. Verify that `setup:upgrade` and `setup:di:compile` pass without `magebitcom/magento2-core` installed and that Stores > Configuration shows Magebit > MCP Server.

## 2. Authorization and token endpoints

- [ ] 2.1 Public clients: add the public/secret choice to the new-client Admin form and its save action, store an empty secret hash for a public client, and show "no secret" on the created page; let the token endpoint accept a public client by client ID alone. Cover with unit tests that a public client gets tokens for both grants without a secret and that a client with a secret is still refused `invalid_client` without it. Verify in the Admin that a new public client shows its client ID and no secret.
- [ ] 2.2 Add `none` to `token_endpoint_auth_methods_supported` and `authorization_response_iss_parameter_supported: true` to the authorization server metadata; extend `AuthorizationServerMetadataTest`.
- [ ] 2.3 Refuse a `resource` other than the MCP URL with `invalid_target` in the public authorize controller (redirect with `state` and `iss`) and in the token controller; accept a trailing slash and a missing `resource`. Cover both endpoints with unit tests.
- [ ] 2.4 Add `iss` from `PublicUrlBuilder::getIssuerUrl()` to every redirect to the client in the public authorize controller and the Admin consent controller, injected through the constructors. Cover the approval, denial and protocol-error redirects with unit tests.
- [ ] 2.5 Implement loopback port matching in `RedirectUriValidator` as design.md describes. Extend `RedirectUriValidatorTest` with every accepted and refused URI of the spec's scenarios, including the port-less `http://127.0.0.1/callback` against its own registration, plus `http://localhost.evil.example:1234/callback` against a `http://localhost/callback` registration.
- [ ] 2.6 Set `AuthorizeHandoffStorage::DEFAULT_TTL_SECONDS` to 600 and update `AuthorizeHandoffStorageTest`.
- [ ] 2.7 Answer `GET /mcp` with 405 and `Allow: POST` before the pipeline in `Controller/Index/Index`. Verify with `curl -i <base>/mcp` that the response is 405 with `Allow: POST`.

## 3. Consent page

- [ ] 3.1 Show the requested redirect URI, port included, on the consent page under the client name.
- [ ] 3.2 Leave disabled and unavailable tools out of the consent tree and out of `ToolGrantResolver::intersect()`, and make a tool whose underlying resource the role lacks not selectable in the tree and not grantable in `intersect()`. Extend `ToolGrantResolverTest` with a disabled tool that is ticked but not granted, and with a role that holds a tool's MCP resource but not its underlying `Magento_Config::config`, both for a selection and for a client limited to that tool.
- [ ] 3.3 Add the tool choice ("All tools my role allows, now and later", selected by default, or "Only the tools I select" with the tree) and the "Allow changes through this connection" checkbox, checked by default, with the note from the spec. Write the wildcard or the selected tools and the scope from the checkbox onto the auth code, and remove the automatic wildcard upgrade. Cover the four combinations of tool choice and changes choice, the empty selection and a client limited to a tool list with unit tests.
- [ ] 3.4 Take `allow_writes` from the auth code's scope for every grant in the token controller, compute the granted scope from `allow_writes` in `AccessTokenIssuer`, and keep the old `allow_writes` on refresh in `RefreshTokenRotator`. Cover with unit tests the returned scope and the stored flag across the code exchange and one refresh for: a wildcard grant with the box checked (`mcp:read mcp:write`), a selection of only read tools with the box checked (`mcp:read mcp:write`, flag kept after refresh), and a selection with a write tool and the box unchecked (`mcp:read`, no writes). Update the `RefreshTokenRotatorTest` case that expected the flag to be cleared.
- [ ] 3.5 Open the consent page in a browser against a local Magento with a public client and check that it shows the client name, the redirect URI with its port, only served tools, both choices with their defaults, and the note.

## 4. Checks

- [ ] 4.1 Run the module's unit tests and PHPStan level 9 with the commands above and compare them with the recorded baseline: every new and changed test passes, and no test or PHPStan error that passed or was absent on the baseline fails.
