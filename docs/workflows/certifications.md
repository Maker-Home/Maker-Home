# Workflows: certifications

The workflows of certifications. How to read one is `README.md`, which also holds the index. The requirements are `../requirements/certifications.md`.

### W-34 Setting up a certification, its class and what it unlocks
1. Create the certification: name, how long it stays valid, the area it belongs to or none (CERT-1), what permissions it carries, which only a system admin sets (PRM-3, PRM-7, W-132), and its requirements, which start empty (CERT-15).
2. Create the class that grants it, a program of type Class, with its description, picture, the certifications required first, its pricing levels (EVT-43), length, seats, the terms each new session starts with (EVT-7), the certification its teacher must hold (CERT-11), its roster type (EVT-1) and, if wanted, a Slack channel following its completers or the holders of a certification it grants (SLK-12). A class may grant more than one certification.
3. If it expires, add it to what its refresher class refreshes; the certification shows the class that grants it and the one that refreshes it (CERT-1, CERT-7).
4. Attach it to each tool and each area it is for (CERT-2). Who may come into an area follows from that, and nothing more is set for a door. On an area it can also be marked as required, as the building marks the orientation, and it is then granted only to a person who also meets what that area requires (ACC-30).
5. On the class, and on each tool and area, set the line for each age band (AGE-4).

**Needs:** CERT-1, CERT-2, CERT-3, CERT-5, CERT-7, CERT-11, CERT-15, ACC-30, EVT-1, EVT-7, AGE-4, AGE-10, PRM-3, PRM-7, PRM-13, SLK-12.

### W-35 Signing a person off by hand
1. A person allowed to grant the certification opens the member, chooses it, adds a note and confirms (CERT-4).
2. Where the member does not meet every requirement of the certification, what an area that marks it as required requires among them, the grant is refused and the form names each requirement missing and what requires it. A person who holds the permission to grant through a role presses Grant anyway: it is granted, and the grant records what was unmet (CERT-15, ACC-30).
3. The member is told and can use what it unlocks at once, each door and tool still asking what it asks, the agreements its place requires among it.

**Goes wrong:** the certification carries permissions that the person granting does not hold through a role, or they try to grant it to themselves (refused, PRM-7); the person granting holds the permission only through a certification, and the member does not meet a requirement (refused, naming what is missing, and Grant anyway is drawn disabled, CERT-4); another certification is chosen after the warning (a plain grant is sent).
**Needs:** CERT-4, CERT-13, CERT-15, ACC-30, PRM-7. **Open:** question 24.

### W-36 Renewing a certification, before or after it expires
1. When the renewal window opens, the member is told that the certification is due for renewal, with the ways to renew it and the next refresher session, and what stops with it: each permission it carries and each role that needs it (CERT-8). It still counts.
2. If no refresher is scheduled, their need counts on the demand board, and the events role sees it.
3. The member renews: by the refresher, by retaking the class, or by a new grant from someone permitted to give it. Renewing early costs nothing, and a renewal asks none of the certification's requirements (CERT-7, CERT-15).
4. If they do not, it expires by the date. The reader refuses with certificationExpired. Where the class's channel follows the certification's holders, they are also taken out of it (SLK-12). What it carried stops at the next call, and so does a role that needs it (CERT-6, PRM-7). For a set time it can still be renewed in the same way.
5. After that it has lapsed, and has to be earned again from the start.

**Needs:** CERT-6, CERT-7, CERT-8, CERT-13, CERT-15, EVT-20, SLK-12, PRM-7. **Open:** question 24.

### W-37 Earning a certification from an online class (*Next*)
**Who:** a member. **Starts when:** a certification they want is granted by an online class.
1. The member opens the class in the portal. Where they may not take it, the page says what is missing and how to get it, as at a session's registration.
2. They take each lesson in turn. A video lesson is done once the parts they played cover the share that the lesson sets, and a part they skipped is not counted. A package lesson is done when the package reports that they completed it, or passed its quiz.
3. They may stop at any time. When they come back, a video keeps what has played and a package opens where they left it.
4. When every lesson is done, the class is completed. Each certification that it grants is granted, with the online class as its source, to a person who meets that certification's requirements (CERT-14, CERT-15).

**Goes wrong:** the package reports a fail (they take it again from the start); the video's owner removed it or stopped it being embedded (the lesson's page says so, and whoever manages programs replaces the lesson); a lesson was replaced while they were part of the way through it (they start the new one from its beginning); the class is kept at an outside online learning site (the site reports the pass through its plugin, and the certification is granted the same way).

**Needs:** CERT-14, CERT-15, ONL-1 to ONL-6, EVT-12. **Open:** question 24.

