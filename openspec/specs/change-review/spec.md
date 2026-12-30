# change-review Specification

## Purpose

The shared way MCP tools change store data. The user asks for a change once, sees what will change and approves it once. The store applies exactly that change once, records it for review in the Admin, and can undo it the same way. Modules add their own kinds of change and change tools on top of it.

## Requirements

### Requirement: A change tool saves a pending change and changes nothing
A change tool SHALL be named after the action it performs. When it is called without `approved_change_id`, it SHALL validate the requested change and, when it is valid, save it as a pending change and ask for approval by the connection's approval method. A change that fails validation SHALL return the reasons, no change ID and no page content. The call SHALL change no store data.

#### Scenario: Valid change
- **WHEN** the assistant calls a change tool with a valid change
- **THEN** a pending change is saved, the user is asked to approve it, and no store data has changed

#### Scenario: Invalid change
- **WHEN** the requested change fails validation
- **THEN** the result gives the reasons, and nothing can be approved

### Requirement: The user reviews a preview written by the store
The store SHALL write one preview for the page and the chat. It SHALL show the action as a question, identify the record, show the old and new values and explain other effects and who receives an email in plain words. It SHALL say whether the change can be undone, except on an undo preview.

#### Scenario: A change with other effects
- **WHEN** a change also changes other records and sends an email
- **THEN** the preview names those records and says who receives the email

#### Scenario: A change that cannot be undone
- **WHEN** the original change cannot be reverted
- **THEN** the preview says so before the user approves

#### Scenario: Reviewing an undo
- **WHEN** the user asks to undo a change
- **THEN** the preview says what will be restored and who receives an email, and omits the line about whether it can be undone

### Requirement: The preview stays short and within the user's permissions
A preview SHALL NOT show internal IDs or fields that do not help the decision. More than five other records SHALL be shown as their total number and the first five, and the page SHALL let the user show all of them. Records that the user's role may not see SHALL be given only as a number, in the preview and in the assistant's data.

#### Scenario: Many other records
- **WHEN** a change also changes 149 other orders
- **THEN** the page gives the total and the first five order numbers, and shows all of them on request

#### Scenario: Records the user may not see
- **WHEN** a change also changes orders and the user's role may not view orders
- **THEN** the preview and the data give the count without order numbers, and no refusal reason, undo response or approval result reveals the order numbers

### Requirement: The assistant receives data
The result of a valid preview request SHALL give the assistant its status, the change ID, the expiry time, the action, the target, the permitted old and new values, the addresses that receive an email, whether the change can be undone and a short instruction on what to do next. Records of the same kind SHALL share an entry only when the field, old value and new value match.

#### Scenario: Several orders change to the same email
- **WHEN** a user with order view requests a change that gives 150 orders with the same old email the same new email
- **THEN** the data has one entry with the 150 order numbers and the old and new email

### Requirement: Approval on the page is the default
On a connection that uses the page, a change tool SHALL open the approval page with the preview. Only the page's button SHALL apply or cancel the change. The call behind the button SHALL need the change's approval code, which SHALL be sent only in the page's content, SHALL NOT be stored in readable form and SHALL NOT appear in the request log. After a decision, the page SHALL show the outcome instead of the buttons, also when it is opened again.

#### Scenario: The user approves
- **WHEN** the user presses the button that names the action
- **THEN** the change is applied and the page shows that it was applied

#### Scenario: The user cancels
- **WHEN** the user presses Cancel
- **THEN** nothing changes, the change can no longer be applied, and the page says so

#### Scenario: A call without the code
- **WHEN** the decision tool is called without the change's approval code, or with a wrong one
- **THEN** the call is refused and nothing changes

#### Scenario: The assistant tries to approve
- **WHEN** a change tool is called with `approved_change_id` on a connection that uses the page
- **THEN** the call is refused and nothing changes

#### Scenario: The page is opened again
- **WHEN** the user reopens the chat after the change was applied
- **THEN** the page shows that it was applied and offers no buttons

#### Scenario: The page does not appear
- **WHEN** the client does not show the page
- **THEN** nothing is applied, and the assistant is instructed to tell the user to disconnect and connect the store again, choose **In the chat** under **Confirm changes** on the consent page and request the change again

#### Scenario: The result of a decision does not arrive
- **WHEN** the page receives no usable decision result
- **THEN** it checks the status without resubmitting the decision and shows the confirmed state if available
- **AND** if the status is unavailable too, or the change still waits because the store may not have started on the decision, it shows the supplied error message or "The store did not confirm the change. Check the record before trying again." without buttons or a claim of success

