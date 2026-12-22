<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

/**
 * Every word of the organization in the sample set of a development site: its name and details, the areas its sessions are held in,
 * categories, programs and sessions with their text, its plans and prices, its services, its agreements and
 * its pages, and the made-up people. The sample set is styled after the organization itself, by the
 * project lead's decision, and this file is the one place in the repository that holds its words: nothing
 * reads it but the sample fixtures and their tests, and making the samples neutral is a change to this
 * file alone.
 *
 * Amounts are in minor units of the organization's currency. Times of day are where the organization is.
 * A weekday is ISO's, 1 for Monday to 7 for Sunday. A session row's weeks are counted from its anchor, the
 * first such weekday after the day of the first load: a negative count is before it.
 */
final class SampleSetWords
{
    /** The organization's own settings, each set only where no value is stored. */
    public const array ORGANIZATION = [
        'name' => 'Tampa Hackerspace',
        'timeZone' => 'America/New_York',
        'currency' => 'USD',
    ];

    /** The postal address every broadcast by email ends with, as it is written on an envelope. */
    public const string POSTAL_ADDRESS = "4931 W. Nassau St.\nTampa, FL 33607";

    /** The two lines of the public pages, by the names of the settings that hold them, each set only where the server declares it. */
    public const array PUBLIC_LINES = [
        'organizationHeadline' => 'Learn a tool. Build a thing. Meet the people who make.',
        'organizationIntroduction' => 'Open Make Night is every Tuesday evening, and anyone can come.',
    ];

    /** The reasons to join, three lines that a person who is not signed in reads beside the sign-in. */
    public const string REASONS_TO_JOIN = "Members use the wood shop, the laser cutters and the 3D printers whenever the doors are open.\nClasses every week teach a tool, and members pay the member price.\nYou build things next to people who like building things.";

    /** What the organization says of teaching there, in Markdown, which a person who teaches nothing reads on the Teaching page. */
    public const string ABOUT_TEACHING = "## We are always looking for instructors\n\nEvery class here is taught by someone who knows the tool and wants to share it. You don't have to be a member to teach.\n\n## How it works\n\n- Say which class you would like to teach, and the area's steward gets in touch.\n- Once you are certified to teach it, you schedule sessions when you like.\n- You take attendance on your phone, hand it in, and you are paid for the session.\n";

    /** What the organization says of membership, in Markdown, which a visitor reads on the Become a member page. */
    public const string ABOUT_MEMBERSHIP = "## Visit first\n\nCome to an open night, any Tuesday evening, to see the shops and meet members before you join.\n\n## Orientation\n\nCome to one whenever suits you after joining. It covers the rules, how to get in and safety, and your access card is given at the end.\n\n## Families\n\nA family plan covers people who live together. Each person has their own access card, their own orientation and their own safety classes.\n";

    /** The sample site, the one area at the top, which every other sample area is inside. */
    public const string SITE = '4931 W Nassau';

    /** The sample site's address, which every sample area inside it takes: its lines, city, region, postal code and country. */
    public const array SITE_ADDRESS = ['lines' => ['4931 W. Nassau St.'], 'city' => 'Tampa', 'region' => 'FL', 'postalCode' => '33607', 'country' => 'US'];

    /** The sample building inside the site, which the sample areas sessions are held in are inside. */
    public const string BUILDING = 'Main building';

    /**
     * The areas sessions are held in, by the key the session rows name them by: the building itself, the
     * classroom and each shop inside it. Each is found by its name, and one that is not there is made
     * inside the building.
     */
    public const array EVENT_AREAS = [
        'mainBuilding' => self::BUILDING,
        'lounge' => 'Lounge',
        'classroom' => 'Classroom',
        'woodShop' => 'Wood shop',
        'weldingShop' => 'Welding shop',
        'machineShop' => 'Machine shop',
        'laserShop' => 'Laser shop',
        'textiles' => 'Textiles',
    ];

    /**
     * The sample doors that take the access card: each door reader's name, by the name of the sample area
     * it is located at. The building has its main entrance, the wood shop a rear door, and the machine shop
     * a door of its own ({@see DoorSamples}).
     */
    public const array DOORS = [
        self::BUILDING => 'Main entrance',
        self::EVENT_AREAS['woodShop'] => 'Rear door',
        self::EVENT_AREAS['machineShop'] => 'Machine shop door',
    ];

    /**
     * The sample legacy reader (SEC-68): a door's reader in place that cannot speak HTTPS, by the name of the
     * sample area it is located at. It is added and never set up, so it has no key, and plain HTTP stays off
     * ({@see DoorSamples}).
     */
    public const array LEGACY_DOORS = [
        self::EVENT_AREAS['woodShop'] => 'Wood shop side door',
    ];

    /**
     * The certification the machine shop's door requires, granted by hand by a steward or an admin and by
     * no program: its name and its description.
     */
    public const array MACHINE_SHOP_ACCESS = ['Machine shop access', 'Opens the machine shop door. A machine shop steward grants it after a walk through the shop with you.'];

    /** The area inside the site that was retired, which is offered to no new session. */
    public const string RETIRED_AREA = 'Unit 4933';

    /** The categories of session, the types the organization's own site names. */
    public const array CATEGORIES = [
        'signOff' => 'Sign-off',
        'makeAndTake' => 'Make & Take',
        'publicSession' => 'Public event',
        'specialSession' => 'Special event',
    ];

