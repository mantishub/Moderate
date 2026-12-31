# MantisHub Moderate Plugin for MantisBT

Victor Boctor @ [MantisHub](https://www.mantishub.com)

## Overview

The Moderate plugin enables moderation of new issues and notes before they become visible to
other users and trigger email notifications. This is useful for:

- Preventing spam submissions
- Moderating user-generated content in community projects

## Features

- **Issue Moderation**: Queue new issues for approval before they are created
- **Note Moderation**: Queue new notes for approval before they are added to issues
- **Auto Approval**: auto-approve when appropriate.
- **Simple Queue Management**: Easy-to-use interface for reviewing and approving/rejecting items
- **Email Suppression**: Email notifications are only sent after items are approved
- **Auto Truncation**: Auto-truncation of entries moderated more than 30 days ago.

## Before You Install

Once the plugin is installed, every issue and note from a user below the Bypass Moderation
Access Level waits in the queue until someone approves it. That includes issues created on
behalf of others, such as issues received by email. Nothing reaches the project, and no
notifications are sent, until each submission is moderated.

Plan who will keep the queue moving before installing it. For busy projects, consider an
automated moderator: an account with the Moderator Access Level that hears about new
submissions through `EVENT_MODERATE_SUBMITTED`, reads the Moderation Guidelines, and approves,
rejects or marks submissions as spam through the REST API. Human moderators can review and
reverse its decisions from the History view.

## Installation

1. Copy the `Moderate` directory to your MantisBT `plugins` directory
2. Log in to MantisBT as an administrator
3. Navigate to **Manage** > **Manage Plugins**
4. Find **Moderate** in the available plugins list and click **Install**
5. After installation, click **Configure** to set up the plugin

## Configuration

The plugin provides the following configuration options accessible via **Manage** > **Manage Plugins** >
**Moderate** > **Configuration**:

### Moderate Bypass Threshold

Users at or above this access level can create issues and notes without moderation. Users below this
threshold will have their submissions queued for approval.

**Default**: DEVELOPER

### Moderate Threshold

Users at or above this access level can manage the moderation queue and approve or reject items.

**Default**: MANAGER

### Notify Reporter on Rejection

When enabled, reporters will receive an email notification when their submission is rejected. The email includes the submission details and information about who rejected it and when.

**Default**: ON

### Notify Reporter When Marked as Spam

When enabled, reporters will receive an email notification when their submission is marked as spam. Note that after this notification is sent, the user's account will be disabled.

**Default**: ON

### Auto-Approve After Approved Entries

Users with at least this many approved issues and notes skip moderation. See
"Proven track record" below.

**Default**: 0 (off)

### Include Moderator Name in Rejection and Spam Emails

When enabled, rejection and spam emails name the moderator who took the action.

**Default**: OFF

### Include Moderator's Reason in Rejection Emails

When enabled, a rejection email includes the reason the moderator gave, if any.

**Default**: OFF

### Moderation Guidelines

What moderators should approve, reject or mark as spam, in Markdown. They're shown above the
Pending and All views, and returned by `GET /guidelines`, so tools that moderate through the
REST API can follow them.

**Default**: empty

## Auto-Approval / Bypass Moderation Rules

The plugin automatically bypasses moderation in the following scenarios, meaning the issue or note is
created immediately without requiring approval:

### 1. User Access Level Bypass

**Rule**: Users with an access level **at or above** the Moderate Bypass Threshold bypass moderation for
all their submissions.

**Configuration**: Set via the "Moderate Bypass Threshold" setting (default: DEVELOPER)

**Example Scenarios**:

- If bypass threshold is DEVELOPER (55), then:
  - ✅ DEVELOPER, MANAGER, and ADMINISTRATOR users bypass moderation
  - ❌ REPORTER and UPDATER users require moderation

- If you want only MANAGER and above to bypass moderation:
  - Set bypass threshold to MANAGER (70)
  - DEVELOPER, UPDATER, and REPORTER users will require moderation

**Use Case**: Trusted contributors and staff members should be able to report issues and add notes
without delays.

### 2. Own Issue Notes Bypass

**Rule**: Users adding notes to **their own issues** (issues they originally reported) automatically
bypass moderation.

**Rationale**: Issue reporters should be able to freely update and add information to their own issues
without waiting for moderation approval. This is essential for effective issue tracking.

**Example Scenarios**:

- User A (REPORTER level) creates an issue → Goes to moderation queue
- After approval, User A adds a note to their issue → **Bypasses moderation** (created immediately)
- User B (REPORTER level) adds a note to User A's issue → Goes to moderation queue

**Exception**: This bypass applies regardless of the user's access level. Even users below the bypass
threshold can add notes to their own issues without moderation.

### 3. Proven track record

A user with at least N approved entries (issues and notes) has future submissions approved
automatically, where N is the "Auto-Approve After Approved Entries" setting. It's off when
N is 0.
## Project-Based Access Control

Moderation access is enforced on a per-project basis:

- **Moderators** can only see and moderate items from projects where they have the "Moderate
  Threshold" access level. This should be higher or equal to access to private issues and notes.
- **All Projects View**: When "All Projects" is selected, moderators see items from all projects they
  have moderation access to
- **Specific Project View**: When a specific project is selected, only items from that project are
  shown (if the moderator has access)
- **Access Denied**: Users without moderation access to any project cannot access the moderation
  queue

## Usage

### For Moderators

1. Navigate to **Manage** > **Moderation Queue**
2. The queue has three views:
   - **Pending**: items awaiting moderation, with their actions.
   - **All**: every item, pending or moderated, with its actions, for example to restore one.
   - **History**: a table of moderated items.

   Items are shown for the selected project, or for every project you moderate when All
   Projects is selected. Pending and All show 20 items per page, and History 50 rows.

#### Moderation Actions

When reviewing items in the moderation queue, moderators have several actions available. Each
action takes an optional reason, of up to 1,000 characters, and is recorded in the item's
action log with who took it and when.

- **Approve**: Creates the issue or note. Email notifications are sent at this point.
  This action is used for legitimate submissions. Pending, rejected and deleted items can be
  approved. Approval is final, because the issue or note now exists; to undo it, edit or delete
  the issue or note.

- **Reject**: Marks a pending item as rejected without creating the issue or note. Use this for
  items that don't meet quality standards, are duplicates, or are off-topic but are not spam.
  If email notifications are enabled, the reporter will receive an email explaining the rejection.

- **Spam**: Marks the item, and the reporter's other items that aren't approved in projects
  the moderator can moderate, as spam and **disables the reporter's account**. This is a powerful
  action intended for clear spam submissions. If email notifications are enabled, a spam
  notification is sent before the account is disabled. The user will no longer be able to sign in
  or submit new issues. Only users with "Manage Users" permission can use this action.

  A protected account is often shared by many people, such as one that files issues received by
  email. For a protected reporter, spam marks only the selected item, sends no notification and
  leaves the account enabled. Other plugins can hook `EVENT_MODERATE_SPAM`, which receives the
  queue item, to react, for example by blocking the sender's email address.

- **Delete**: Marks a pending item as deleted. It stays in the history and can be restored.

- **Restore**: Returns a rejected, deleted or spam item to pending. When restoring an item whose
  reporter is disabled, a moderator with "Manage Users" permission, and an access level at least
  the reporter's, can re-enable the reporter at the same time.

Moderated queue entries, and their action log, are removed 30 days after their last action.

### For Users

Users whose submissions require moderation will submit issues and notes normally through the standard
MantisBT interface. After submission:

- The user will see a confirmation message
- The item will be placed in the moderation queue
- The item will not appear in issue lists or searches
- No email notifications will be sent
- Once approved, the item will appear normally and notifications will be sent

## How It Works

### Technical Details

1. Plugin determines if current user may be subject to moderation and may show messages to indicate
   that their submissions will be moderated.
2. When an issue or note is submitted, the plugin examines if the issue/note should be moderated
   or auto-approved.
3. Issues/notes that need moderation will be intercepted and are added to the moderation queue.
   The issue or note are not going to be created at this time and user will be notified that their submission is pending moderation.
4. The moderator will moderate the submission and decide if it is going to be approved, rejected,
   deleted or considered spam.
5. Approved entries are allowed to create the appropriate entity and trigger the appropriate email
   notifications.
6. Rejected entries may result in an email notification to the user to let them know.

## REST API

The plugin's REST API is under `/api/rest/plugins/Moderate`. Callers must have the
Moderate Threshold access level in at least one project. They see and act on items only
in the projects where they have it.

### List items

```bash
GET /api/rest/plugins/Moderate/items?status=pending&project_id=0&page=1&page_size=50
```

| Parameter | Default | Values |
|---|---|---|
| `status` | `pending` | `pending`, `approved`, `rejected`, `spam`, `deleted`, `moderated` (any but pending), or `all` |
| `project_id` | `0` | A project ID, or `0` for every project the caller moderates |
| `page` | `1` | Page number, from 1 |
| `page_size` | `50` | 1 to 100 |

Pending items come newest submission first, and other items newest moderation first.

```json
{
  "items": [
    {
      "id": 123,
      "type": "note",
      "status": { "name": "pending", "label": "Pending" },
      "project": { "id": 1, "name": "Website" },
      "reporter": { "id": 5, "name": "jdoe" },
      "submitted_at": "2026-12-19T04:47:29+00:00",
      "issue": { "id": 42, "summary": "Login page is blank" },
      "content": { "text": "Same here on Firefox." },
      "actions": [ "approve", "reject", "spam", "delete" ],
      "can_enable_reporter": false
    }
  ],
  "total_count": 1,
  "page": 1,
  "page_size": 50
}
```

- `type` is `issue` or `note`. Only notes have `issue`, the issue the note was added to.
  It includes `summary` when the issue still exists and the caller can view it.
- `content` is the issue or note as submitted, in the same format as the core REST API's
  create issue and create note requests. References submitted by ID, such as the category,
  severity or custom fields, also have their `name`, and enumeration values their `label`.
  Date custom fields are formatted with `short_date_format`. A note's `time_tracking` is left
  out when its duration is zero.
- Users (`reporter`, `moderator` and the log's `actor`) also have `avatar`, unless avatars
  are turned off, and `enabled`, which is false for disabled and deleted accounts.
- Moderated items also have `moderator` and `moderated_at`.
- `actions` lists what the caller can do to the item now, following the rules under
  Moderation Actions above. Approved items have none, and `spam` needs the Manage Users
  access level.
- `can_enable_reporter` is true when the item can be restored, its reporter is disabled, and
  the caller can re-enable them with `"enable_reporter": true`.

### Get one item

```bash
GET /api/rest/plugins/Moderate/items/{id}
```

Returns `{ "item": { ... } }`, with the item in the same format as the list and its action
log, oldest first:

```json
"log": [
  {
    "action": "reject",
    "from_status": "pending",
    "to_status": "rejected",
    "actor": { "id": 7, "name": "moderator" },
    "reason": "Off topic, see the FAQ",
    "created_at": "2026-12-19T05:02:11+00:00"
  }
]
```

### Actions

Each action takes an optional JSON body with a `reason`, and responds with the item and its log.

| Request | Effect | Response also has |
|---|---|---|
| `POST /items/{id}/approve` | Creates the issue or note as its reporter, and sends its notifications | `issue.id`, and `note.id` for notes |
| `POST /items/{id}/reject` | Rejects the item, and emails the reporter when enabled | |
| `POST /items/{id}/spam` | Marks the item as spam, along with the reporter's other items as described under Spam above, and disables the reporter's account unless it's protected | `spam_count` |
| `POST /items/{id}/delete` | Marks the item as deleted | |
| `POST /items/{id}/restore` | Returns the item to pending. With `"enable_reporter": true`, also re-enables the reporter | `reporter_enabled` |

An action the item's status doesn't allow fails with HTTP 400. An item that doesn't exist,
or that the caller can't moderate, returns HTTP 404 (HTTP 400 on MantisBT 2.28).

### Guidelines

```bash
GET /api/rest/plugins/Moderate/guidelines?project_id=0
```

`project_id` defaults to `0`, all projects. A project's guidelines differ only when the
setting is overridden for that project. Asking for a project the caller can't moderate
returns HTTP 403.

```json
{ "guidelines": "Approve bug reports about the product. Mark advertising as spam." }
```

### Statistics

```bash
GET /api/rest/plugins/Moderate/stats?project_id=0
```

```json
{ "pending_count": 5 }
```

## Events

Other plugins can hook these events, for example to notify moderators or tools:

| Event | When | Parameters |
|---|---|---|
| `EVENT_MODERATE_SUBMITTED` | A submission was added to the queue | Queue item ID |
| `EVENT_MODERATE_ACTION` | An action changed an item's status | Queue item ID, action (`approve`, `reject`, `spam`, `delete` or `restore`), reason (may be empty) |
| `EVENT_MODERATE_SPAM` | An item was marked as spam | The queue item |

Marking an item as spam signals `EVENT_MODERATE_ACTION` for each item it marks.

## Limitations

- When an issue or a note requires moderation, attaching files is not allowed.
  If a user submits an issue and it gets approved, they can submit notes with
  attachments as a follow up. Once user meets the proven track record threshold,
  then they can submit issues or notes with attachments.

## Future Enhancements

Potential improvements for future versions:

- Show a hint in the UI for moderators when there are items pending moderation.
- Supports submissions of issues or notes with files for moderation.
- Notification to moderators when there are entries pending moderation with direct link.

## License

This plugin is released under GPL v2 license.
