---
description: Rules for designing and refactoring Xray test cases (PCP) - one test per behavior, split or parameter, naming, labels
paths:
  - "tests/qa/**"
---

# Xray test design (PCP)

Decisions from the refactoring meeting update this file.

1. **One test per behavior.** Variants of the same flow (page, product, buyer type, payment method) are dataset rows, not separate tests. When the steps are the same on several pages, keep one test with `${page}` and remove the page from the summary.
2. **Split when the steps or the outcome differ:** Pay Now Enabled vs. Disabled (Place order step), no saved method vs. saved method, variable product, Pay by link (order created in admin, no address step), express buttons (product, cart, mini cart) vs. the gateway list on checkout, a buyer type with another outcome (e.g. guest "Vaulting not available"). Pay Now ranks above buyer type. Small UI wording differences get one neutral step text, e.g. "Use the shipping address as billing address" for block and classic checkout.
   - Express buttons vs. the gateway list is a split on every page. On block checkout, the PayPal gateway with Place order redirects the whole page to PayPal (no popup); classic checkout PayPal is also the gateway flow. Gateway list tests have no Pay Now variants: the buyer always ends with Place order.
   - When the product type changes the outcome, name it in the step, e.g. "a normal product, not a subscription".
3. **Reuse before creating.** Turn an existing matching test, preferably one without steps, into the parameterized test. Search the folder for duplicates first.
4. **Naming:** `Transaction` marks tests that make a payment. It comes right after the area, or first when there is no area. Tests without a payment have no `Transaction`. Name the split values in the title. Two orders, by test kind:
   - Flow tests (a payment flow with dataset rows): `<Area> - Transaction - <Flow> - <Context> - <Actor> - <Case>`, e.g. PCP-5382 `Vaulting - Transaction - Payment via gateway - USA - Customer - No saved method`.
   - Single-case tests (one case, such as a renewal or an accept step): `<Area> - Transaction - <Case> - <Method> - <Actor>`, e.g. PCP-6843 `Vaulting subscription - Transaction - Accept Manual Renewal - PayPal - Order by customer`.
   - Leave out the parts that do not apply. Say "Payment with saved method", not "Transaction with saved method".

## Parameter keys

- camelCase, starting lowercase. The same key, with the same case, in three places: `${key}` in the step, the dataset column, and `testParameters` in the code. Xray treats `Page` and `page` as different parameters.
- One key has one meaning in all tests. Use only: `page`, `customerType`, `paymentMethod`, `payNow`, `product`, `country`, `postcode`, `currency`. Ask the user before adding a new key.
- The shop (merchant) country is the same for all rows of a test, because one key runs on one shop setup. It goes in the title as Context (e.g. `Transaction - Payment via gateway - USA`), never in a column. Another shop country is another test.
- `country` means the buyer country. It is a column only where the payment method depends on it (APM tests such as PCP-4614 and PCP-3607).

## Parameter values

Values that name something use the name and case the shop or plugin UI shows:

| Key | Values |
|-----|--------|
| `page` | `Product`, `Cart`, `Mini cart`, `Classic cart`, `Checkout`, `Classic checkout` |
| `customerType` | `Guest`, `Customer` |
| `payNow` | `Pay Now Enabled`, `Pay Now Disabled` |
| `product` | `Simple product`, `Variable product` |
| `paymentMethod` | The UI title, e.g. `PayPal`, `Pay Later`, `Bancontact`, `BLIK`, `iDEAL`, `Przelewy24` |

- Known exceptions already in use: `ACDC` (card payments) and `PayPal (express button)`. No new exceptions. `PayPal (express button)` goes away when PCP-7258 and PCP-7274 are split into express and gateway tests.
- Typed-in or selected data uses the exact value: `country` `BE`, `postcode` `1012 AB`, `currency` `EUR`. No lowercase IDs such as `bancontact` or `guest`.
- Do not repeat the key in the value: `Cart`, not `Page: Cart`.
- A column that always follows another (country, postcode and currency follow paymentMethod) is fine. The automated test must then send it too.
- Dataset values match the code exactly.

Labels and folders:

- Type `Generic`. Exactly one of `Automated_Test` or `Manual_Test`.
- A finished automated test (code done, run imported and checked): status Development Done, no assignee, label `Automated_Test` instead of `Manual_Test`, and no `Automation_Pending`.
- A finished manual test (review done): status Development Done, no assignee, label `Manual_Test`. Add `Automation_Pending` when the test should be automated later.
- `Deprecated_Test` for tests that no longer apply (legacy settings UI, old SDK only, removed flows) and for tests that became dataset rows. Add a comment that names the test that replaces it.
- Folder of a deprecated test:
  - Automated in the code, and the autotest is not parameterized yet: it stays in its own folder. It moves to `Deprecated and duplicate tests` when the autotest is parameterized.
  - Manual only (not in the code): it moves to `Deprecated and duplicate tests` right away.
- A test belongs in the folder of its feature and page.
- Every step has Action, Data and Expected result. No empty steps.
- More than one action in a step: one bullet per action, one per line. More than one check in Expected result: one bullet per check (`* The subscription is Active.\n* The payment method is PayPal.`). One action or one check stays plain text.