#### Scenario: An apply can be retried
- **WHEN** the store reports a busy record, a validation rejection or a failed apply that rolled back
- **THEN** the page shows the failure and keeps the buttons while the change is pending
- **AND** the page offers no buttons if the change is expired, unknown, forbidden or has been refused as outdated

#### Scenario: The records change before anyone presses Apply
- **WHEN** the records have changed since the preview and the user reopens an otherwise eligible pending change before anyone has tried to apply it
- **THEN** the page still shows the buttons
- **AND** when the user presses Apply, the store refuses the change as outdated and cancels it without modifying the records. The page tells the user that the records changed
- **AND** reopening the page then shows "This change was cancelled. Nothing was changed. If you still want it, ask for it again." without buttons

### Requirement: Approval in the chat is a setting of the connection
Each connection SHALL have an approval method, **On the page** (default) or **In the chat**, chosen by a person at consent or in the New Connection form for a manual connection. The method SHALL survive code exchange and token renewal. The Connections grid SHALL show it read-only. The server SHALL NOT switch methods based on what a client declares or displays.

#### Scenario: Default
- **WHEN** a connection is created and nobody chose a method
- **THEN** it uses the page

#### Scenario: Chat chosen at consent
- **WHEN** the user chooses **In the chat** at consent and the client exchanges the authorization code and later renews its token
- **THEN** both tokens use the chat method and the OAuth scope is unchanged by that choice

#### Scenario: Manual connection
- **WHEN** an admin chooses **In the chat** on the New Connection form
- **THEN** the connection uses that method and the Admin shows it without an edit action

#### Scenario: The client declares no support for pages
- **WHEN** a client that does not declare MCP Apps support calls a change tool on a connection that uses the page
- **THEN** the server does not switch to the chat method, and nothing is applied

### Requirement: In the chat, the same tool applies the approved change
On a connection that uses the chat, a change tool SHALL return the preview as text, the change ID and the instruction to show the text as written and to ask the user. A second call of the same tool with the same arguments and `approved_change_id` SHALL apply the saved change. The results SHALL hold no page content and no approval code.

#### Scenario: The user is asked
- **WHEN** the assistant calls a change tool with a valid change
- **THEN** the result holds the preview text, the change ID and the instruction, and nothing has changed

#### Scenario: The user agrees in the chat
- **WHEN** the assistant calls the same tool with the same arguments and the change ID as `approved_change_id`
- **THEN** the change is applied and the result contains only `status: applied`, `change_id` and `can_undo`

#### Scenario: Other arguments
- **WHEN** the arguments of the second call differ from those of the saved change, or the change was saved by another tool
- **THEN** the call is refused and nothing changes

### Requirement: A change keeps the method it was saved with
A pending change SHALL be approved only through a connection using the method the change was saved with.

#### Scenario: Reconnecting while a change waits
- **WHEN** the same user reconnects the same client with the chat method while a change waits on the page
- **THEN** the earlier change cannot be approved in the chat and the user needs a new request to approve there

### Requirement: Tool definitions match the approval method
On a connection that uses the page, a change tool SHALL name the page, SHALL NOT offer `approved_change_id`, and SHALL be marked read-only, because the assistant's call cannot change store data; the decision tool SHALL be marked for pages only and destructive. On a connection that uses the chat, a change tool SHALL offer `approved_change_id`, SHALL name no page and SHALL be marked destructive, and the decision tool SHALL NOT be offered.

#### Scenario: Connection that uses the page
- **WHEN** a client lists the tools
- **THEN** each change tool is marked read-only and has no `approved_change_id`

#### Scenario: Connection that uses the chat
- **WHEN** a client lists the tools
- **THEN** each change tool is marked destructive and has an optional `approved_change_id`, and there is no decision tool

#### Scenario: Page connection with a tool selection
- **WHEN** the client lists a selection that includes at least one available change tool
- **THEN** the list also includes `change_decide` for pages only, even without selecting it separately; a selection with only read tools omits it

#### Scenario: Approvals in the Admin
- **WHEN** an admin edits a role or opens the consent, New Connection or OAuth client tool selection
- **THEN** the role editor offers **Apply Approved Changes**, the three selections omit that permission and the decision tool, and **Undo a Change** is a separate tool and permission

### Requirement: Changes need a connection with changes allowed
Change tools SHALL be offered and run only on a connection with changes allowed and while MCP write tools are on store-wide. This SHALL hold for both approval methods and for the page's decision.