    /**
     * The programs, by key: name, description, member's price, nonmember's price (null for a class for
     * members), materials fee, length in minutes, seats, age lines by the age a band starts at, and
     * whether it is retired after its last session.
     */
    public const array PROGRAMS = [
        'woodshopSafety' => ['Basic Woodshop Safety', "This is the first required class for sign off on the woodshop tools and includes general safety around the shop.\nWear closed shoes, and bring safety glasses if you have them.", 0, 4000, null, 180, 4, [], false],
        'laserOrientation' => ['Laser Cutter Orientation', "Nothing gets you through the week better than high powered lasers!\nThis is the class one must take to get approval to operate the Tampa Hackerspace laser cutter/engraver.", 3500, 6000, null, 150, 8, [], false],
        'jointerPlanerBandsaw' => ['Woodshop Jointer, Planer, and Bandsaw', "This is the sign off class for the jointer, planer, and bandsaw.\nBasic Woodshop Safety is a prerequisite for this program.", 0, null, null, 120, 4, [], false],
        'shapeoko' => ['Shapeoko 4 Sign-off', 'This is the sign-off class for using the Shapeoko 4 CNC router. The class starts in the classroom and moves to the woodshop.', 0, null, null, 120, 6, [], false],
        'fiberLaser' => ['Intro to Fiber Laser', "This is the sign-off class for the fiber laser.\nLearn how to safely use the 60 watt Fiber Laser to engrave almost any metal and plastic.", 0, null, null, 90, 8, [], false],
        'migWelding' => ['Steel MIG Welding Safety and Basic Usage', "This is the sign-off class for the MIG welder.\nThis class covers basic safety and usage of our Everlast welder for MIG-welding steel. The fee covers wire, gas and steel.", 3000, null, null, 180, 3, [], false],
        'machineShopSafety' => ['Machine Shop Safety', 'This required class is your entry point to the machine shop. Its fee also covers the mill and lathe classes after it.', 6000, null, null, 150, 6, [], false],
        'lathe101' => ['Machine Shop Metal Lathe 101', "This hands-on class teaches you how to safely and confidently use the metal lathe, the machine that turns raw stock into precise, concentric parts.\nPrerequisite: completion of Basic Machine Shop Safety is required. No exceptions.", 0, null, null, 240, 3, [], false],
        'metalShopOrientation' => ['Metal Shop Orientation', "This class serves to sign off members on many of the tools that are in the metal shop and not inside the machine shop: the band saws, drill press, grinders and sanders.\nPlease wear closed-toe shoes and tie back long hair.", 0, null, null, 120, 4, [], false],
        'printerOrientation' => ['3D Printer Orientation: Printing at Tampa Hackerspace', "We'll cover the processes needed to operate the 3D printers at Tampa Hackerspace.", 0, null, null, 120, 5, [], false],
        'embroidery' => ['Intro to the Babylock Embroidery Machine', 'Get to know the Baby Lock Endurance (BND9) multi-needle embroidery machine in this beginner-friendly class at Tampa Hackerspace.', 0, null, null, 120, 4, [], false],
        'rugTufting' => ['Intro to Rug Tufting', "This safety sign-off class covers safe operation of the rug tufting machines, oiling and other maintenance, and basic techniques for planning and tufting your first rug.\nThis class has a \$25 fee to cover material costs.", 2500, null, null, 120, 4, [], false],
        'newMemberOrientation' => ['New Member Orientation', 'Everything a new member needs on the first night: the doors, the rules, the shops and who to ask. Your access card is handed over at the end.', 0, null, null, 60, 12, [], false],
        'penTurning' => ["Let's Learn to Turn Pens!", 'Learn how to take a piece of wood or epoxy (a blank), and go through the steps to turn it on the lathe to end with a finished pen. You will be signed off on the mini-lathe.', 4000, 5000, null, 180, 4, [], false],
        'ornament' => ['Turn a Christmas Ornament', "Make a Christmas ornament.\nNo prior experience in turning is required to attend this fun and creative class.", 3000, 3500, null, 120, 5, [], false],
        'seamRipper' => ['Make a Seam Ripper', "Make a personal seam ripper on the lathe! This class is for anyone who loves to sew and would like a seam ripper designed to their own style.\nNo prior turning experience is required.", 4500, 5500, null, 150, 3, [], false],
        'solderGhost' => ['Learn to Solder - Ghost Detector', "Learn to solder while making an EMF meter. Will you find ghosts? Build one and find out!\nNot for under 16, and those of 16 and 17 come with a guardian.", 3000, 4000, null, 180, 9, [0 => 'notAtAll', 16 => 'withGuardian'], false],
        'timer555' => ['Electronics 101: 555 Timers', "This program will introduce participants to using a breadboard to prototype circuits, with resistors, capacitors and RC timing circuits made with a 555 timer. Along the way we will learn to read schematics.\nNo prior experience with electronics is required. All materials are provided.", 2000, 3000, null, 180, 9, [], false],
        'drawstringBag' => ['Make a Drawstring Bag!', "Come sew with us!\nIn this free class you will make a fun drawstring bag embellished with your initials and in doing so you will learn the basics of how to use a sewing machine.", 0, 0, null, 120, 6, [], false],
        'quilting' => ['Quilting 101', "Make a quilted patchwork potholder to learn the basics of quilting: a 6 inch square in the Railfence pattern.\nIdeally you can already sew a straight line on a sewing machine. Otherwise, this is a beginner-friendly class!", 2500, 5000, null, 240, 6, [], true],
        'clayChia' => ['Clay Chia Pet Workshop', "In this beginner-friendly pottery workshop, you'll handbuild your own one-of-a-type clay Chia Pet from scratch. Choose an animal, monster, mythical creature, or completely made-up character.\nNo pottery experience is needed.", 4500, 6500, null, 120, 19, [], true],
        'charcuterie' => ['Live Edge Prep - Make a Charcuterie Board', "Turn a debarked maple live edge board into a serving board you'll be proud to put on the table, using the shop's bandsaw, drill press, routers and random orbital sander.\nPrerequisites: Basic Shop Safety, and Planer, Bandsaw & Jointer. Students without the router sign-off will be trained and signed off on the router during class.", 5000, null, null, 360, 4, [], false],
        'freecadModeling' => ['Intro to 3D Modeling with FreeCAD', 'Dip your toes into FreeCAD, engineering 3D modeling software which is free to use for any purpose and works completely offline. We will simplify the screen to get past the first hurdle and model a part of your own.', 3000, null, null, 150, 6, [], false],
        'multimeter' => ['Multimeter Skills', 'Learn how to check for continuity, AC voltage, and AC current using a digital multimeter. You can bring your own multimeter or use one of ours.', 0, null, null, 60, 5, [], false],
        'firstAid' => ['Hackerspace First Aid', "Be ready to act in an emergency! This hands-on program prepares you to provide critical, life-saving care for injuries or illnesses until professional medical help arrives.\nA 4 to 6 hour online e-learning module must be completed prior to the in-person skills session.", 3000, 20000, null, 360, 9, [], false],
        'modelsAndSlicers' => ['3D Printing: Models and Slicers', "This class is offered online. It is open to everyone.\nMembers should log in for member pricing!", 1000, 1500, null, 120, 20, [], false],
        'introToWelding' => ['Intro to Welding', 'A Wednesday evening in the metal shop, from striking an arc to a finished project of your own.', 16000, 22000, null, 150, 5, [0 => 'notAtAll'], false],
    ];

