# Cat catcher

Working rules for this repository, for people and AI agents alike.

## Bug fixes

**Never turn an unexplained problem into a code change.** First establish the problem, record the evidence, define the expected behaviour and agree on the fix with the owner. Then write code.

A bug in business logic, data integrity, persistence, sync, payments, location (GPS), security or the app lifecycle must have an entry in `docs/bugs.md` before any fix. A trivial change, such as a typo or a renamed local variable, needs none.

1. **Check the bug log first.** Search `docs/bugs.md` for the bug. If it is there, add this sighting to its entry; if not, write a new one: what was seen, how to reproduce it, what should happen instead, where it is and the date.
2. **Agree on the fix.** Show the owner the entry, propose the fix, and change code only after their yes.
3. **Close the entry.** In the same change as the fix, add to its entry the cause, the fix and its commit, how it was verified and the date fixed. A bug that cannot be reproduced or fixed keeps its entry, with what was tried.
