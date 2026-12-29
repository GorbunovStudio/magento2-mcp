# system-tools Specification

## Purpose

Defines what the module's `system.whoami`, `system.store.list` and `system.config.get` tools return and who may call them, so a client can tell who it acts for, find the codes of the store's websites and store views, and read effective store settings without ever receiving a secret.

## Requirements

### Requirement: `system.whoami` names the role
`system.whoami` SHALL report, in addition to the Admin user and the write flags, the name of the Admin user's current role.

#### Scenario: Client asks who is signed in
- **WHEN** a connection approved by an Admin user whose role is "Customer Service" calls `system.whoami`
- **THEN** the result names that Admin user, contains `"role": "Customer Service"`, and still reports `allow_writes`, `store_allow_writes` and `token_allow_writes`

### Requirement: `system.store.list` points to the code arguments
The description of `system.store.list` SHALL say that its website codes go into other tools' `website_code` argument and its website or store view codes into `scope_code`, and SHALL name no tool the module does not ship.

#### Scenario: Client reads the tool description
- **WHEN** a client lists the tools
- **THEN** the description of `system_store_list` mentions `website_code` and `scope_code` and does not mention `sales_order_list` or `store_id` filtering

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
The tool SHALL read at the default scope unless asked otherwise. With `scope=websites` or `scope=stores` and a `scope_code` it SHALL read at that website or store view; without a `scope_code` it SHALL return the values of every website or every store view, each entry naming its scope code. A `scope_code` given without `scope=websites` or `scope=stores` SHALL be refused, so a request about one website never silently gets the default value.

#### Scenario: Payment methods per website
- **WHEN** the tool is called with `path=payment/*/active` and `scope=websites`
- **THEN** each entry names a website code and a payment method and says whether that method is enabled on that website

#### Scenario: Unknown scope code
- **WHEN** the tool is called with `scope=websites` and a `scope_code` that is not a website code
- **THEN** the call fails with a message naming the unknown code

#### Scenario: Scope code without a scope
- **WHEN** the tool is called with `path=carriers/tablerate/title` and `scope_code=waggables_site` but without `scope`, or with `scope=default`
- **THEN** the call fails with the message "`scope_code` needs `scope` = `websites` or `stores`." and nothing is read

### Requirement: Detail levels of a settings read
The tool SHALL take `detail=summary`, the default, or `detail=full`, with the caps of the shared result limits. A summary entry SHALL give the path, scope, scope code and value. A full entry SHALL also give the field's label and, for a field with predefined options, `option_labels`.

#### Scenario: Summary entry
- **WHEN** the tool is called with `path=general/country/default` and no `detail`
- **THEN** the entry gives the path, scope, scope code and value, without a label or `option_labels`

### Requirement: Option labels keyed by value
`option_labels` SHALL be a JSON object that maps each selected value that has an option to that option's label. A selected value without an option SHALL be left out of the object without changing the labels of the others. A value stored as a number SHALL get its option label as a value stored as a string does.

#### Scenario: Option labels
- **WHEN** the tool is called with `path=general/country/default` and `detail=full`, and the default country is `US`
- **THEN** the entry gives `US` as the value and `"option_labels": {"US": "United States"}`

#### Scenario: Selected value without an option
- **WHEN** the tool is called with `path=general/country/allow` and `detail=full`, and the allowed countries include a code that is no longer a country option, such as `AN`, next to `GB` and `US`
- **THEN** `option_labels` maps `GB` to "United Kingdom" and `US` to "United States", and has no key `AN`

#### Scenario: Option value zero
- **WHEN** a Yes/No field's value is `0` and the tool is called for it with `detail=full`
- **THEN** `option_labels` is the object `{"0": "No"}`, not a list

#### Scenario: Value set as a number
- **WHEN** a select field's value is set in `app/etc/config.php` as a number rather than a string, and the tool is called for it with `detail=full`
- **THEN** `option_labels` maps that number, as a string key, to its option's label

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