    /**
     * The programs that offer several pricing levels, by key (EVT-43): each level's name, its line of
     * description, its member's price, its nonmember's price, its materials fee (null for none) and its
     * number (null for none). A program whose levels have numbers limits its seats by them, so its own seats
     * in {@see PROGRAMS} are not sent (EVT-43). A program left out has one level of the prices {@see PROGRAMS}
     * gives.
     */
    public const array PROGRAM_LEVELS = [
        'penTurning' => [
            ['Regular', 'Turn a pen from a wood blank the shop provides.', 4000, 5000, 1000, 2],
            ['VIP', 'A premium kit with a hand-cast resin blank, and a gift box to take it home in.', 4000, 5000, 3500, 2],
        ],
        'solderGhost' => [
            ['Kit A', 'The ghost detector board and its parts.', 3000, 4000, 1500, 4],
            ['Kit B', 'Kit A with a clear case and a battery holder.', 3000, 4000, 2500, 3],
            ['Kit C', 'Two detector kits, one to build in class and one to take home for a friend.', 3000, 4000, 4000, 2],
        ],
    ];

    /**
     * The programs of type event that offer several pricing levels, by the key of the row of {@see SESSIONS}
     * they are made from, as {@see PROGRAM_LEVELS} gives a class's. A row left out has one level of its own
     * member's and nonmember's prices.
     */
    public const array EVENT_LEVELS = [
        'teachToSew' => [
            ['Bring your own machine', 'Sew on the machine you bring.', 0, 0, null, null],
            ['Borrow a machine', 'Sew on one of the shop\'s machines, threaded and ready.', 0, 0, 500, 6],
        ],
    ];

