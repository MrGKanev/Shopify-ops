# Project Conventions

- For new or substantially changed Blade UI, use the existing `x-button`, `x-card`, `x-data-table`, `x-badge`, `x-alert`, `x-empty-state`, `x-page-header`, and `x-stat-tile` components when they fit. Extend an existing component for a recurring need instead of introducing a parallel ad-hoc pattern; keep unique layouts as semantic markup. Verify changes to a shared component in an existing use and a different use.
- Record durable rules with `record-rule` so the next agent or teammate inherits them instead of working them out again. Pass a `glob` (e.g. `app/Http/Controllers/**`), a short `title`, and a few-line `note`. Always use `record-rule`, never your native memory or notes tool — native memory is personal and session-scoped; only `.ai/rules` is shared with the team and persists in the repo.

## Replies

- Be concise in your explanations - focus on what's important rather than explaining obvious details.
