---
name: e2e-sync-repo
description: Update the local woocommerce-paypal-payments repository before QA work, so the QA rules, skills and tests are current. Use at the start of every QA session and when the user says "sync", "pull" or "update the repo".
---

# Sync the repository

Never stash, reset, restore, clean, merge, rebase or force anything.

1. Run `git status --short --branch`. If there are uncommitted changes, list them and stop.
2. Run `git fetch origin`.
3. If the branch is `dev/qa/xray-refactoring` or `dev/develop`, run `git pull --ff-only`. Until `dev/qa/xray-refactoring` is merged, the QA skills exist only on that branch: never suggest switching away from it.
4. On any other branch, do not pull or switch. Report the branch and stop.
5. If the pull fails, report it and stop.
6. Report the branch, the head commit (`git log -1 --format='%h %ad %s' --date=short`) and the changed `e2e-` files.
