# Workflows: sign-in, website directory and pages

The workflows of signing in, of the website directory and of the documents members read. How to read one is `README.md`, which also holds the index. The requirements are `../requirements/portal.md`; the sign-in requirements are SEC and API ids, in `../README.md`'s map.

### W-107 Signing in
**Who:** a member or an admin. **Starts when:** they choose Sign in on the public pages, or open the portal or an admin screen while signed out.
1. The frontend shows its own sign-in form and passes what they type to the server, which checks it; the browser stays at the frontend's address throughout (API-13).
2. They sign in with a passkey, which asks no second factor after it (SEC-70), or give their email address and either type their password or ask for a one-time link by email.
3. For a link, they open it within minutes. It lands on a page that says whose sign-in it is, and they press the button there; the browser that opened the link is the one signed in.
4. After a password or a link, an admin gives their second factor, and so does a member who has turned one on (W-109).
5. The frontend exchanges the server's one-time code for the person's token, and they land signed in where they were going. Any other registered client makes the round trip of OAuth 2 through the server's own sign-in pages instead (API-13).
6. The person is told when the sign-in is from a device not seen before.
7. The browser stays signed in while it is used. An admin's powers lapse sooner and return with the second factor (W-62).
8. In the portal the person sees where they are signed in and can end any one or all of them (POR-16). Signing out on a phone discards that phone's badge key (W-25).

A person with no sign-in yet sets one up from a link sent to them: on joining (W-2), on being added to a Family plan (W-4), after the move from Wild Apricot (W-72), or from the command line tool (W-113). A person an admin gave a temporary password signs in with it once and sets a new one (W-145). A page that asks for a new password says the least length and suggests a longer one (SEC-20).

**Ends with:** a sign-in session in that browser, with what the person's own roles allow.
**Goes wrong:** the address is not on file, or the password is wrong (the answer is the same, takes the same time, and never says which part was wrong); wrong guesses are repeated (after the first few for one address from one place, the next answer from that place is refused unchecked and says how long to wait; someone who guesses from elsewhere does not make the person wait; a browser that has signed in before as that person is not held to it, a sign-in by an emailed link never is, and nobody is locked out); an address is guessed at from many places (past a day's ceiling for the address, a password is checked only in a browser that has signed in before as that person, and an emailed link still signs them in); the password is right but shorter than the least length that applies to the person now (they come in by an emailed link and choose a longer one); wrong second-factor codes are repeated (after the first few, the next answer waits, and a browser where the second factor was already given is not held to it); the link has run out or was already used (they ask for another); they ask for a second link while the first still works (a second one is sent and the first goes on working); the button on the link's page is pressed twice (it counts as one press); the button is pressed on a page whose link is no longer the one open in that browser (nothing changes, and the page names the link now open, SEC-20); someone else keeps asking for links to the person's address (a link that has not expired still works, and a browser that has signed in before as that person is not held to the limit); the password is forgotten (a reset link, which works once and for minutes, leads to the page that sets a new one; the new password ends every other sign-in session, and the person is told); the browser is already signed in (it is not asked again); the person's only passkeys were made at another address (the step says so, and offers a recovery code); a passkey that signs nobody in (the answer is the one a wrong password gets; they sign in another way, and a passkey they add then signs them in); wrong passkey answers are repeated (they are counted by the place they come from alone; passwords and emailed links are not slowed by it); the frontend's own key may not sign people in (a plain page says so and names the admin's step that mends it, W-113).
**Needs:** API-13 to API-17, SEC-2, SEC-16, SEC-20, SEC-21, SEC-63, SEC-69, SEC-70, NTF-7, POR-16, ACC-28, MSG-2.

