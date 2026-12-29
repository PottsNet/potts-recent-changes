# Potts Recent Changes

A private dashboard block for webtrees 2.2.x that gives managers and administrators easier access to record changes made by users.

## Features

- Shows the user, record, date, status and a plain-English summary of each change.
- Defaults to changes made by other users, while allowing the manager's own changes to be included.
- Includes accepted and pending changes by default, with rejected changes available as an option.
- Provides quick search and status filtering within the block.
- Links directly to the affected record, the full webtrees Changes log and Pending changes.
- Hidden from visitors, members, editors and moderators who are not tree managers.
- Responsive card-style layout on small screens.

## Installation

1. Extract the `potts_recent_changes` folder into your webtrees `modules_v4` folder.
2. Open **Control panel → Modules → All modules**.
3. Enable **Potts Recent Changes**.
4. Open your tree home page and select **Change the blocks on this page**.
5. Add **Potts Recent Changes** to the main or side column.
6. Use the block settings to select the date range, row limit, statuses and whether your own changes are included.

## Compatibility

Supports webtrees 2.2.x and PHP 8.3 or later. Automated real-webtrees browser tests cover webtrees 2.2.7 and 2.2.8 on SQLite, and webtrees 2.2.8 on MariaDB 10.11. The tests exercise manager-only access, tree isolation, historical snapshot titles, current-record links, filtering and settings.

## Privacy

The block queries the same change history used by the webtrees Changes log. It renders no content unless the signed-in user is a manager of the selected family tree.

## Version

0.1.2 — historical-record cache fix, module-manager metadata and role verification.

## Licence

GPL-3.0-or-later.