    /**
     * The rows of sessions, by key. Each gives its title, its program (a class's key in {@see PROGRAMS}; left
     * out for a session of a program of type event named by the title, made from the row: its category, who
     * it is for, its prices and seats and its description), how a person comes, its place, its weekday, its
     * start and its length in minutes, how often (a count of weeks, `lastOfMonth`, or null for the weeks
     * listed), whether it is one run of repeats, the weeks of the rows that are not repeated, a note, and the
     * states of single sessions by their week: `canceled` and `moved` with a reason, `moved` with its
     * minutes, `draft`.
     */
    public const array SESSIONS = [
        'openMakeNight' => ['title' => 'Open Make Night', 'category' => 'publicSession', 'registration' => 'none', 'area' => 'mainBuilding', 'weekday' => 2, 'start' => '18:00', 'minutes' => 120, 'every' => 1, 'run' => true,
            'description' => 'This is our weekly open house, open to everyone. We will be giving tours of our space throughout the evening. No registration needed, you can just show up.',
            'states' => [-3 => ['canceled', 'The building is closed tonight for the storm.']]],
        'sewAwesome' => ['title' => 'Sew Awesome!', 'category' => 'publicSession', 'registration' => 'none', 'area' => 'textiles', 'weekday' => 7, 'start' => '17:30', 'minutes' => 180, 'every' => 2, 'run' => true,
            'description' => 'Sewers, costumers, quilters, cosplayers, clothing designers, and textile artists & crafters of all types, come see what Tampa Hackerspace has to offer and meet others who share your interest in making things out of fabric and fiber!'],
        'boardGameNight' => ['title' => 'Board Game Night', 'category' => 'publicSession', 'registration' => 'none', 'area' => 'lounge', 'weekday' => 6, 'start' => '19:00', 'minutes' => 180, 'every' => 'lastOfMonth', 'run' => true,
            'description' => "Bring games, bring food, bring a friend and let's have some fun!"],
        'tableTop' => ['title' => 'Table Top and TCG Maker Meetup', 'category' => 'publicSession', 'registration' => 'here', 'area' => 'classroom', 'weekday' => 5, 'start' => '18:30', 'minutes' => 180, 'every' => 6, 'member' => 0, 'nonmember' => 0, 'seats' => 12,
            'description' => 'This meetup is all about the crafting and making behind your favorite games: painting miniatures, deck boxes, dice trays and towers, dungeon maps and character art. Free admission, and seats are limited.'],
        'teachToSew' => ['title' => 'Teach The World To Sew Day', 'category' => 'publicSession', 'registration' => 'here', 'area' => 'textiles', 'weekday' => 6, 'start' => '10:00', 'minutes' => 360, 'weeks' => [3], 'member' => 0, 'nonmember' => 0,
            'description' => "Never sewn before? That's exactly what this day is for! This year's project is a simple sunglass case, a perfect first project for learning to sew."],
        'entrepreneurMeetup' => ['title' => 'Entrepreneur Meetup', 'category' => 'specialSession', 'audience' => 'members', 'registration' => 'here', 'area' => 'classroom', 'weekday' => 5, 'start' => '10:00', 'minutes' => 60, 'every' => 4, 'member' => 0,
            'description' => 'Come meet other THS members who have started or are considering starting their own business.',
            'states' => [4 => ['canceled', 'Canceled this month: we meet again next month.']]],
        'workday' => ['title' => 'Make THS Better Workday', 'category' => 'specialSession', 'audience' => 'members', 'registration' => 'here', 'area' => 'mainBuilding', 'weekday' => 6, 'start' => '10:00', 'minutes' => 240, 'every' => 4, 'run' => true, 'member' => 0,
            'description' => 'Come help make THS better by helping us fix up and clean the hackerspace.'],
        'memberMeeting' => ['title' => 'Member Meeting', 'category' => 'specialSession', 'audience' => 'members', 'registration' => 'none', 'area' => 'classroom', 'weekday' => 4, 'start' => '19:30', 'minutes' => 90, 'weeks' => [-6, 7],
            'description' => "Member meetings are held quarterly, with the annual meeting in May. Find out what's up at the space, pitch a project, vote on stuff and meet other members. Send agenda items by email no later than the Friday prior to the meeting."],
        'teardownTuesday' => ['title' => 'Teardown Tuesday!', 'category' => 'specialSession', 'audience' => 'members', 'registration' => 'none', 'area' => 'lounge', 'weekday' => 2, 'start' => '18:00', 'minutes' => 120, 'weeks' => [-6],
            'description' => 'Sometimes the best way to figure out how something works is to take it apart! Come help us take apart our stash of old electronics and sort the pieces for recycling.'],
        'movieNight' => ['title' => 'Movie Night', 'category' => 'specialSession', 'audience' => 'members', 'registration' => 'none', 'area' => 'lounge', 'weekday' => 5, 'start' => '19:00', 'minutes' => 180, 'weeks' => [-2],
            'description' => 'A film on the big screen, with popcorn.'],
        'potluck' => ['title' => 'Potluck', 'category' => 'specialSession', 'audience' => 'members', 'registration' => 'none', 'area' => 'lounge', 'weekday' => 7, 'start' => '17:00', 'minutes' => 120, 'weeks' => [1],
            'description' => 'Bring a dish to share and meet the members you have not met yet.'],
        'clayPlay' => ['title' => 'Clay Play Time', 'category' => 'specialSession', 'audience' => 'members', 'registration' => 'none', 'area' => 'lounge', 'weekday' => 6, 'start' => '14:00', 'minutes' => 120, 'weeks' => [5],
            'description' => 'Come hang out at this self guided activity and make clay projects together. Clay will be provided. No experience necessary.'],
        'freecadStudy' => ['title' => 'FreeCAD Study Room', 'category' => 'specialSession', 'audience' => 'members', 'registration' => 'none', 'area' => 'lounge', 'weekday' => 3, 'start' => '19:00', 'minutes' => 120, 'weeks' => [9],
            'description' => 'A structured study session with FreeCAD: share what you are stuck on, learn how to get past it together, and spend some time practicing on projects.'],
        'monsterMashKickOff' => ['title' => 'Maker Monster Mash Kick-Off Event', 'category' => 'specialSession', 'audience' => 'members', 'registration' => 'none', 'area' => 'lounge', 'weekday' => 4, 'start' => '19:00', 'minutes' => 120, 'weeks' => [-2],
            'description' => "Join the Maker Monster Mash, a month-long collaborative creature creation challenge. It starts here, with every participant drawing a monster. Don't worry about your drawing skills!"],
        'monsterMashSwap' => ['title' => 'Maker Monster Mash Swap Event', 'category' => 'specialSession', 'audience' => 'members', 'registration' => 'none', 'area' => 'lounge', 'weekday' => 4, 'start' => '19:00', 'minutes' => 120, 'weeks' => [0],
            'description' => 'Halfway through the challenge: swap one part with another maker.'],
        'monsterMashFinale' => ['title' => 'Monster Mash Finale', 'category' => 'specialSession', 'audience' => 'members', 'registration' => 'none', 'area' => 'lounge', 'weekday' => 4, 'start' => '19:00', 'minutes' => 120, 'weeks' => [2],
            'description' => 'Show what you made in the challenge, and vote for your favorite.'],
        'privateSession' => ['title' => 'Private Event 4935 Big Classroom', 'category' => 'specialSession', 'audience' => 'private', 'registration' => 'none', 'area' => 'classroom', 'weekday' => 3, 'start' => '19:00', 'minutes' => 150, 'every' => 4,
            'description' => 'The big classroom is booked for a private group.'],
        'privateMeeting' => ['title' => 'Private Meeting - Classroom', 'category' => 'specialSession', 'audience' => 'private', 'registration' => 'none', 'area' => 'classroom', 'weekday' => 1, 'start' => '09:00', 'minutes' => 480, 'weeks' => [-3],
            'description' => 'The classroom is booked for the day.'],
        'privateMeetingDay' => ['title' => 'Private Meeting', 'category' => 'specialSession', 'audience' => 'private', 'registration' => 'none', 'area' => 'classroom', 'weekday' => 4, 'start' => '09:00', 'minutes' => 480, 'weeks' => [2],
            'description' => 'The classroom is booked for the day.'],
        'miniMakerMarket' => ['title' => 'Mini Maker Market', 'category' => 'specialSession', 'registration' => 'none', 'elsewhere' => 'The parking lot', 'weekday' => 6, 'start' => '09:00', 'minutes' => 180, 'weeks' => [6],
            'description' => 'Members sell what they make, out front in the parking lot. Come and browse.'],
        'woodshopSafety' => ['title' => 'Basic Woodshop Safety', 'program' => 'woodshopSafety', 'category' => 'signOff', 'registration' => 'here', 'area' => 'woodShop', 'parts' => [['lounge', 0, 60], ['woodShop', 60, 180]], 'weekday' => 6, 'start' => '10:00', 'minutes' => 180, 'every' => 1,
            'states' => [2 => ['canceled', 'The instructor is away this week. Please choose another Saturday.']]],
        'laserOrientation' => ['title' => 'Laser Cutter Orientation', 'program' => 'laserOrientation', 'category' => 'signOff', 'registration' => 'here', 'area' => 'laserShop', 'weekday' => 6, 'start' => '14:00', 'minutes' => 150, 'every' => 2,
            'states' => [-6 => ['canceled', 'A laser cutter is being repaired.']]],
        'jointerPlanerBandsaw' => ['title' => 'Woodshop Jointer, Planer, and Bandsaw', 'program' => 'jointerPlanerBandsaw', 'category' => 'signOff', 'audience' => 'members', 'registration' => 'here', 'area' => 'woodShop', 'weekday' => 7, 'start' => '13:00', 'minutes' => 120, 'every' => 4],
        'shapeoko' => ['title' => 'Shapeoko 4 Sign-off', 'program' => 'shapeoko', 'category' => 'signOff', 'audience' => 'members', 'registration' => 'here', 'area' => 'classroom', 'weekday' => 4, 'start' => '17:30', 'minutes' => 120, 'every' => 5,
            'states' => [-5 => ['moved', 'Starts an hour later this week.', 60]]],
        'fiberLaser' => ['title' => 'Intro to Fiber Laser', 'program' => 'fiberLaser', 'category' => 'signOff', 'audience' => 'members', 'registration' => 'here', 'area' => 'laserShop', 'weekday' => 3, 'start' => '18:00', 'minutes' => 90, 'every' => 6],
        'migWelding' => ['title' => 'Steel MIG Welding Safety and Basic Usage', 'program' => 'migWelding', 'category' => 'signOff', 'audience' => 'members', 'registration' => 'here', 'area' => 'weldingShop', 'weekday' => 4, 'start' => '18:00', 'minutes' => 180, 'every' => 4],
        'machineShopSafety' => ['title' => 'Machine Shop Safety', 'program' => 'machineShopSafety', 'category' => 'signOff', 'audience' => 'members', 'registration' => 'here', 'area' => 'machineShop', 'weekday' => 7, 'start' => '09:00', 'minutes' => 150, 'weeks' => [-3, 3]],
        'lathe101' => ['title' => 'Machine Shop Metal Lathe 101', 'program' => 'lathe101', 'category' => 'signOff', 'audience' => 'members', 'registration' => 'here', 'area' => 'machineShop', 'weekday' => 7, 'start' => '09:00', 'minutes' => 240, 'weeks' => [-2, 4]],
        'metalShopOrientation' => ['title' => 'Metal Shop Orientation', 'program' => 'metalShopOrientation', 'category' => 'signOff', 'audience' => 'members', 'registration' => 'here', 'area' => 'weldingShop', 'weekday' => 1, 'start' => '18:30', 'minutes' => 120, 'every' => 6,
            'states' => [-6 => ['moved', 'Moved to Tuesday evening this time.', 1440]]],
        'printerOrientation' => ['title' => '3D Printer Orientation: Printing at Tampa Hackerspace', 'program' => 'printerOrientation', 'category' => 'signOff', 'audience' => 'members', 'registration' => 'here', 'area' => 'classroom', 'weekday' => 7, 'start' => '13:00', 'minutes' => 120, 'every' => 4],
        'embroidery' => ['title' => 'Intro to the Babylock Embroidery Machine', 'program' => 'embroidery', 'category' => 'signOff', 'audience' => 'members', 'registration' => 'here', 'area' => 'textiles', 'weekday' => 6, 'start' => '10:00', 'minutes' => 120, 'weeks' => [-1, 5]],
        'rugTufting' => ['title' => 'Intro to Rug Tufting', 'program' => 'rugTufting', 'category' => 'signOff', 'audience' => 'members', 'registration' => 'here', 'area' => 'textiles', 'weekday' => 6, 'start' => '13:00', 'minutes' => 120, 'weeks' => [-5, 7],
            'states' => [-5 => ['canceled', 'The tufting gun is out for repair.']]],
        'newMemberOrientation' => ['title' => 'New Member Orientation', 'program' => 'newMemberOrientation', 'category' => 'signOff', 'audience' => 'members', 'registration' => 'here', 'area' => 'classroom', 'weekday' => 2, 'start' => '18:30', 'minutes' => 60, 'every' => 2],
        'penTurning' => ['title' => "Let's Learn to Turn Pens!", 'program' => 'penTurning', 'category' => 'makeAndTake', 'registration' => 'here', 'area' => 'woodShop', 'parts' => [['lounge', 0, 60], ['woodShop', 60, 180]], 'weekday' => 6, 'start' => '13:00', 'minutes' => 180, 'every' => 2, 'offset' => 1],
        'ornament' => ['title' => 'Turn a Christmas Ornament', 'program' => 'ornament', 'category' => 'makeAndTake', 'registration' => 'here', 'area' => 'woodShop', 'weekday' => 7, 'start' => '16:00', 'minutes' => 120, 'weeks' => [-6, 4],
            'states' => [4 => ['draft']]],
        'seamRipper' => ['title' => 'Make a Seam Ripper', 'program' => 'seamRipper', 'category' => 'makeAndTake', 'registration' => 'here', 'area' => 'woodShop', 'weekday' => 3, 'start' => '18:30', 'minutes' => 150, 'weeks' => [-3, 1]],
        'solderGhost' => ['title' => 'Learn to Solder - Ghost Detector', 'program' => 'solderGhost', 'category' => 'makeAndTake', 'registration' => 'here', 'area' => 'classroom', 'weekday' => 6, 'start' => '10:00', 'minutes' => 180, 'weeks' => [-7, -1, 6]],
        'timer555' => ['title' => 'Electronics 101: 555 Timers', 'program' => 'timer555', 'category' => 'makeAndTake', 'registration' => 'here', 'area' => 'classroom', 'weekday' => 6, 'start' => '14:00', 'minutes' => 180, 'weeks' => [-4, 3],
            'states' => [3 => ['canceled', 'Not enough parts arrived in time. It will be scheduled again.']]],
        'drawstringBag' => ['title' => 'Make a Drawstring Bag!', 'program' => 'drawstringBag', 'category' => 'makeAndTake', 'registration' => 'here', 'area' => 'textiles', 'weekday' => 7, 'start' => '13:00', 'minutes' => 120, 'weeks' => [-2, 2],
            'states' => [2 => ['draft']]],
        'quilting' => ['title' => 'Quilting 101', 'program' => 'quilting', 'category' => 'makeAndTake', 'registration' => 'here', 'area' => 'textiles', 'weekday' => 6, 'start' => '10:00', 'minutes' => 240, 'weeks' => [-6]],
        'clayChia' => ['title' => 'Clay Chia Pet Workshop', 'program' => 'clayChia', 'category' => 'makeAndTake', 'registration' => 'here', 'area' => 'classroom', 'weekday' => 6, 'start' => '13:00', 'minutes' => 120, 'weeks' => [-3]],
        'charcuterie' => ['title' => 'Live Edge Prep - Make a Charcuterie Board', 'program' => 'charcuterie', 'category' => 'makeAndTake', 'audience' => 'members', 'registration' => 'here', 'area' => 'woodShop', 'weekday' => 7, 'start' => '09:00', 'minutes' => 360, 'weeks' => [5],
            'states' => [5 => ['draft']]],
        'freecadModeling' => ['title' => 'Intro to 3D Modeling with FreeCAD', 'program' => 'freecadModeling', 'category' => 'makeAndTake', 'audience' => 'members', 'registration' => 'here', 'area' => 'classroom', 'weekday' => 1, 'start' => '18:30', 'minutes' => 150, 'weeks' => [-5, 2],
            'states' => [2 => ['moved', 'Moved to Wednesday this week.', 2880]]],
        'multimeter' => ['title' => 'Multimeter Skills', 'program' => 'multimeter', 'category' => 'makeAndTake', 'audience' => 'members', 'registration' => 'here', 'area' => 'classroom', 'weekday' => 7, 'start' => '10:00', 'minutes' => 60, 'weeks' => [-3, 4],
            'states' => [4 => ['moved', 'Moved to the afternoon.', 330]]],
        'firstAid' => ['title' => 'Hackerspace First Aid', 'program' => 'firstAid', 'category' => 'makeAndTake', 'registration' => 'here', 'area' => 'classroom', 'weekday' => 6, 'start' => '09:00', 'minutes' => 360, 'weeks' => [10],
            'states' => [10 => ['draft']]],
        'modelsAndSlicers' => ['title' => '3D Printing: Models and Slicers', 'program' => 'modelsAndSlicers', 'category' => 'makeAndTake', 'registration' => 'here', 'online' => 'https://meet.example.org/models-and-slicers', 'weekday' => 3, 'start' => '19:00', 'minutes' => 120, 'every' => 4],
        'introToWelding' => ['title' => 'Intro to Welding', 'program' => 'introToWelding', 'category' => 'makeAndTake', 'registration' => 'here', 'note' => 'Bring leather gloves if you have them; the shop lends a pair to anyone without.', 'area' => 'weldingShop', 'weekday' => 3, 'start' => '18:30', 'minutes' => 150, 'every' => 4],
    ];