#### Scenario: Connection without changes allowed
- **WHEN** a connection was approved without "Allow changes through this connection"
- **THEN** no change tool is offered, and a call to one is refused

#### Scenario: Changes turned off while a change waits
- **WHEN** MCP write tools are turned off store-wide after the preview, and the user presses the button
- **THEN** nothing changes and the page does not report that the change was applied

### Requirement: An approval is bound to the user and the connection
A pending change SHALL be applied only for the Admin user who requested it, through the same connection: the same OAuth client, or the same token for a connection created in the Admin. A renewed access token of that connection SHALL still be the same connection, and separate connections of one Admin user to one client SHALL count as one.

#### Scenario: Approval after the client renewed its token
- **WHEN** the client renewed its access token between the request and the approval
- **THEN** the change is applied

#### Scenario: Another Admin user
- **WHEN** another Admin user sends the approval, with the code or the change ID
- **THEN** the call is refused and nothing changes

#### Scenario: Another client of the same user
- **WHEN** the same Admin user sends the approval through a connection of another client
- **THEN** the call is refused and nothing changes

### Requirement: A pending change is applied at most once and only in time
An approval SHALL be refused when the change is unknown, cancelled, already applied, or past its expiry time, judged after the change's locks are taken and its records read, immediately before anything changes. Of two concurrent approvals of one pending change, at most one SHALL apply it.

#### Scenario: Expired change
- **WHEN** the user approves a change after its expiry time
- **THEN** nothing changes, and the user is told that the preview expired and to ask for the change again

#### Scenario: The change expires while the approval waits for a lock
- **WHEN** an approval starts before the expiry time and gets the change's locks, or finishes reading its records, after it
- **THEN** it is refused and nothing changes

#### Scenario: Second approval
- **WHEN** an applied change is approved again
- **THEN** nothing changes again, and the answer says that it was already applied

#### Scenario: Concurrent approvals
- **WHEN** two approvals of the same pending change run at the same time
- **THEN** one applies the change, the other does not, and one change record exists

### Requirement: Records changed since the preview stop the change
Before it applies a change, the store SHALL compare the current state of the records the preview read, including the records its outcome depends on, with their state at the preview, and refuse the change when they differ. It SHALL read that state after taking the change's locks and hold its records against other approvals until it finishes.

#### Scenario: The record changed in between
- **WHEN** a record of the pending change was changed in the Admin after the preview
- **THEN** nothing changes, and the user is told that the records changed and to ask for the change again

#### Scenario: A record the outcome depends on changed
- **WHEN** a record that the outcome depends on, but that the change does not write, changed after the preview
- **THEN** nothing changes, and the user is told the same

#### Scenario: Two pending changes of the same record
- **WHEN** two pending changes of the same record are approved one after the other or at the same time
- **THEN** the first is applied and the second is refused

### Requirement: An approval rechecks permissions
An approval by either method SHALL require, under the user's current role, the permission to apply approved changes, the change tool's MCP permission and the Magento permissions of the kind of change. When the connection has a tool selection, it SHALL include the change tool, and for a revert also the tool that made the original change. A role without the permission to apply approved changes SHALL NOT be offered change tools.

#### Scenario: The role lost a permission after the preview
- **WHEN** the user's role lost the Magento permission the change needs before the approval
- **THEN** nothing changes and the page does not report success; when the decision tool runs, its refusal names the missing permission

#### Scenario: The connection no longer offers the change tool
- **WHEN** the change tool was removed from the connection's tool selection before the approval
- **THEN** the approval is refused and nothing changes

### Requirement: A failed apply changes nothing
When applying a change fails, all its database changes SHALL be rolled back, including those of transactions the change opened inside the first one, and the pending change SHALL stay usable until it expires. A rejection by Magento validation SHALL return each of its reasons; any other failure SHALL return a generic message without technical details.

#### Scenario: Magento rejects the data
- **WHEN** Magento's validation rejects the change
- **THEN** each of Magento's reasons is given, no database change remains, and the same change can be approved again after the cause is fixed

#### Scenario: An unexpected failure
- **WHEN** applying fails for another reason
- **THEN** a generic failure message is given, no database change remains, and the failure is logged

#### Scenario: A failure inside a nested transaction
- **WHEN** applying fails while a transaction opened by the change is still open
- **THEN** no transaction of the change stays open, and the original failure is the one that is reported

#### Scenario: The records are busy
- **WHEN** another process holds a lock the change needs for longer than the wait time
- **THEN** nothing changes, and the user can try again

