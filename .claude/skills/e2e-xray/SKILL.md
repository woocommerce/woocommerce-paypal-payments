---
name: e2e-xray
description: Read Xray Cloud data for the PCP project (tests, steps, folders, datasets, test runs) with the bundled GraphQL helper. Use whenever a QA task needs Xray data that the Atlassian connector does not give.
---

# Xray data

The Atlassian connector gives only Jira fields. For Xray data (steps, folders, datasets, runs) use the helper below. For more than a few tests, dispatch the `e2e-xray-reader` agent with one clear question.

## Helper

- From the repository root: `node .claude/skills/e2e-xray/scripts/xray-graphql.mjs --query '<gql>'`. Also `--query-file q.graphql`, `--check` (login only).
- It reads `XRAY_CLIENT_ID` and `XRAY_CLIENT_SECRET` from `./.env`. Never print these values.
- Limits: 100 tests per page (page with `start`), at most 25 operations per query (batch 8 `getDataset` calls), on HTTP 429 wait until `nextValidRequestDate` and retry.

## Queries

- Tests: `getTests(jql: "project = PCP AND ...", limit: 100, start: 0) { total results { issueId folder { path } jira(fields: ["key","summary","labels","status"]) steps { action data result } } }`. `jira(...)` is a JSON value: no sub-selections.
- Dataset: `getDataset(testIssueId: "<issueId>") { parameters { name } rows { order Values } }` (capital `Values`).

## Xray behavior

- Many tests have one empty step. Count only steps with text.
- A dataset import only adds rows and columns. Deleting needs the Xray UI.
- Parameter names are case-sensitive.
- An automated import replaces the whole test run of a key.

## Changes

Xray and Jira are read-only. Change a test only when the user asks for that change in this task. Otherwise draft it and ask.

When the user asks for a new or reworked manual test:

- Add the steps and the dataset, set status In progress, keep `Manual_Test`, and assign the test to the QA analyst.
- Add a comment that asks for a review and names anything not checked yet. Automate the test only after the review.
- A one-row automated run replaces all iterations of that key. Always run all automated rows of a test together.

When the user asks to close a finished test:

- Automated test (import check passed): replace `Manual_Test` with `Automated_Test`, and remove `Automation_Pending`.
- Manual test (review done): keep `Manual_Test`. Add `Automation_Pending` when the test should be automated later.
- Both: set the Assignee to null and the status to Development Done. The PCP Test workflow has no direct To be Done to Development Done transition: go to In progress first (transition id 11), then Development Done.
