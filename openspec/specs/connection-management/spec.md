# connection-management Specification

## Purpose

Defines who sees and revokes which MCP connections on the Admin's MCP Connections page, and what a revoke reports, so a user who may connect can always end their own connections and nobody is told a connection ended while it still works.

## Requirements

### Requirement: Own connections for users who may connect
The MCP Connections page, its menu entry under System > MCP, its single Revoke action and its mass Revoke action SHALL be available to Admin users whose role has the connect permission ("MCP OAuth — Approve Client Access"). For a user whose role lacks the MCP Connections permission, the page SHALL list only their own connections that are not revoked, and the revoke actions SHALL act only on their own connections.

#### Scenario: User with the connect permission only
- **WHEN** an Admin user whose role has the connect permission but not MCP Connections opens System > MCP > Connections
- **THEN** the grid lists only connections of that user that are not revoked, with their status

#### Scenario: Renewed rows do not pile up
- **WHEN** such a user's client has renewed its connection several times and the user opens the page
- **THEN** the grid lists the connection's current entry and none of the entries the renewals revoked, so each of the user's live connections appears once

#### Scenario: Revoke request for someone else's connection
- **WHEN** such a user sends a single or mass revoke request naming another Admin user's connection
- **THEN** that connection is not revoked; a single revoke shows an error, and a mass revoke does not count it

#### Scenario: Role without the connect permission
- **WHEN** an Admin user whose role has neither the connect permission nor MCP Connections opens the page's URL
- **THEN** Magento shows its access-denied page and the menu does not offer the page

### Requirement: All connections for grid users
Admin users whose role has both the connect permission and the MCP Connections permission SHALL see and revoke every Admin user's connections on the page, revoked ones included, as before. Creating, deleting and editing connections SHALL keep requiring the MCP Connections permission.

#### Scenario: Administrator ends another user's access
- **WHEN** an Admin user with both permissions revokes another Admin user's active connection
- **THEN** the page confirms it, and that connection's next call is refused as unauthorized and its refresh token issues no new tokens

#### Scenario: Own-only user tries to delete
- **WHEN** an Admin user without the MCP Connections permission requests the delete or the new-connection action
- **THEN** Magento refuses the action and nothing changes

#### Scenario: Own-only user's page
- **WHEN** an Admin user without the MCP Connections permission opens the page
- **THEN** the page offers no "New Connection" button and no Delete link on the rows

### Requirement: A revoke confirms only a connection it ended
A revoke SHALL confirm only a connection row that was still active and that this action revoked. A row that was already revoked, because the client renewed the connection after the list was loaded or someone revoked it meanwhile, SHALL NOT be reported as revoked. The single action SHALL show one error that asks the user to reload the list and revoke the connection's current entry. The mass action SHALL leave such rows out of its count and show that request once.

#### Scenario: Client renewed after the list was loaded
- **WHEN** a user loads the page, the client then refreshes its token, and the user clicks Revoke on the row loaded before the refresh
- **THEN** the page shows one error saying the connection was renewed or revoked after the list was loaded and asking to reload and revoke its current entry, and no success message
- **AND** the connection keeps working until the user revokes the current entry, which the page then confirms

#### Scenario: Mass revoke with a renewed row
- **WHEN** a user ticks three rows, one of which was renewed after the list was loaded, and mass-revokes them
- **THEN** the page confirms two revoked connections and shows one notice that some selected connections were renewed or already revoked, asking to reload and revoke their current entries

#### Scenario: Mass revoke of renewed rows only
- **WHEN** every selected row was already revoked
- **THEN** the page says that no connections were revoked and shows the same notice once

#### Scenario: Several connections for one client
- **WHEN** a user has two connections from the same client and revokes one of them
- **THEN** only that connection ends and the other keeps working

### Requirement: A failed revoke is reported
A mass revoke SHALL report the connections it tried to revoke and could not, with one warning giving their number, and SHALL write a log entry for each such connection. Its count SHALL include only the connections it revoked.

#### Scenario: Second of two connections fails
- **WHEN** a user mass-revokes two active connections and revoking the second one fails
- **THEN** the page confirms "Revoked 1 connection(s)." and shows one warning that 1 connection could not be revoked and that the user should try again
- **AND** the module log has an entry naming the connection ID and the error

### Requirement: A filtered "Select All" warns about hidden renewals
For a user without the MCP Connections permission, a mass revoke submitted with "Select All" while grid filters are applied SHALL show one notice that renewed connections may have moved outside the filters. The page hides that user's revoked rows, so a renewed row cannot reach the mass action's renewal notice, and its current entry may not match the filters.

#### Scenario: Filtered "Select All" on the own-only page
- **WHEN** a user without the MCP Connections permission filters the grid (for example to IDs up to 50), uses "Select All" and mass-revokes, and the client renewed row 50 as row 51 after the list was loaded
- **THEN** the page reports the count of the rows it revoked and shows one notice: "Renewed connections may have moved outside your filters. Clear the filters and revoke any current entries you still want to end."
- **AND** the same "Select All" without grid filters, or with rows ticked one by one, shows no such notice
