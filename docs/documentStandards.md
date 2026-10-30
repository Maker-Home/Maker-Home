# Tampa Hackerspace member system: document standards

**Status: draft, for review.** How the specification documents are kept, for the people who write and review them. What the system must do is in the documents themselves; this one is only about keeping them. How code is written is `codingStandards.md`.

- **Questions.** Open questions are `docs/design.md` section 20, each marked by kind. Ask only the kind that section says is asked now. What a screen offers, or which choice is the default, is never asked: the back end supports every option as a setting (D76). A question about how the hackerspace wants to run goes to the project lead. A question the principles or the decisions already answer is answered and written down.
- **Decisions.** When a question is answered, add the decision to section 19, mark the question answered with the decision's id, and update every document the answer touches in the same change. A decision that replaces an earlier one says so in both rows.
- **Ids are permanent.** A requirement id, decision, proposal, question number, workflow, migration step or gap number is never renumbered, merged or reused. One that is withdrawn, replaced or moved to Future keeps its id and says so, with the decision.
- **The documents move together.** A changed requirement updates the workflows that name it, its row in the overview's appendix A, and the migration plan step that relies on it. A change a person would notice also updates the overview's sections 1 to 9, which stay short, plain and free of requirement ids.
- **Each kind of information has one home.** Say it there once, and point to it from anywhere else.

  | Information | Home |
  |---|---|
  | What the system must do | `docs/design.md`, in the section for that subject |
  | Facts about how the hackerspace runs today | `docs/design.md` section 2.1 |
  | Decisions and proposals | `docs/design.md` section 19, one line each. Other text cites the number and does not retell it |
  | Open questions | `docs/design.md` section 20 |
  | Where a fact came from, and what is unverified | `docs/design.md` section 21. Elsewhere "to confirm" is enough |
  | Who does what, step by step | `docs/workflows.md`. A workflow cites requirement ids and does not restate them |
  | The order of the move, with owners | `docs/migrationPlan.md`. What must hold during the move is `docs/design.md` section 16 |
  | How code is written, tested and run | `docs/codingStandards.md` |
  | The plan in brief, for people | `docs/overview.md`. It may restate briefly, because summarizing is its job |

- **No special cases for one product** (D38, D41). Before adding an interface or a kind of client for one thing, show why the general one cannot carry it.
- **Facts are checked, not remembered.** How the hackerspace runs today comes from its own site and wiki. How an outside system behaves comes from the vendor's own documentation. Cite the source in section 21 and mark anything unverified "to confirm".
- **Future is not scope** (section 22 and section 5.6). Never build from it or count it in a phase. Do check a design choice against what each future feature needs kept open.
- **Some parts are copied, not designed** (section 17.1). They are supplied when building starts. Copy them as they are, adapt only what PostgreSQL forces, and do not redesign them. How screens look is not carried over.
- **No survey of other products** in the documents.
- **The coding standards say what to do, plainly.** No notes about legacy code, no exceptions for it, no arguments against other conventions.
- **Voice.** Plain, short, declarative sentences in everyday words. Say what a term means the first time a document uses it. A rule is stated once, as it now stands, never as a history of amendments.
