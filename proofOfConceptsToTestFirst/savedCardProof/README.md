# TEST ONLY: saved-card proof of concept

**This directory is a test. It is not part of the member system, nothing depends on it, and it is deleted once its result is written into `docs/design.md` section 16.1.**

It exists to replace "the saved cards should still work" with a known answer, before anything is built on that assumption (`docs/design.md` MIG-10, `docs/workflows.md` W-77).

## The four steps

| Step | What it does | Moves money | Written |
|---|---|---|---|
| 1 | Lists what is saved on the payment account and summarizes it as counts | No. Reads only | Yes: `testStepOneReadOnly.php` |
| 2 | Checks that the cards Wild Apricot saved are among them: the count against the members on automatic renewal, and a card you know with `--find-last4` | No. Reads only | Yes: the same script's report |
| 3 | Authorizes a small amount on a volunteer's saved card, without capturing it, and voids it | No | No |
| 4 | Takes one real charge on that volunteer's card and refunds it | Yes, briefly, with consent | No |

Each step is run only after the one before has succeeded. Steps 3 and 4 need two or three volunteers who have agreed. Matching every card to its member is a later job (`docs/design.md` MIG-13), not part of this test.

## Step 1

### What it does
With the payment account's own secret key it asks the payment gateway six read-only questions:

1. Which account does this key belong to?
2. Which saved cards can this key see?
3. Which saved bank accounts?
4. Does the gateway hold recurring charges on a schedule?
5. What was charged in the last 35 days, and were those charges paid with the saved cards from question 2?
6. Does the card vault answer this key?

### What it cannot do
- It sends only GET requests, only to `api.8am.com`, and only to six listed addresses. The one function that talks to the network refuses anything else, and the script contains no code that creates, changes, charges, refunds or deletes.
- It does not contact Wild Apricot.
- It writes no file and stores nothing.
- It never prints the key, a name, a card number, an id or an email address. Its output is counts and patterns and can be shared as it is.

### Before running
- PHP 8.3 or later with the curl extension.
- The payment account's **own live secret key**, from the payment company's own dashboard. Not a key belonging to Wild Apricot, and not a test-mode key: a test-mode key sees only test accounts.
- The number of members on automatic renewal in Wild Apricot today, to compare against.

### Run it
First check the script itself, with no key and no network:

```
php testStepOneReadOnly.php --self-test
```

Then the real run. The key is read from the environment so that it is not typed on the command line. The leading space keeps the line out of most shells' history, and the last line clears the variable:

```
 export GATEWAY_SECRET_KEY='paste the key here'
php testStepOneReadOnly.php
unset GATEWAY_SECRET_KEY
```

Options:
- `--find-last4=1234` also says whether a saved card ending in those four digits is visible. Use your own card: if you are on automatic renewal and your card does not show, that is the answer.
- `--days=65` reads charges further back.

### Reading the result
The report ends with its own guide. In short:

| If | Then |
|---|---|
| Saved cards (section 2) are about equal to the members on automatic renewal | The cards are visible to the hackerspace's own key. Go on to step 2. |
| Far fewer, or none | The cards are saved where this key cannot list them. Section 6 and the payment company's written answer (MIG-11) decide what happens next. |
| Recurring charges (section 4) are about equal to renewing members | The gateway starts each renewal, and each schedule must be canceled as its member is switched (MIG-14). |
| No recurring charges | Wild Apricot starts each renewal, and stopping it there is enough. |
| Most recent charges (section 5) were paid with a saved card from section 2 | Those are the cards in use. |
| Few or none were | Renewals are being charged on something this key did not list. |

### What to send back
The whole output. It answers open question 43 in `docs/design.md` and decides which path in MIG-12 applies.

## Where the addresses and field names come from
The payment company's API reference, listed in `docs/design.md` section 21. Two things in step 1 rest on thinner documentation than the rest and are reported as "unknown" instead of guessed when they fail: the filter that limits the transaction list to charges, and the card vault's address.