### W-108 An action that asks for a reauthentication
**Who:** a member or an admin, signed in. **Starts when:** they start one of the actions that ask a reauthentication, a person proving again who they are; the tables in SEC-59 are the list.
1. The person starts the action: a member replaces their saved card, or an admin makes a refund.
2. Where a reauthentication they gave a little while ago still stands, in the browser and the sign-in session it was given in, the action is done at once.
3. Otherwise a dialog opens over the page they are on and says in the server's own words what is about to be done (SEC-59).
4. They prove again who they are, once, in the dialog: an admin gives their second factor; a member gives theirs where they have one, otherwise their password, or asks for a new emailed link and opens it in the same browser.
5. On a right answer the action is done at once. The reauthentication then stands and covers every other action that asks for one.
6. The actions that change how the person signs in ask each time, in the page's own form, a change of password or of sign-in address with the password in use beside it; a reauthentication given for one of them counts for that action alone.
7. The reauthentication, and what it was for, are recorded. For the few actions of highest impact, the board's role is told afterwards.

A client that is not the reference frontend sends the person to the server's reauthentication page and brings them back.

**Ends with:** the action done by a person who was there to prove it, and a record that says so.
**Goes wrong:** the person cannot reauthenticate (nothing is done; a wrong answer brings the dialog back, and what they filled in is kept meanwhile); the reauthentication was given in another browser or another sign-in session (it does not stand here); the browser is no longer signed in to the sign-in session that asked (the frontend shows the sign-in form, and offers the form again after the sign-in); the action is tried from a link in a message (refused: a link cannot reauthenticate; a personal token or a key stands for one, W-111); an admin has lost their second factor (W-109).
**Needs:** SEC-59, SEC-2, API-10, API-13, API-15, API-24, AUD-3, NTF-5.

### W-109 Setting up, losing and resetting a second factor
**Who:** an admin or a member; a system admin for a reset. **Starts when:** a person is given a role (W-65), a member chooses to turn a second factor on, or a person has lost theirs.
1. A person given a role is told so. At their next sign-in they are led to the page that sets a second factor up before they are sent on, and the permissions they hold through a role or a certification do not start until they have one (SEC-2). A member who wants one turns it on from the portal.
2. On How you sign in (POR-16) they press the button for the type, a code from an authenticator app or a passkey or security key, and reauthenticate in the page's own form, asked each time (W-108). A code sent by email or by text does not count as a second factor.
3. They are shown recovery codes, once.
4. From then on they sign in with it (W-107), and are told that it was set up.
5. A person who has lost theirs asks a system admin, who opens the person and resets it, with a reauthentication of their own. The reset takes effect at once.
6. The person is told on every channel they have, and every system admin is told. Every other sign-in session of the person ends; their personal tokens keep what the person may do without an admin's powers, and have those again once a new factor is set up. Where the factor was lost to someone else, the person revokes their tokens, or an admin who holds the permission revokes them and ends the person's sign-in sessions from the person's page (W-115).
7. The person signs in and sets up a new one.

A member who no longer wants theirs turns it off from the same page, with a reauthentication asked each time, and making new recovery codes asks the same way.

**Ends with:** a second factor that only its holder has, and a record of each time one was set up, removed or reset.
**Goes wrong:** the person who lost theirs is a system admin (another system admin resets it; where no system admin can sign in, the command line tool on the server does, W-113); the person has no second factor set up (the reset is refused, and nobody is signed out or told); the person did not ask for the reset (the notices on every channel are how they hear of it, and every system admin hears too).
**Needs:** SEC-2, SEC-61, SEC-59, SEC-21, API-13, POR-16, NTF-9, MSG-2, AUD-3, OPS-31.

### W-145 An admin gives a person a temporary password
**Who:** an admin who holds the permission, and the person. **Starts when:** a person cannot sign in and cannot use an emailed link: their email does not reach them, or email is not set up yet.
1. The admin opens the person's page, chooses Set temporary password, and confirms it is them.
2. The server makes the password and the page shows it once, with when it ends. The admin gives it to the person, in person or by phone. Nothing shows it again.
3. Every sign-in session of the person ends, and the password they had no longer works. They are told on every channel they have.
4. The person signs in with their address and the temporary password and is led straight to the page that sets a new password, after their second factor where they have one.
5. They choose a new password and are signed in. The temporary one has ended.