    /**
     * The plans, by key: name, price of a term, its term, the people one membership covers, and what the
     * join pages say the plan is and who it is for.
     */
    public const array PLANS = [
        'regularMonthly' => ['Regular Monthly', 5000, 'monthly', 1, "One adult member, paid each month.\nCome in whenever the space is open, and use each tool once you are certified on it."],
        'regularYearly' => ['Regular Annual', 50000, 'yearly', 1, "One adult member, paid once a year.\nThe same as Regular Monthly, and two months cheaper over the year."],
        'familyMonthly' => ['Family Monthly', 7500, 'monthly', 3, "Up to three people who live together, paid each month by one of them.\nEach person has their own access card and their own certifications."],
        'familyYearly' => ['Family Annual', 75000, 'yearly', 3, "Up to three people who live together, paid once a year by one of them.\nThe same as Family Monthly, and cheaper over the year."],
        'supporting' => ['Supporting Monthly', 10000, 'monthly', 1, 'The same as Regular Monthly, for one adult who wants to give more each month to keep the space running.'],
        'supportingYearly' => ['Supporting Annual', 100000, 'yearly', 1, 'The same as Regular Annual, for one adult who wants to give more each year to keep the space running.'],
        'weekdayDaytime' => ['Weekday Daytime Monthly', 3500, 'monthly', 1, "One adult member, paid each month.\nCome in on weekdays from 9 to 5, to the wood shop."],
    ];

