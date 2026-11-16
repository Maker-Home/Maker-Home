# Proof of concepts: test these first

**Everything in this folder is a test, not part of the member system.**

Each folder holds one small throwaway script that answers a question the design depends on, before anything is built on the answer. They are the first things to run. Each one reads only, takes its key from an environment variable, and prints counts and field names, never a person's data.

| Folder | The question it answers | Where the answer goes |
|---|---|---|
| `savedCardProof/` | Withdrawn (`docs/design.md` D276). It asked whether the member system could use the cards that members saved through Wild Apricot. AffiniPay cannot charge them without Wild Apricot, so no card is taken over and the test is not run. Its folder is to be deleted | `docs/design.md` MIG-10 |
| `wildApricotInventory/` | What is really in the Wild Apricot account, which field ties a member to their PayPal subscription, and is sales tax charged there today? | `docs/design.md` sections 16.2 to 16.4 |

How to run each one is in its own `README.md`.

Rules for this folder:

- A script here is labeled as a test in its name and in its first lines.
- Nothing here is a starting point for the member system's code.
- When a result has been written into the design, the script that produced it is deleted.
- A new test here needs a decision of its own (`docs/design.md` section 19).