**Ends with:** the person signed in with a password only they know, and a record of who set the temporary one.
**Goes wrong:** the person does not sign in within the time it lasts (it is refused as a wrong password, and the admin sets another); the person leaves the page that sets a new password (they sign in with the temporary one again while it lasts); the person has no sign-in address (refused; the admin gives them one first, W-110); the person holds a role and the admin is not a system admin (refused; a system admin sets it); the person is a system admin (refused: their way back in is the command line tool, W-113); the person did not ask for it (the notice is how they hear of it).
**Needs:** SEC-69, SEC-20, SEC-21, SEC-59, ADM-2, PRM-3, PRM-14, AUD-3, AUD-9, NTF-9.

### W-110 Changing a sign-in address
**Who:** a member; or an admin who holds the permission, for a person standing in front of them. **Starts when:** a person's email address changes, or the address on file is dead or is shared with someone else.
1. By the member: signed in, from Edit beside their email on their profile (POR-9) or from Sign-in and security, on the page Change your email, they enter the new address, with the password in use where they have one, reauthenticate in the same form, asked each time (W-108, SEC-59), and press Change email.
2. At the door, for a person who cannot do that: the admin presses Change email on the person's page (ADM-2), checks a photo ID against the person in front of them, records the type of ID seen, and enters the new address with a reauthentication of their own (MEM-21, PRM-3).
3. Either way a message goes to the new address, and nothing changes until the change is confirmed from there, by a page that reads the same whether or not someone else has the new address (SEC-16).
4. The new address then replaces the old, and the person's messages move with it where they went to the old address; a separate address for messages stays (MEM-21). A notice goes to the old address, the person is told on every channel they have (NTF-9), every other sign-in session of the person ends, and every link sent to them before stops working (SEC-21).
5. Where the member made the change, a message to the old address carries a link that undoes it, for a set time: a press there puts the old address back with the messages on it, removes any separate address for messages, and ends every sign-in session of the person (MEM-21). Meanwhile the page of step 1 says the change can still be undone and when the email can be changed again.

This is also how a person brought over whose address is dead or shared is given a sign-in (W-72).