    /** The areas a sample plan grants, by the plan's key and the areas' names. A plan not named grants every area. */
    public const array PLAN_AREAS = ['weekdayDaytime' => ['Wood shop']];

    /** The weekly hours of a sample plan, by the plan's key, each period as its day, when it opens and when it closes. A plan not named grants every hour. */
    public const array PLAN_HOURS = [
        'weekdayDaytime' => [['monday', '09:00', '17:00'], ['tuesday', '09:00', '17:00'], ['wednesday', '09:00', '17:00'], ['thursday', '09:00', '17:00'], ['friday', '09:00', '17:00']],
    ];

    /** The weekly hours of a sample area, by its name, each period as its day, when it opens and when it closes. An area not named is open at every hour. */
    public const array AREA_HOURS = [
        'Welding shop' => [['monday', '08:00', '22:00'], ['tuesday', '08:00', '22:00'], ['wednesday', '08:00', '22:00'], ['thursday', '08:00', '22:00'], ['friday', '08:00', '22:00'], ['saturday', '08:00', '22:00'], ['sunday', '08:00', '22:00']],
    ];

    /** The days of grace of every plan. */
    public const int GRACE_DAYS = 14;

    /** The family name every sample person has. */
    public const string FAMILY_NAME = 'Sample';

    /** The domain of every sample address. */
    public const string EMAIL_DOMAIN = 'example.org';

    /** The start of every sample number, in the one form a number is kept in: the last four digits follow it, in the range kept for fiction, 0100 to 0199. */
    public const string PHONE_PREFIX = '+1813555';

    /** The six people who sign in, in this order: a member in good standing, in grace, lapsed, a member in good standing who joined late in the year, the payer of a household, and a person with no membership. */
    public const array SIGN_IN_NAMES = ['Ada', 'Ben', 'Cora', 'Dev', 'Eli', 'Fay'];

