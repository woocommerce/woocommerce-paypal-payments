---
description: Rules for designing and refactoring Xray test cases (PCP) - one test per behavior, split or parameter, naming, labels
paths:
  - "tests/qa/**"
---

# Xray test design (PCP)

Decisions from the refactoring meeting update this file.

1. **One test per behavior.** Variants of the same flow (page, product, buyer type, payment method) are dataset rows, not separate tests. When the steps are the same on several pages, keep one test with `${page}` and remove the page from the summary.
2. **Split when the steps or the outcome differ:** Pay Now Enabled vs. Disabled (Place order step), no saved method vs. saved method, variable product, Pay by link (order created in admin, no address step), express buttons (product, cart, mini cart) vs. the gateway list on checkout, a buyer type with another outcome (e.g. guest "Vaulting not available"). Pay Now ranks above buyer type. Small UI wording differences get one neutral step text, e.g. "Use the shipping address as billing address" for block and classic checkout.
3. **Reuse before creating.** Turn an existing matching test, preferably one without steps, into the parameterized test. Search the folder for duplicates first.
4. **Naming:** `<Area> - <Flow> - <Context> - <Actor> - <Case>`. `Transaction` marks tests that make a payment. Name the split values in the title.

## Parameter keys

- camelCase, starting lowercase. The same key, with the same case, in three places: `${key}` in the step, the dataset column, and `testParameters` in the code. Xray treats `Page` and `page` as different parameters.
- One key has one meaning in all tests. Use only: `page`, `customerType`, `paymentMethod`, `payNow`, `product`, `country`, `postcode`, `currency`. Ask the user before adding a new key.

## Parameter values

Values that name something use the name and case the shop or plugin UI shows:

| Key | Values |
|-----|--------|
| `page` | `Product`, `Cart`, `Mini cart`, `Classic cart`, `Checkout`, `Classic checkout` |
| `customerType` | `Guest`, `Customer` |
| `payNow` | `Pay Now Enabled`, `Pay Now Disabled` |
| `product` | `Simple product`, `Variable product` |
| `paymentMethod` | The UI title, e.g. `PayPal`, `Pay Later`, `Bancontact`, `BLIK`, `iDEAL`, `Przelewy24` |

- Known exceptions already in use: `ACDC` (card payments) and `PayPal (express button)`. No new exceptions.
- Typed-in or selected data uses the exact value: `country` `BE`, `postcode` `1012 AB`, `currency` `EUR`. No lowercase IDs such as `bancontact` or `guest`.
- Do not repeat the key in the value: `Cart`, not `Page: Cart`.
- A column that always follows another (country, postcode and currency follow paymentMethod) is fine. The automated test must then send it too.
- Dataset values match the code exactly.

Labels and folders:

- Type `Generic`. Exactly one of `Automated_Test` or `Manual_Test`.
- `Deprecated_Test` for tests that no longer apply (legacy settings UI, old SDK only, removed flows). They move to the folder `Deprecated and duplicate tests`.
- A test belongs in the folder of its feature and page.
- Every step has Action, Data and Expected result. No empty steps.