**Ends with:** one email address for one person, which they sign in with and are written to unless they keep a separate address for messages, and a record of who changed it and, at the door, of the ID that was seen.
**Goes wrong:** the new address is already another record's sign-in address (refused, in a way that does not tell who else is on file); the person holds an admin permission (the change at the door belongs to a system admin); it is tried from a link, or with a token or key (it cannot be done there, PRM-14); the member did not make the change (the undo in the notice to the old address, which still works after whoever moved the address has changed the password); the address is to be changed again while the undo's time runs (the member's own change is refused, with words that say when it can be made; an admin can still change it at the door); the undo was used (the password that stood at the undo no longer signs anyone in, and a second factor added since the change is removed, until a reset link to the restored address sets a new password).
**Needs:** MEM-20, MEM-21, MIG-4, SEC-16, SEC-21, SEC-59, API-13, POR-9, POR-16, NTF-9, AUD-3, PRM-3, ADM-2.

### W-111 A member makes a personal token for a script
**Who:** a member who writes their own scripts. **Starts when:** they want a script to act for them.
1. Signed in, on Sign-in and security (POR-16), they give the token a name, choose what it can do, everything they can do or only what they choose, area by area, with or without their admin work, offered only what they can do themselves, and reauthenticate (W-108).
2. The token is shown once, with the date it ends. They keep it wherever their script runs.
3. The script calls the published API with it. It does what was chosen and nothing else, never more than the member can do at that call, which can be everything the member may do, their admin work included while they have a second factor set up (API-18). The token stands for a reauthentication and for that second factor.
4. Everything it does is recorded as done with that token, and it is rate-limited as a source of its own.
5. The token is listed with the member's sign-in sessions, and a system admin sees it among every personal token. It lasts until its end date or until it is revoked, by the member at any time or by an admin who holds the permission (W-115). A change of password, signing out everywhere, a reset of the second factor, a change of sign-in address and ending the person's sign-in sessions do not end it. What it can do is never changed: a script that needs more has a new token.

**Ends with:** a script that acts for its author and holds what its author chose for it.
**Goes wrong:** the member cannot reauthenticate (no token is made); the member chooses what they cannot do themselves (the option is disabled, and the server refuses it); the script tries to change the member's password, sign-in address or second factor, or to make a token or a key (refused: no token does that, PRM-14); it tries something the member may not do (refused, as the member would be), or that was not chosen (refused, with words that name what the token was not given); it uses a role's power after the member's role ended or their second factor was reset (refused); the member is suspended (the token does not work meanwhile); the token leaks (the member revokes it, and an admin reads in the audit trail what it did, W-115); the token has reached its end date (the member makes a new one); a system admin signed everyone out after a breach, or the server's signing keys were replaced (every personal token stops, and the member makes a new one).
**Needs:** API-9, API-15, API-18, API-24, APP-6, POR-16, PRM-14, SEC-7, SEC-21, SEC-29, SEC-59, AUD-1.

### W-79 Signing in to a connected service through the member system (*Future*)
**Who:** a member. **Starts when:** they open the wiki, the online learning site, a Google account the hackerspace gave them or another connected service, and choose to sign in.
1. The connected service sends them to the member system. If they are already signed in there, they are not asked again.
2. The first time, they see what it will learn about them and agree.
3. They land back in it, signed in. It knows they are a member in good standing, and their roles or certifications if it was granted those.
4. When their membership lapses, it learns so the next time it checks, and members-only parts close to them.

**Goes wrong:** the member system is down (nobody can newly sign in to any connected service; people already signed in stay so).
**Needs:** SSO-1, SSO-3, SSO-4, SSO-5, SSO-7.

### W-80 Registering a connected service (*Future*)
1. A system admin registers the connected service: its name, the exact addresses it may return people to, and what it may learn.
2. The secret is shown once and entered in the connected service's own settings, along with the member system's discovery address.
3. A test sign-in confirms it.

**Needs:** SSO-2, SSO-6, SEC-34. **Open:** question 44.

### W-81 The website directory: being listed, and finding someone
1. A member turns on their own setting, Include in website directory. Their name always shows: choosing to be listed is choosing to show the name. Their entry shows their photo, their pronouns and the classes they have completed, and no email address.
2. Another member, signed in and in good standing, searches by name, skill or certification and finds them. A search matches only what an entry shows.
3. The entry shows only while they are in good standing or in grace. When the membership ends, the listing disappears.

The steps are the website directory as the server holds it. Its pages are out of the reference frontend, and its operations are switched off until its form is decided again, so nothing carries the steps out, and each person's stored choices stay (DIR-1, POR-14, question 101).

**Goes wrong:** the member is under 18, or has no date of birth on record (they are not in the website directory at all, and their own listing says why, DIR-1).
**Needs:** DIR-1 to DIR-4, POR-14. **Open:** questions 37 and 101.

### W-82 Publishing a members-only document
1. Admins write the document on its page, as rich text or as its Markdown source, attach any files, and choose its audience and whether it is in the menu (CNT-1, CNT-7). Preview draws the text as it will read.
2. It appears in the portal, under Resources, for the people who may see it (POR-15). A signed-out person who follows a link is asked to sign in (POR-18), and a person outside the audience is told why they cannot see it, in words that name the plan, the role or the certification the document is for (CNT-2).
3. Each later change of its title or text is kept as a version, with who made it, and putting, replacing or removing a file makes a version too, which lists the files the document then held (CNT-4). A change of who may read it, or of the menu, writes no version (CNT-7).

**Goes wrong:** a file was attached that should not have been (it is replaced or removed, and a file is served only for the document as it stands, CNT-3, CNT-4); a member's script asks for a document with a personal token (it reads what its person reads, and a document for everyone needs no token).
**Needs:** CNT-1 to CNT-4, CNT-7, API-18, POR-15. **Open:** question 45.
