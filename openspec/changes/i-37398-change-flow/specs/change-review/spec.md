# Spec Delta

## Purpose

The shared way MCP tools change store data: a preview shows every change and saves it as a pending change, a separate apply carries out exactly that change once, each applied change is recorded for review in the Admin, and an applied change can be reverted the same way. Modules add their own kinds of change and preview tools on top of it.

## ADDED Requirements

### Requirement: A preview saves a pending change
A preview tool SHALL validate the requested change and, when it is valid, save it as a pending change and return its change ID, its expiry time one pending-change lifetime later, whether it could be reverted and why not, and every record that will change with old and new values, read together with the state that apply checks. A change that fails validation SHALL return the reasons and no change ID. A preview SHALL change no store data and SHALL be allowed on a connection without changes allowed.

#### Scenario: Valid change
- **WHEN** staff preview a valid change
- **THEN** the result gives a change ID, its expiry time and each record that will change with its old and new values
- **AND** no store data has changed

#### Scenario: Invalid change
- **WHEN** staff preview a change that fails validation
- **THEN** the result gives the reasons and no change ID

#### Scenario: Read-only connection
- **WHEN** staff preview a change on a connection without changes allowed
- **THEN** the preview is returned, and applying it is refused as in "Apply needs changes allowed"

### Requirement: Apply is bound to the user and the connection
`change.apply` SHALL take only a change ID. It SHALL apply a pending change only for the Admin user who previewed it, through the same connection: the same OAuth client, or the same token for a connection created in the Admin. A renewed access token of that connection SHALL still be the same connection, and separate connections of one Admin user to one client SHALL count as one.

#### Scenario: Apply after the client renewed its token
- **WHEN** the client renewed its access token between the preview and the apply
- **THEN** the change is applied

#### Scenario: Another Admin user
- **WHEN** another Admin user calls `change.apply` with the change ID
- **THEN** the call is refused and nothing changes

#### Scenario: Another client of the same user
- **WHEN** the same Admin user calls `change.apply` through a connection of another client
- **THEN** the call is refused and nothing changes

### Requirement: A pending change is applied at most once and only in time
`change.apply` SHALL refuse a change ID that is unknown, already applied, or past its expiry time, judged after it has taken the change's locks and read its records, immediately before it changes anything. Of two concurrent applies of one pending change, at most one SHALL succeed.

#### Scenario: Expired change
- **WHEN** staff apply a change more than one pending-change lifetime after its preview
- **THEN** the call is refused with a message to preview again

#### Scenario: The change expires while apply waits for a lock
- **WHEN** an apply starts before the expiry time and gets the change's locks, or finishes reading its records, after it
- **THEN** the call is refused with a message to preview again, and nothing changes

#### Scenario: Second apply
- **WHEN** staff apply a change that was already applied
- **THEN** the call is refused and nothing changes again

#### Scenario: Concurrent applies
- **WHEN** two applies of the same pending change run at the same time
- **THEN** one applies the change and the other is refused, and one change record exists

### Requirement: Apply refuses records changed since the preview
`change.apply` SHALL compare the current state of the records the preview read, including the records its outcome depends on, with their state at the preview, and refuse the change when they differ. It SHALL read that state after taking the change's locks and holding its records against other applies until it finishes.

#### Scenario: The record changed in between
- **WHEN** a record of the pending change was changed in the Admin after the preview
- **THEN** the call is refused with a message to preview again, and nothing changes

#### Scenario: A record the outcome depends on changed
- **WHEN** a record that the preview's outcome depends on, but that the change does not write, changed after the preview
- **THEN** the call is refused with a message to preview again, and nothing changes

#### Scenario: Two previews of the same record
- **WHEN** two pending changes of the same record are applied one after the other or at the same time
- **THEN** the first is applied and the second is refused with a message to preview again

### Requirement: Apply rechecks permissions
`change.apply` SHALL require its own MCP permission and, under the user's current role, the preview tool's MCP permission and the Magento permissions of the kind of change. When the connection has a tool selection, it SHALL include the preview tool, and for a revert also the tool that made the original change.

#### Scenario: The role lost a permission after the preview
- **WHEN** the user's role lost the Magento permission the preview required before the apply
- **THEN** the call is refused for the missing permission and nothing changes

#### Scenario: The connection does not offer the preview tool
- **WHEN** the connection's tool selection includes `change.apply` but not the tool that made the preview
- **THEN** the call is refused and nothing changes

### Requirement: Apply needs changes allowed
`change.apply` SHALL be a write tool that asks the client for confirmation. It SHALL run only on a connection with changes allowed and while MCP write tools are on store-wide.

#### Scenario: Connection without changes allowed
- **WHEN** staff call `change.apply` on a connection approved without "Allow changes through this connection"
- **THEN** the call is refused as a write that this connection does not allow

#### Scenario: Write tools off store-wide
- **WHEN** MCP write tools are turned off in the store configuration
- **THEN** `change.apply` is refused for every connection