### W-128 Orientation by video, with the ID checked in person (*Next*)
**Who:** a new member, and a person who may record ID checks. **Starts when:** the hackerspace gives its orientation as an online class, and a new member has joined.
1. The member takes the orientation's online class in their own time: they watch its video, and pass its quiz where it has one (W-37).
2. The class is completed. The orientation certification asks what the building requires, the ID check among it, and its own requirement (ACC-30, CERT-15). Where the member meets them all, the certification is granted at once. Where they do not, the completion is kept, and the member's portal says what is still ahead: their ID is checked in person, with when and where (CERT-14).
3. The member comes in. A person who may record ID checks checks the document, records its type, takes the private photo, and a holder of the permission to assign a card assigns the access card (W-3, steps 3, 4 and 5).
4. The certification is granted the moment the last of its requirements is met. The building requires it, so its doors now accept the member.

**Ends with:** a member with access who never came to an orientation in person.
**Goes wrong:** the ID was checked first, at a tour or at the desk (completing the class grants the certification at once); the member never comes in (they have no access; on a plan whose first term starts after the class, the "Members without access yet" list shows them once that term starts at the limit, MEM-24); the certification has no requirements (completing the class grants it at once, W-37).

**Needs:** CERT-14, CERT-15, ACC-30, ONL-2, ONL-5, MEM-18, MEM-5, ACC-18.

### W-129 Setting up an online class (*Next*)
**Who:** whoever manages programs. **Starts when:** a class is to be taken online, in place of a session or beside its sessions.
1. They open the class and add a lesson: a video, by its address on YouTube, or a package, by uploading its SCORM file.
2. For a video, the form plays it once in their browser before it saves. A video that cannot be embedded is refused there, and the video's length is kept with the lesson. They set the share of it that must be played, or leave it as it starts.
3. For a package, the server reads the file and says what it found: its version of SCORM and the item that it launches. A file that is no SCORM package, is too large, or launches several items in an order of its own is refused, with the reason.
4. They put the lessons in order. The class's who can come and what completing it grants are its own, set as for any class (W-34).
5. The class's page now shows who has completed it online, with each person's attempts.

**Goes wrong:** a lesson is replaced while people are part of the way through it (each starts the new one from its beginning, and nobody who had completed the class loses that); a video is later removed from YouTube (its lesson's page says so to whoever opens it, until the lesson is replaced).

**Needs:** ONL-1 to ONL-6, EVT-1, CERT-14.

### W-38 Revoking a certification
1. Admins open the member, choose the certification, give the reason and confirm (CERT-9).
2. What it unlocked, and any permissions it carried, are refused from that moment. The member is told. Where the class's channel follows the certification's holders, they are also taken out of it (SLK-12).

**Needs:** CERT-9, CERT-13, SLK-12, PRM-3.

### W-132 Setting up a trained orientation instructor
**Who:** a system admin, a holder of the Membership role, and the person who is to bring new members on. **Starts when:** the hackerspace wants people outside the membership team to onboard new members.
1. A system admin sets the orientation class's roster scope to Members who have not completed the class (EVT-1), lists the private photo, the date of birth and the emergency contact among its editable fields, and attaches to its instructor certification, within its class, the ID check, reading checks, the editing of the class's fields and the grant. They reauthenticate (W-108), and every system admin is told (PRM-3, PRM-5, PRM-7).
2. A holder of the Membership role opens the orientation class and adds the person to its instructors, which grants the certification (CERT-11). Anyone who does not hold the steps through a role is refused, and so is the person adding themselves (PRM-7).
3. The person sets up a second factor before those permissions start (SEC-2).
4. The person onboards the class's students, the members who have not completed it, at a session of the orientation class or with the tool started by itself (W-3).
5. Before the certification expires, the person is told what stops with it (CERT-8), and renews it as any certification is renewed (W-36).
6. If it expires, the steps are refused to them at the next call, in words that say so, and come back when it is renewed (CERT-6). Taking them off the class's instructors ends it at once (CERT-11).

**Ends with:** an instructor who onboards the class's students for as long as the certification counts.
**Goes wrong:** the instructor tries to add another instructor to the class (refused: they hold the steps only through the certification, PRM-7); the global admin permission is to be attached (refused: a certification can expire, PRM-7); a scheduled session's instructor's certification expires (the session keeps them, and its page says they are not certified to teach the class now, CERT-11).

**Needs:** EVT-1, PRM-3, PRM-5, PRM-7, PRM-15, CERT-6, CERT-8, CERT-11, MEM-22, SEC-2, SEC-59.
