# Spec Delta

## Purpose

Defines what the module's `system.whoami` and `system.config.get` tools return and who may call them, so a client can tell who it acts for and read effective store settings without ever receiving a secret.

## ADDED Requirements

### Requirement: `system.whoami` names the role
`system.whoami` SHALL report, in addition to the Admin user and the write flags, the name of the Admin user's current role.

#### Scenario: Client asks who is signed in
- **WHEN** a connection approved by an Admin user whose role is "Customer Service" calls `system.whoami`
- **THEN** the result names that Admin user, contains `"role": "Customer Service"`, and still reports `allow_writes`, `store_allow_writes` and `token_allow_writes`

### Requirement: Settings read by field, group or section field
`system.config.get` SHALL return effective values of settings declared in Stores > Configuration, including values pinned in `app/etc/config.php` or `app/etc/env.php`. Its `path` SHALL name one field (`section/group/field`), every field of a group (`section/group`), or one field in every group of a section (`section/*/field`). The result SHALL be a list of entries, one per field and scope.

#### Scenario: One field
- **WHEN** the tool is called with `path=general/country/allow`
- **THEN** the result has one entry with that path, scope `default` and the allowed countries

#### Scenario: A whole group
- **WHEN** the tool is called with `path=carriers/flatrate`
- **THEN** the result has one entry per field of the Flat Rate group

#### Scenario: One field across a section
- **WHEN** the tool is called with `path=carriers/*/active`
- **THEN** the result has one entry per shipping method saying whether it is enabled

#### Scenario: Value pinned in a deployment file
- **WHEN** a setting is set in `app/etc/config.php` or `app/etc/env.php` and also stored in the database with another value
- **THEN** the tool returns the value from the deployment file, as Magento applies it

#### Scenario: Path that is not a declared setting
- **WHEN** the tool is called with a path that no Stores > Configuration field declares, or with a path under `magebit_mcp`
- **THEN** the call is refused as forbidden and nothing is read

### Requirement: Scope of a settings read
The tool SHALL read at the default scope unless asked otherwise. With `scope=websites` or `scope=stores` and a `scope_code` it SHALL read at that website or store view; without a `scope_code` it SHALL return the values of every website or every store view, each entry naming its scope code.

#### Scenario: Payment methods per website
- **WHEN** the tool is called with `path=payment/*/active` and `scope=websites`
- **THEN** each entry names a website code and a payment method and says whether that method is enabled on that website

#### Scenario: Unknown scope code
- **WHEN** the tool is called with `scope=websites` and a `scope_code` that is not a website code
- **THEN** the call fails with a message naming the unknown code

### Requirement: Detail levels of a settings read
The tool SHALL take `detail=summary`, the default, or `detail=full`, with the caps of the shared result limits. A summary entry SHALL give the path, scope, scope code and value. A full entry SHALL also give the field's label and, for a field with predefined options, the label of each selected option.

#### Scenario: Option labels
- **WHEN** the tool is called with `path=general/country/default` and `detail=full`
- **THEN** the entry gives the country code as the value and the country name as its option label

### Requirement: Secrets only as set or not set
For a field that Magento stores encrypted or shows as a password or obscured value, and for a path whose name marks it as a secret, the tool SHALL return only whether a value is set, never the value or its option label.

#### Scenario: Encrypted carrier password
- **WHEN** the tool is called for a group that contains an encrypted password field, at either detail level
- **THEN** that field's entry says whether a password is set and contains no value

### Requirement: Settings read permissions
`system.config.get` SHALL require its own MCP permission, the Magento "Configuration" permission and the permission of every Stores > Configuration section whose fields it reads, checked against the caller's current role.

#### Scenario: Role without the section permission
- **WHEN** a user whose role has the tool's permission and "Configuration", but not the Shipping Methods section, reads `carriers/*/active`
- **THEN** the call is refused as forbidden and nothing is read
