# server-info Specification

## Purpose

Defines what the server tells a client about what it offers: the default description and instructions in the `initialize` answer, and the built-in prompts, so a client is never pointed to tools that the server does not serve.

## Requirements

### Requirement: Default description names no tool areas
The default server description and AI usage instructions SHALL not name tool areas or tools, such as catalog, sales or products by SKU, because which tools a server offers depends on the installed tool modules and the turned-off tools. A description or instructions set in the configuration SHALL be returned as before.

#### Scenario: Store without its own description
- **WHEN** a client initializes a connection to a store that has not set the server description or instructions
- **THEN** `serverInfo.description` and `instructions` name no tool area or tool

#### Scenario: Store with its own description
- **WHEN** the store has set the server description in Stores > Configuration or `app/etc/config.php`
- **THEN** `serverInfo.description` is that text

### Requirement: Built-in prompts only with their tools
A built-in prompt SHALL declare the tools its body asks the client to call. While any of them is turned off or not registered, `prompts/list` SHALL leave the prompt out, and `prompts/get` SHALL answer it as a prompt that is not registered. Prompts that declare no tools, including prompts written in the Admin, SHALL be offered as before.

#### Scenario: Health check with turned-off tools
- **WHEN** `system.cache.list`, `system.index.list` or `system.notification.list` is in the list of turned-off tools and a client lists the prompts
- **THEN** `system.health_check` is not in the list
- **AND** `prompts/get` for `system.health_check` fails with the prompt-not-found error and the message used for an unregistered prompt

#### Scenario: Refresh prompt with turned-off tools
- **WHEN** writes are allowed for the connection and `system.cache.flush`, `system.index.list` or `system.index.reindex` is turned off
- **THEN** `system.refresh_after_edit` is not in the prompt list

#### Scenario: Prompt whose tools are served
- **WHEN** `system.store.list` is not turned off and a client lists the prompts
- **THEN** `system.list_stores` is in the list, as before
