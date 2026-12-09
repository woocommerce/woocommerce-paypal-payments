---
description: Guardrails for the QA team when working on Xray and E2E tests
paths:
  - "tests/qa/**"
---

# QA guardrails

To load these rules in every session, put `@.claude/rules/e2e-qa-team.md` in `CLAUDE.local.md` in the repository root.

- Run `/e2e-sync-repo` at the start of QA work.
- Git: never commit, push, rebase, delete branches or discard uncommitted changes. The user does git writes. After changes, report the branch and the uncommitted files.
- Jira, Xray, GitHub, Slack and Confluence are read-only unless the user asks for a specific change in this task. Before a change, list each change and wait for the user's go.
- Never change developer-owned files (plugin code, build config, CI workflows) or npm packages without permission.
- Never print or paste `.env` values, API keys or tokens. Use only sandbox payment accounts.
- Never make a failing test pass by weakening it (assertions, retries, timeouts, skip). Run only the affected tests.
- Bug reports: **Summary**, **Steps to reproduce** (numbered), **Actual result**, **Expected result**, then extra details.
- Plain, simple English. No emojis, no long dashes. PR titles start with `[QA] `.
- Change shared `e2e-` files only through a QA pull request.
