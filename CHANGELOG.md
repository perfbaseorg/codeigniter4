# Changelog

## Unreleased

### Added

- Buffered sending. Set `sendingMode` (or `perfbase.sendingMode`) to `database` or `file`, and run `php spark perfbase:sync` from cron to send traces in bulk. `sync`, the default, works as before.
- `php spark perfbase:sync [--dry-run]` and `php spark perfbase:clear [--force]`.
- `php spark perfbase:show [--run "..."]` prints what a trace holds without sending it.
- A migration for the `perfbase_traces` table (`database` mode).
