# module-packaging Specification

## Purpose

Defines the module's Composer metadata and the packages it requires, so that a store can install this fork from a branch and keep the dependency set small.

## Requirements

### Requirement: Declared package version
The module's `composer.json` SHALL declare version `1.4.1`, the upstream release this fork is based on, so a consumer can require a fork branch aliased to that version.

#### Scenario: Store requires the fork branch
- **WHEN** a Magento project requires `magebitcom/magento2-mcp-module` as `dev-budsies as 1.4.1` from a repository that serves this fork
- **THEN** Composer resolves the fork's `budsies` branch and treats it as version `1.4.1` for other packages' constraints

### Requirement: No Magebit core package
The module SHALL NOT require `magebitcom/magento2-core`. It SHALL declare the `magebit` Admin configuration tab itself, so its settings stay under Stores > Configuration > Magebit > MCP Server.

#### Scenario: Installed without the core package
- **WHEN** the module is installed in a Magento project that does not have `magebitcom/magento2-core`
- **THEN** `setup:upgrade` and `setup:di:compile` succeed
- **AND** Stores > Configuration shows the MCP Server section under a "Magebit" tab