    /** Every other made-up first name, no two alike, none of them one of the six. */
    public const array FIRST_NAMES = [
        'Abe', 'Aida', 'Alba', 'Alma', 'Amos', 'Anya', 'Arlo', 'Asha', 'Bea', 'Bram',
        'Cal', 'Cleo', 'Cyd', 'Dara', 'Dell', 'Dina', 'Dot', 'Edda', 'Edie', 'Elio',
        'Elsa', 'Emil', 'Enzo', 'Esme', 'Etta', 'Ezra', 'Fern', 'Finn', 'Flor', 'Gail',
        'Gem', 'Gia', 'Glen', 'Hal', 'Hana', 'Hugo', 'Ida', 'Ines', 'Ira', 'Iris',
        'Ivo', 'Jada', 'Jem', 'Joss', 'Jude', 'Juno', 'Kai', 'Kit', 'Lara', 'Leif',
        'Lena', 'Lev', 'Lila', 'Lou', 'Luz', 'Mae', 'Malo', 'Mara', 'Milo', 'Mina',
        'Nell', 'Nico', 'Nina', 'Noor', 'Odin', 'Ola', 'Omar', 'Opal', 'Otto', 'Pax',
        'Pia', 'Quin', 'Rafe', 'Ria', 'Rio', 'Rosa', 'Roy', 'Rue', 'Sage', 'Sami',
        'Sol', 'Suki', 'Tad', 'Tess', 'Theo', 'Tova', 'Uma', 'Una', 'Val', 'Vera',
        'Vic', 'Wade', 'Wren', 'Xan', 'Yara', 'Yuri', 'Zed', 'Zia', 'Zoe', 'Abel',
        'Aldo', 'Ari', 'Ayla', 'Bo', 'Cass', 'Dax', 'Eve', 'Flo', 'Gray', 'Hope',
        'Ike', 'Jay', 'Kim', 'Lux', 'Max', 'Ned', 'Oz', 'Pip', 'Ray', 'Sid',
        'Tam', 'Ty', 'Vi', 'Wes', 'Yael', 'Zane', 'Ana', 'Ash', 'Bex', 'Che',
        'Dee', 'Eda', 'Fox', 'Hart', 'Isa', 'Jo', 'Kip', 'Liv', 'Mo', 'Nia', 'Ode', 'Pru', 'Remy', 'Skye',
    ];

    /** The profile fields of the organization's own, one of each type: key, name, type, who sees a value, whether it may show in the website directory, and the choices of a type that has them. */
    public const array PROFILE_FIELDS = [
        'pronouns' => ['Pronouns', 'text', 'profile', true, null],
        'interests' => ['What are your interests?', 'multipleChoice', 'profile', true, ['Wood shop', 'Metal shop', 'Laser cutting', 'Sewing and fiber arts', '3D printing', 'Electronics', 'Machine shop', 'CNC']],
        'heardAbout' => ['How did you hear about us?', 'choice', 'admin', false, ['Friend / Family member', 'Meetup', 'A search online', 'Walked by', 'An event we were at']],
        'hamCallSign' => ['Ham radio call sign', 'text', 'profile', true, null],
        'yearsMaking' => ['Years of making things', 'number', 'profile', true, null],
        'firstVisit' => ['First visit', 'date', 'admin', false, null],
        'wantsToTeach' => ['Would you like to teach a class?', 'boolean', 'profile', true, null],
    ];

    /** The values of the profile fields without choices or a day, given in turn to the members listed in the website directory. */
    public const array PROFILE_VALUES = [
        'pronouns' => ['she/her', 'he/him', 'they/them'],
        'yearsMaking' => [2, 7.5, 12, 1, 0.5, 20],
        'wantsToTeach' => [true, false, false],
    ];

    /** One small plain picture, a PNG, as the photo of the members listed with one. */
    public const string PHOTO_BASE64 = 'iVBORw0KGgoAAAANSUhEUgAAABAAAAAQCAIAAACQkWg2AAAAFklEQVR42mNwy1tAEmIY1TCqYfhqAABniFQQG2DVogAAAABJRU5ErkJggg==';

    /** One small plain picture of another colour, a PNG, as the private photo of the members given one. */
    public const string PRIVATE_PHOTO_BASE64 = 'iVBORw0KGgoAAAANSUhEUgAAABAAAAAQCAIAAACQkWg2AAAAFklEQVR42mPoqi8iCTGMahjVMHw1AACVDHsQrZNOfAAAAABJRU5ErkJggg==';

    /** The services, by key: name, yearly price, monthly price, how many units, where they are. */
    public const array ITEMS = [
        'totes' => ['Storage tote', 6000, null, 40, 'The tote shelves in unit 4933'],
        'pallets' => ['Pallet space', null, 3000, 6, 'The pallet racks out back'],
        'lockers' => ['Locker', null, 1500, 12, 'The lockers by the front door'],
    ];

    /** Where the pallet spaces added beside the first ones are, so the units board can be kept to one place. */
    public const string SECOND_PALLET_PLACE = 'The pallet racks inside';

    /** The items sold once, by key, each to members in good standing: name, description, its price paid once. */
    public const array SOLD_ONCE = [
        'stickers' => ['Sticker pack', 'Five vinyl stickers of the space\'s gear logo, cut on the vinyl cutter.', 500],
    ];

    /**
     * The donations, by key, each anyone may give to: name, description, and its prices, each a term and
     * an amount, a term more than once at different amounts, an amount of null being the giver's choice.
     */
    public const array DONATIONS = [
        'giving' => ['Give to the space', 'Keeps the lights on and the tools sharp. Give what you like, once or each month.', [['once', null], ['monthly', null]]],
        'snacks' => ['Snacks for the space', 'Stocks the snack shelf by the front desk.', [['once', 100], ['once', 150], ['once', 200], ['once', 500]]],
        'drinks' => ['Drinks for the fridge', 'Keeps the fridge full of water and soda.', [['once', 300], ['monthly', 300]]],
    ];

    /** The agreements: key, name, the first version's text, and for the waiver the text of its second. */
    public const array AGREEMENTS = [
        'liabilityWaiver' => ['Liability waiver', "I use the tools and the space at my own risk. I will follow the shop's rules and the instructions of the instructors, wear the safety gear a tool asks for, and stop and ask when I am unsure.\n", "I use the tools and the space at my own risk. I will follow the shop's rules and the instructions of the instructors, wear the safety gear a tool asks for, and stop and ask when I am unsure. I will use only the tools I am signed off on.\n"],
        'memberAgreement' => ['Member agreement', "I will keep the space clean, put tools back where they live, label what I store, and treat every member and guest with respect. A guest I bring is my responsibility and uses no tool.\n", null],
    ];

