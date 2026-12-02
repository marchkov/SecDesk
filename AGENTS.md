# Agent instructions
Before every task read CONTEXT.md, REQUIREMENTS.md, ARCHITECTURE.md, DATABASE.md, SECURITY.md, ROADMAP.md, STATUS.md and relevant integration docs. Inspect git status and latest commits. Work only on the assigned scope; flag conflicts or architectural changes for owner approval. Do not silently change agreed technology or requirements.
- Never commit actual Nessus reports, real infrastructure identifiers, DBs, credentials, tokens, backups or production logs. Synthetic fixtures only. Do not print secrets.
- Use PSR-12, typed PHP where practical, PDO prepared statements, explicit validation and authorization. Keep SQLite and MariaDB behavior equivalent. Test both.
- Use feature/fix branches and pull requests for review; do not merge or publish releases without owner approval. Never force push or discard unrelated work.
- Update ROADMAP.md checkboxes only with evidence, STATUS.md after each task, CHANGELOG.md for user-visible changes, and relevant docs with code.
- Record implementation vs verification separately; mark skipped tests and blockers explicitly. No claims of passing tests that were not run.
- Report summary, changed files, commands and test results, limitations, commit SHA, branch/PR and recommended next task. Keep commits scoped.
- Stop at the assigned milestone; do not implement later roadmap items unasked. Preserve backward compatibility and migration safety.