### Requirement: A failed apply changes nothing
When applying a change fails, all its database changes SHALL be rolled back and the pending change SHALL stay usable until it expires. A rejection by Magento validation SHALL return each of its reasons; any other failure SHALL return a generic message without technical details.

#### Scenario: Magento rejects the data
- **WHEN** Magento's validation rejects the change during apply
- **THEN** the result gives each of Magento's reasons, including every field reason of an aggregate rejection, no database change remains, and the same change ID can be applied after the cause is fixed

#### Scenario: An unexpected failure
- **WHEN** applying fails for a reason that is not a Magento validation rejection
- **THEN** the result gives a generic failure message, no database change remains, and the failure is logged

#### Scenario: The records are busy
- **WHEN** another process holds a lock the change needs for longer than the wait time
- **THEN** the call is refused with a message to try again, and nothing changes

### Requirement: Every applied change is recorded
Each applied change, reverts included, SHALL be recorded with its change ID, the time, the Admin user, the client, the preview tool, the records, the changed values, their before and after state, and whether it can be reverted. `change.apply` SHALL return the change ID and whether it can be reverted. The record SHALL keep the user's and client's names when they are later deleted.

#### Scenario: Applied change
- **WHEN** staff apply a change
- **THEN** the result gives the change ID and whether it can be reverted, and the change record holds the user, client, tool, records, changed values and their before and after state

### Requirement: Revert restores the before state
`change.revert_preview` SHALL preview restoring the before state of an applied change, under its own MCP permission, the original change's permissions and, in a tool selection, the original preview tool. It SHALL refuse a change that cannot be reverted, with the reason, a revert, an already reverted change, and a change whose records no longer have their after state. The revert SHALL be applied with `change.apply` and recorded linked to the original.

#### Scenario: Revert of a reversible change
- **WHEN** staff preview a revert of a reversible change whose records are unchanged since, and apply it
- **THEN** the records have their before state again, and a new change record names the reverted change

#### Scenario: Records changed since the change
- **WHEN** a record of the original change was changed after it was applied
- **THEN** the revert preview is refused with a message that the records changed since

#### Scenario: Irreversible change
- **WHEN** staff preview a revert of a change recorded as not reversible
- **THEN** the revert preview is refused with the reason recorded for that change

#### Scenario: Already reverted
- **WHEN** staff preview a revert of a change that already has an applied revert, even after its records returned to the change's after state
- **THEN** the revert preview is refused and names the revert

#### Scenario: Revert of a revert
- **WHEN** staff preview a revert of a change that is itself a revert
- **THEN** the revert preview is refused with a message to preview the change again instead

#### Scenario: A connection without the original preview tool
- **WHEN** a connection whose tool selection holds `change.revert_preview` and `change.apply` but not the tool that made the original change previews or applies its revert
- **THEN** the call is refused before any change values are returned, and nothing changes

#### Scenario: A role without the original change's permission
- **WHEN** a user whose role lacks a permission the original change required previews its revert
- **THEN** the call is refused for the missing permission

### Requirement: Change records are readable only in the Admin
The Admin SHALL show applied changes in a read-only **System > MCP > Changes** grid behind its own permission. The grid SHALL show each change's ID, time, Admin user, client, tool, record, changed values, and whether it is reversible (with the reason when not), was reverted and by which change. No MCP tool SHALL list change records, and pending changes SHALL NOT appear in the grid.

#### Scenario: A role with the grid permission
- **WHEN** an Admin user whose role holds the MCP changes permission opens the grid
- **THEN** each applied change is listed with its ID, changed values and revert state

#### Scenario: A role without the grid permission
- **WHEN** an Admin user whose role lacks the MCP changes permission opens the grid's URL
- **THEN** access is denied

#### Scenario: A reverted change
- **WHEN** a change was reverted
- **THEN** its row says that it was reverted and by which change ID, and the revert's row names the change it reverted
- **AND** a pending revert that was never applied does not mark the change as reverted

### Requirement: The pending-change lifetime is an Admin setting
The lifetime of a pending change SHALL be a store-wide setting in the MCP Server configuration, in whole minutes from 1 to 60, 15 by default. A value outside that range SHALL count as the nearest limit. A preview SHALL fix its expiry time when it is saved, so a later change of the setting SHALL not move the expiry of pending changes.

#### Scenario: Default lifetime
- **WHEN** the setting was never changed and staff preview a change
- **THEN** its expiry time is 15 minutes after the preview

#### Scenario: Changed lifetime
- **WHEN** an admin sets the lifetime to 5 minutes and staff then preview a change
- **THEN** its expiry time is 5 minutes after the preview, and an apply after that is refused

#### Scenario: Setting changed while a change is pending
- **WHEN** an admin changes the lifetime while a change is pending
- **THEN** that pending change keeps the expiry time it got at its preview