    /** The pages: key, title, body, who it is for (`everyone`, `members`, or a starting role's key), and whether it is retired. */
    public const array PAGES = [
        'welcome' => ['Welcome', "# Welcome\n\nWe are a community workshop where people learn a tool, build a thing and meet the people who make. Come to Open Make Night any Tuesday evening for a tour.\n", 'everyone', false],
        'shopRules' => ['Shop rules', "# Shop rules\n\n- Use only the tools you are signed off on.\n- Wear closed shoes in the shops.\n- Clean up before you leave.\n- Ask when you are unsure.\n", 'everyone', false],
        'noShowPolicy' => ['Class no-show policy', "# Class no-show policy\n\nCancel at least 24 hours ahead. A late arrival counts as a no-show unless the instructor accepts it. The first no-show is a warning, which you acknowledge. Each repeat can block you from registering for classes for a while, and the block grows longer with each one. An admin decides every block, and the classes you are already registered for stay yours. **There is no fee.** Appeals go to the board within 7 days.\n", 'everyone', false],
        'handbook' => ['Member handbook', "# Member handbook\n\nYour card opens the doors at any hour. Sign off on a tool before you use it, label your project bin, and bring guests only when you can stay with them.\n", 'members', false],
        'treasurerNotes' => ['Treasurer notes', "# Treasurer notes\n\nDeposits are made each Monday. Cash and checks go in the locked box in the office.\n", 'treasurer', false],
        'oldParking' => ['Parking during the repaving', "# Parking during the repaving\n\nPark across the street while the lot is repaved.\n", 'everyone', true],
    ];

    /** The second version of the shop rules, in Markdown: numbered, with strong emphasis and a block quote. */
    public const string SHOP_RULES_SECOND = "# Shop rules\n\n1. Use only the tools you are signed off on.\n2. Wear closed shoes and **safety glasses** in the shops.\n3. Clean up before you leave, and put tools back.\n4. Ask when you are unsure.\n\n> Stop the machine first, then ask.\n";

    /** The third version of the shop rules, the one in force: the second with a rule about working alone. */
    public const string SHOP_RULES_THIRD = "# Shop rules\n\n1. Use only the tools you are signed off on.\n2. Wear closed shoes and **safety glasses** in the shops.\n3. Clean up before you leave, and put tools back.\n4. Ask when you are unsure.\n5. Never run the table saw or the lathe alone in the building.\n\n> Stop the machine first, then ask.\n";

    /** The discount codes: the live one, the one for an amount, the one that ended. */
    public const array DISCOUNT_CODES = [
        'live' => ['MAKEMORE10', 'Ten percent off a class seat'],
        'amount' => ['TOOLDAY5', 'Five dollars off'],
        'ended' => ['SPRINGBUILD', 'Spring build season, a quarter off'],
    ];

    /**
     * The saved views of the lists of people and of memberships: the report, the view's name, its
     * standing, its order (null for the list's own) and whether it is shared.
     */
    public const array SAVED_VIEWS = [
        ['peopleList', 'Members in grace', 'grace', null, true],
        ['peopleList', 'Lapsed members', 'lapsed', '-createdAt', true],
        ['membershipList', 'Memberships in grace', 'grace', 'paidThrough', true],
        ['membershipList', 'Waiting to finish joining', 'pending', null, false],
    ];

    /** What the sample set says, as people read it, of its own acts. */
    public const array REASONS = [
        'suspension' => 'Left the woodshop with a saw still running.',
        'assignment' => ['Sponsored by a local business.', 'A scholarship for a year of making.', 'Runs the front desk on Saturdays.', 'Teaches the beginners\' welding night.'],
        'classSeat' => 'A seat in %s',
        'term' => '%s, %s to %s',
        'waived' => 'Half off: a scholarship for the class.',
        'credit' => 'Paid twice at the front desk; kept as credit.',
        'cash' => 'Paid at the front desk.',
        'registered' => 'Registered at the front desk.',
        'registeredByPhone' => 'Registered by phone, at no charge.',
        'canceledEarly' => 'Cannot come after all, said in good time.',
        'canceledLate' => 'Cannot come after all, said the morning of the class.',
        'refunded' => 'Given back for a registration canceled in good time.',
        'caseNote' => 'The member wrote that a new card is on its way.',
        'caseHold' => 'Promised to pay by the end of the week.',
        'lockerGiven' => 'A locker given for a project.',
        'awaitingDecision' => 'Paid at the front desk for a class that was full.',
        'termReplaced' => 'Billed again from the day the member paid again.',
    ];

    /** The integration keys expected to call every day that have gone quiet: their names. */
    public const array QUIET_KEYS = ['Lobby status screen', 'Laser room sign-in tablet'];

    /** How often each quiet key is expected to call, in seconds: once a day. */
    public const int QUIET_KEY_EVERY_SECONDS = 86_400;

    /**
     * The people with a record and no membership who register for sessions, each by their first name: their
     * address is the name at the registrants' own word, so the people chapter never takes them for its own.
     */
    public const array REGISTRANTS = ['Gil', 'Hana', 'Ivo', 'June', 'Kai', 'Lena', 'Milo', 'Nell', 'Omar', 'Pia'];

    /** The word of the registrants' addresses, before the domain. */
    public const string REGISTRANT_WORD = 'registrant';

    /**
     * How many each coming session is filled to, by its row: a number, `full`, or seats left as `left:N`.
     * Ada is registered for the next of the first and the last of it in the coming weeks, and for the first
     * class of {@see self::RESTS_ON_WOODSHOP} after that next one ends, on the strength of her seat in it;
     * Ben for the next of the second; a young person with their guardian for an event whose age line asks it.
     */
    public const array COMING_REGISTRATIONS = [
        'woodshopSafety' => 'left:3',
        'laserOrientation' => 'full',
        'jointerPlanerBandsaw' => 2,
        'newMemberOrientation' => 'full',
        'penTurning' => 1,
        'timer555' => 2,
        'drawstringBag' => 1,
        'firstAid' => 2,
        'modelsAndSlicers' => 2,
        'tableTop' => 3,
        'teachToSew' => 3,
        'solderGhost' => 2,
    ];

    /** The row of the coming session whose program requires what the woodshop class grants, which Ada registers for on the strength of her seat there. */
    public const string RESTS_ON_WOODSHOP = 'jointerPlanerBandsaw';

    /** The amount each person in credit is given. */
    public const int CREDIT = 2000;
}
