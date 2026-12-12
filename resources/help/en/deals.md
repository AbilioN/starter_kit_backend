# Deals and pipelines
Where: menu Management > Deals (/deals). Needs deal-read.
- A deal is one opportunity with one contact (for example a wedding on a given date): a title, an optional value and currency, a responsible person, and a stage in a pipeline.
- Board view: one column per stage of the chosen pipeline, with how many deals it holds and the total value of the ones you can read. Drag a card to another column to move it (needs deal-update). Moving to a "lost" stage asks for the reason. Each card shows how many days it has been in its stage. A column shows the 50 deals that arrived in it most recently; the list view shows them all.
- List view: every deal, across pipelines, with filters for pipeline, responsible person and outcome (open, won, lost). The column headers sort it.
- New deal: "New deal" here, or from a contact's page. Choose the contact (type two letters of the name), a title, and optionally a pipeline, a stage (by default the first stage), a value and who is responsible. Needs deal-create.
- A deal's page shows its stages as buttons (click one to move it), its details, its stage history, its activity timeline and its "Proposals" card: the deal's proposals (number, version, state, total, valid until) and "New proposal" (see the proposals topic).
- Without deal-read-all you see your own deals in full; colleagues' deals keep their place on the board as "Private" cards, with no title or value, and cannot be moved by you.
- Delete needs deal-delete.

# Pipelines
Where: menu Settings > Pipelines (/settings/pipelines). Needs deal-read to see it; changes need pipeline-manage.
- A pipeline is the list of stages a deal goes through. An organisation can run several side by side (for example weddings, corporate events, concerts). One is the default: the board opens on it.
- Every new organisation starts with one pipeline, "Sales": New, Contacted, Proposal, Won, Lost. Rename them freely.
- "New pipeline" creates one with New, Won and Lost; add the stages in between with "Add stage".
- Each stage has a name, a colour and an outcome: open, won or lost. Moving a deal into a won or lost stage records when it was decided.
- The arrows change the order of the stages. The pencil edits a stage.
- Stages and pipelines are hidden, never deleted, so their history stays. Hiding a stage that still holds deals asks where to move them first. The last stage of a pipeline, the last pipeline and the default pipeline cannot be hidden.
- "Opens the client portal" on a stage: a deal entering it makes its contact a client of the portal, or invites them by e-mail when they have no platform account yet (see the client portal topic). Moving the deal out again never removes access.
- "When a proposal is accepted, move the deal to:" chooses the stage a deal enters when its proposal is accepted. Left empty (Automatic), it is the pipeline's first stage that opens the client portal, else its first won stage, else the deal stays where it is.
- The "Client portal" card of a pipeline sets what clients get for the events of its deals: "Guest list", "Seating", "Menu" and "Payments" switches, and "Menu closes N days before the event". Turning Guest list off also turns Seating off. By default the guest list and seating are on, the menu and payments off, the menu closing 30 days before. An event can differ from its pipeline (see the events topic).
