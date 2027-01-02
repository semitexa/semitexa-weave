# Changelog

Changes to `semitexa/weave` that a consuming application can notice. Sections are
`## <version> — <date>` (newest first); `## Unreleased` collects changes until the
next release tag. This file is machine-read by `update:changelog` and the OS
"What's new" surface — keep entries short and operator-facing.

It begins after 2026.12.16.0831; what earlier releases changed is in their tags and pull requests.

## 2027.01.02.0615 — 2027-01-02

### Added
- `OwnedGraphStoreInterface::withoutShared($sources)`: a copy of the store that does not read the shared rows `claimShared($sources)` would take. What people told an assistant before graphs were per account stays unread by others until somebody claims it. A class of your own that implements the interface needs the method.

### Fixed
- `mergeNodes()` joins two nodes whole or not at all. A failure half way lost a relation of the node that goes, or left both nodes with the relations moved.
- `claimShared()` keeps the properties of a shared node that the account already has one of: those the account's node has not go onto it, where they were lost with the shared row.
