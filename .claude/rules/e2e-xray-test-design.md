---
description: Rules for designing and refactoring Xray test cases (PCP) - one test per behavior, split or parameter, naming, labels
paths:
  - "tests/qa/**"
---

# Xray test design (PCP)

Decisions from the refactoring meeting update this file.

1. **One test per behavior.** Variants of the same flow (page, product, buyer type, payment method) are dataset rows, not separate tests.
2. **Split when the steps or the outcome differ:** Pay Now Enabled vs. Disabled, no saved method vs. saved method, variable product, a buyer type with another outcome (e.g. guest "Vaulting not available"). Pay Now ranks above buyer type.
3. **Reuse before creating.** Turn an existing matching test, preferably one without steps, into the parameterized test. Search the folder for duplicates first.
4. **Naming:** `<Area> - <Flow> - <Context> - <Actor> - <Case>`. `Transaction` marks tests that make a payment. Name the split values in the title.
5. **Parameters:** `${camelCase}`, the same names as the `testParameters` keys in the code (`${page}`, `${paymentMethod}`, `${customerType}`). Dataset values match the code exactly.

Labels and folders:

- Type `Generic`. Exactly one of `Automated_Test` or `Manual_Test`.
- `Deprecated_Test` for tests that no longer apply (legacy settings UI, old SDK only, removed flows). They move to the folder `Deprecated and duplicate tests`.
- A test belongs in the folder of its feature and page.
- Every step has Action, Data and Expected result. No empty steps.