### Requirement: A saved change is reported as applied
Once a change is committed, the answer SHALL say that it was applied, also when a later cleanup step fails. A cleanup failure SHALL be logged.

#### Scenario: A lock cannot be released
- **WHEN** releasing a lock fails after the change was committed
- **THEN** the answer says that the change was applied, the other locks are released, and the failure is logged

### Requirement: Every applied change is recorded
Each applied change, reverts included, SHALL be recorded with its change ID, the time, the Admin user, the client, the change tool, the approval method, the records, the changed values, their before and after state, and whether it can be reverted. The record SHALL keep the user's and client's names when they are later deleted.

#### Scenario: Applied change
- **WHEN** a change is applied
- **THEN** its record holds the user, client, tool, approval method, records, changed values and their before and after state

### Requirement: Revert restores the before state
`change.revert` SHALL take the ID of an applied change and request restoring its before state, through the same approval as any other change. The revert is a pending change with its own ID; in the chat, `approved_change_id` SHALL take that ID. An applied revert SHALL be recorded linked to the original.

#### Scenario: Undo on the page
- **WHEN** the user asks to undo a change whose records are unchanged since, and approves it on the page
- **THEN** the records have their before state again, and a new change record names the reverted change

#### Scenario: Undo in the chat
- **WHEN** the undo of change 5 was saved as change 6, and the assistant calls `change.revert` with `change_id` 5 and `approved_change_id` 6
- **THEN** the undo is applied

### Requirement: Only a reversible, unchanged change can be reverted
`change.revert` SHALL refuse a change that cannot be reverted, with the reason, a revert, an already reverted change, and a change whose records no longer have their after state. It SHALL need its own MCP permission, the original change's permissions and, in a tool selection, the original change tool.

#### Scenario: Records changed since the change
- **WHEN** a record of the original change was changed after it was applied
- **THEN** the revert is refused with a message that the records changed since

#### Scenario: Irreversible change
- **WHEN** the change was recorded as not reversible
- **THEN** the revert is refused with the reason recorded for that change

#### Scenario: Already reverted
- **WHEN** the change already has an applied revert, even after its records returned to the change's after state
- **THEN** the revert is refused and names the applied revert

#### Scenario: Revert of a revert
- **WHEN** the change is itself a revert
- **THEN** the revert is refused with a message to request the change again instead

#### Scenario: A connection without the original change tool
- **WHEN** the connection's tool selection holds `change.revert` but not the tool that made the original change
- **THEN** the call is refused before any change values are returned

#### Scenario: A role without the original change's permission
- **WHEN** the user's role lacks a permission the original change needed
- **THEN** the call is refused for the missing permission

### Requirement: Change records are readable only in the Admin
The Admin SHALL show applied changes in a read-only **System > MCP > Changes** grid behind its own permission. The grid SHALL show each change's ID, time, Admin user, client, tool, approval method, record, changed values, and whether it is reversible (with the reason when not), was reverted and by which change. No MCP tool SHALL list change records, and pending changes SHALL NOT appear in the grid.

#### Scenario: A role with the grid permission
- **WHEN** an Admin user whose role holds the MCP changes permission opens the grid
- **THEN** each applied change is listed with its ID, approval method, changed values and revert state

#### Scenario: A role without the grid permission
- **WHEN** an Admin user whose role lacks the MCP changes permission opens the grid's URL
- **THEN** access is denied

#### Scenario: A reverted change
- **WHEN** a change was reverted
- **THEN** its row says that it was reverted and by which change ID, and the revert's row names the change it reverted
- **AND** a pending revert that was never applied does not mark the change as reverted

### Requirement: The pending-change lifetime is an Admin setting
The lifetime of a pending change SHALL be a store-wide setting in the MCP Server configuration, in whole minutes from 1 to 60, 15 by default. A value outside that range SHALL count as the nearest limit. A pending change SHALL get its expiry time when it is saved, so a later change of the setting SHALL not move it.

#### Scenario: Default lifetime
- **WHEN** the setting was never changed and a change is requested
- **THEN** its expiry time is 15 minutes later

#### Scenario: Changed lifetime
- **WHEN** an admin sets the lifetime to 5 minutes and a change is then requested
- **THEN** its expiry time is 5 minutes later, and an approval after that is refused

#### Scenario: Setting changed while a change is pending
- **WHEN** an admin changes the lifetime while a change is pending
- **THEN** that pending change keeps its expiry time
