# Xray refactoring: setup and APM pilot

For the QA analyst and her Claude Code agent. Branch: `dev/qa/xray-refactoring`. Ask the agent to read this file first.

## 1. Setup

1. Install VS Code with the Claude Code extension, Git and Node.js 20 or newer.
2. In claude.ai > Settings > Connectors, connect Atlassian and Claude artifacts. In Claude Code, check them with `/mcp`.
3. Clone the repository and switch to the branch:
   ```bash
   git clone https://github.com/woocommerce/woocommerce-paypal-payments.git
   cd woocommerce-paypal-payments
   git switch dev/qa/xray-refactoring
   ```
4. Put the `.env` file you got from the QA engineer into the repository root. Never commit it or paste its values into a chat.
5. Create `CLAUDE.local.md` in the repository root with this line. It turns on the QA guardrails. Git ignores the file.
   ```
   @.claude/rules/e2e-qa-team.md
   ```
6. Open the folder in VS Code, start Claude Code and check:
   - `/memory` lists `e2e-qa-team.md`.
   - `/e2e` lists `e2e-sync-repo` and `e2e-xray`.
   - Ask "Run the Xray helper with --check". Expected: `auth ok`.
7. At the start of every session, run `/e2e-sync-repo`.

## 2. Meeting page

Open [PCP Xray refactoring analysis](https://claude.ai/artifact/Wnryu5dZNqDjzqtCGsfqdv). Read "Summary" and "Decisions for the meeting", save an answer for each decision and add comments. Then open "Mapping per Xray folder" > "Transaction" to see the APM groups.

## 3. APM pilot (read-only)

Folders: `/Transaction/Checkout/Alternative Payment Methods` (12 tests), `/Transaction/Classic checkout/Alternative Payment Methods` (12), `/Transaction/Pay by link/Alternative Payment Methods` (11). All are manual. Only 9 Checkout tests have real steps.

1. Ask the agent: "Use the e2e-xray-reader agent to list all live tests in the three APM folders with key, summary, labels, status and steps."
2. Ask the agent to apply `.claude/rules/e2e-xray-test-design.md` (also for the parameter keys and values) and propose:
   - which tests become one parameterized test and which split, with the reason
   - per group: the test to keep, the new title, the parameters and the dataset rows
   - duplicates, tests in the wrong folder and deprecation candidates
   - existing datasets that break the parameter rules (e.g. PCP-4614 with lowercase values)
3. Share the proposal with the QA engineer, or post it as a comment on the meeting page.

Nothing changes in Xray in this phase. Changes start only after the meeting and the QA engineer's go for each change.

## 4. Next: all Transaction tests (read-only, after the APM pilot)

Run this when the QA engineer has checked the APM proposal.

1. With the `e2e-xray-reader` agent, list all live tests in `/Transaction/**`: key, summary, folder, labels, status, steps with text, dataset columns and values.
2. Group the tests whose steps are the same on different pages.
3. For each group, propose:
   - the test to keep: an automated test first, then the one with the best steps
   - the new summary without the page
   - the parameters and dataset rows, as the design rule says
   - the tests that become dataset rows (handle them as meeting decision 1 says)
   - the folder (meeting decision 6 is still open: name the options)
4. For each split, give the reason: the steps differ, or the outcome differs.
5. For keys that are in the code (`tests/qa`), list the data and spec files a change would affect.
6. List the existing datasets that break the parameter rules.
7. Report one Markdown table per folder, then the open questions.

Everything is a draft. Nothing changes in Xray or Jira.
