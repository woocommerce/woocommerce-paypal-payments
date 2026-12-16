---
description: Rules for E2E test code (PCP) - page objects, scenarios, data files, known bug markers, probes
paths:
  - "tests/qa/**"
---

# E2E test code (PCP)

## Page objects

- Locators go in the `// Locators` block as named arrow functions. Reuse pw-utils and base-class locators first. No inline `page.locator(...)` in action methods, scenarios or specs.
- Reusable flows (pay, select a gateway) live in page objects. Gateway locators live in `PayPalUi` and `PayPalUiClassic`.
- Pay and flow methods never call `visit()`. The scenario visits the page first, then calls the method.
- Move an assertion into a page object only if other tests can reuse it. A one-off check stays in the scenario, inside `test.step`.

## Scenarios and specs

- Import only from shared `utils/`, `resources/` and fixtures. Never import from another scenario or spec.
- One main function per scenario file, with one short sub-function per page or flow. Do not leave helpers in a scenario that does not use them.

## Data files

- One array per spec block, grouped by shop setup, so the spec only loops. Rows are plain object literals.
- Array names show the setup. When a Pay Now pair exists, name both: `productPayNowOnData` and `productPayNowOffData`.

## Known product bugs

- With a bug key: `test.fail( condition, '<KEY>: reason' )`.
- No ticket yet, and the developers agree to skip: `test.fixme( condition, reason )` with a one-line comment.
- Always ask the user before adding a marker.

## Probes

- Temporary `zz-diag-*.spec.ts` files, run with `--trace=off --output=test-results/<name>` (antivirus blocks trace files in temp folders).
- Never commit them. The user deletes them.
