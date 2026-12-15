<?php

/*
 * A program is the parent of everything on the calendar, of one of two types, class or event, and a session
 * is one dated sitting of a program and always names it (docs/design.md EVT-1). The words follow: a course
 * is a program, an event the record is a session, and their tables, columns, indexes, constraints,
 * sequences and the names rows hold read so. Laravel's own table of sessions takes the name
 * `laravel_sessions` (config/session.php), so that `sessions` is ours.
 *
 * Every program on file is of type class. Each title of the sessions that name no program becomes a program
 * of type event, which takes its facts from the latest session of that title by its start: its name, its
 * description, who it is for, its seats, whether agreements are asked, its terms, its access, its age lines,
 * its picture, its pricing levels, the items it lists, and the categories of every session of the title.
 * Every session of the title then names that program. A session of it that is over or canceled keeps its
 * own title, description, who it was for and seats as the copies of what it ran at, with the moment they
 * were recorded, and its own pricing levels with them. A session still to come reads them from the program,
 * and each registration, seat bought and waiting list entry of it moves to the program's level at the same
 * place, or its first. Where the latest session of a title is over or canceled, its levels stay its own and
 * the program takes copies of them. What a session no longer holds is dropped, the pay arrangements and
 * shares of a session of an event among it, since pay is a class's. It prints how many programs it made, how
 * many sessions and registrations it moved, how many levels it dropped and copied, how many pay rows it
 * dropped and how many settings it renamed.
 *
 * It refuses while a job waiting in the job queue names a renamed job. It removes the stored idempotent
 * responses of the operations whose name or response changed, and empties Laravel's cache. Audit entries
 * keep the names they were written with. It names the old names as plain strings and uses no class of the
 * code.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Output\ConsoleOutput;

return new class extends Migration
{
    /** The jobs and listeners whose class was renamed or moved, and the records a job may carry, as a waiting job's payload names them. */
    private const array JOBS = [
        'Jobs\\EventListings\\', 'Jobs\\ClassRequests\\', 'Jobs\\Registrations\\SendNewClassPass', 'Jobs\\Registrations\\SendEventPurchaseConfirmation',
        'Jobs\\Events\\', 'Jobs\\EventChangeRequests\\', 'Listeners\\EventListings\\', 'Listeners\\ClassRequests\\', 'Listeners\\ClassReviews\\',
        'Listeners\\Registrations\\CancelRegistrationsOfCanceledEvent', 'Listeners\\Registrations\\TellRegistrationsOfMovedEvent',
        'Listeners\\Memberships\\StartFirstTermOnCourseCompleted', 'Models\\Events\\', 'Models\\Courses\\', 'Models\\Registrations\\Event',
        'Models\\Registrations\\ClassPass', 'Models\\EventCategories\\', 'Models\\EventChangeRequests\\', 'Models\\EventListings\\',
        'Models\\ClassRequests\\', 'Models\\ClassReviews\\', 'Models\\TimeEntries\\EventTimeEntry',
    ];

    /** The tables, old name to new. */
    private const array TABLES = [
        'class_passes' => 'session_passes',
        'class_request_messages' => 'session_request_messages',
        'class_requests' => 'session_requests',
        'class_review_pictures' => 'session_review_pictures',
        'class_review_questions' => 'session_review_questions',
        'class_reviews' => 'session_reviews',
        'course_access_areas' => 'program_access_areas',
        'course_access_tools' => 'program_access_tools',
        'course_active_instructors' => 'program_active_instructors',
        'course_age_lines' => 'program_age_lines',
        'course_category_links' => 'program_categories',
        'course_documents' => 'program_documents',
        'course_editable_fields' => 'program_editable_fields',
        'course_pay_arrangements' => 'program_pay_arrangements',
        'course_pictures' => 'program_pictures',
        'course_required_certifications' => 'program_required_certifications',
        'courses' => 'programs',
        'event_access_areas' => 'session_access_areas',
        'event_access_tools' => 'session_access_tools',
        'event_areas' => 'session_areas',
        'event_categories' => 'categories',
        'event_change_requests' => 'session_change_requests',
        'event_check_ins' => 'check_ins',
        'event_instructors' => 'session_instructors',
        'event_links' => 'session_links',
        'event_listings' => 'session_listings',
        'event_no_shows' => 'no_shows',
        'event_pay_arrangements' => 'session_pay_arrangements',
        'event_pay_shares' => 'session_pay_shares',
        'event_publisher_defaults' => 'session_publisher_defaults',
        'event_purchase_seats' => 'session_purchase_seats',
        'event_purchases' => 'session_purchases',
        'event_registration_certifications' => 'registration_certifications',
        'event_registrations' => 'registrations',
        'event_submitted_pay_arrangements' => 'session_submitted_pay_arrangements',
        'event_submitted_pay_shares' => 'session_submitted_pay_shares',
        'event_time_entries' => 'time_entries',
        'event_waitlist_entries' => 'session_waitlist_entries',
        'event_walk_in_codes' => 'walk_in_codes',
        'events' => 'sessions',
    ];

    /** The columns, by their table's new name: old name to new. */
    private const array COLUMNS = [
        'access_records' => ['class_pass_id' => 'session_pass_id', 'event_id' => 'session_id'],
        'attendance_due_announcements' => ['event_id' => 'session_id'],
        'certification_grants' => ['event_id' => 'session_id'],
        'certifications' => ['renews_by_refresher_course' => 'renews_by_refresher_program', 'renews_by_course' => 'renews_by_program', 'course_id' => 'program_id', 'refresher_course_id' => 'refresher_program_id', 'removes_from_course_channel' => 'removes_from_program_channel'],
        'session_passes' => ['event_registration_id' => 'registration_id'],
        'session_request_messages' => ['class_request_id' => 'session_request_id'],
        'session_requests' => ['course_id' => 'program_id', 'event_id' => 'session_id'],
        'session_review_pictures' => ['class_review_id' => 'session_review_id'],
        'session_review_questions' => ['class_review_id' => 'session_review_id'],
        'session_reviews' => ['event_registration_id' => 'registration_id', 'event_id' => 'session_id', 'course_id' => 'program_id'],
        'program_access_areas' => ['course_id' => 'program_id'],
        'program_access_tools' => ['course_id' => 'program_id'],
        'program_active_instructors' => ['course_id' => 'program_id'],
        'program_age_lines' => ['course_id' => 'program_id'],
        'program_categories' => ['course_id' => 'program_id', 'event_category_id' => 'category_id'],
        'program_documents' => ['course_id' => 'program_id'],
        'program_editable_fields' => ['course_id' => 'program_id'],
        'program_pay_arrangements' => ['course_id' => 'program_id'],
        'program_pictures' => ['course_id' => 'program_id'],
        'program_required_certifications' => ['course_id' => 'program_id'],
        'programs' => ['class_reviews_asked' => 'reviews_asked'],
        'session_access_areas' => ['event_id' => 'session_id'],
        'session_access_tools' => ['event_id' => 'session_id'],
        'session_areas' => ['event_id' => 'session_id'],
        'session_change_requests' => ['event_id' => 'session_id'],
        'check_ins' => ['event_registration_id' => 'registration_id'],
        'session_instructors' => ['event_id' => 'session_id'],
        'session_links' => ['event_id' => 'session_id'],
        'session_listings' => ['event_id' => 'session_id'],
        'no_shows' => ['event_registration_id' => 'registration_id'],
        'session_pay_arrangements' => ['event_id' => 'session_id'],
        'session_pay_shares' => ['event_id' => 'session_id'],
        'session_publisher_defaults' => ['event_type' => 'program_type'],
        'session_purchase_seats' => ['event_purchase_id' => 'session_purchase_id'],
        'session_purchases' => ['event_id' => 'session_id', 'event_walk_in_code_id' => 'walk_in_code_id'],
        'registration_certifications' => ['event_registration_id' => 'registration_id'],
        'registrations' => ['event_id' => 'session_id', 'event_walk_in_code_id' => 'walk_in_code_id'],
        'session_submitted_pay_arrangements' => ['event_id' => 'session_id', 'from_course' => 'from_program'],
        'session_submitted_pay_shares' => ['event_id' => 'session_id'],
        'time_entries' => ['event_id' => 'session_id'],
        'session_waitlist_entries' => ['event_id' => 'session_id'],
        'walk_in_codes' => ['event_id' => 'session_id'],
        'sessions' => ['course_id' => 'program_id', 'first_of_run_event_id' => 'first_of_run_session_id'],
        'hardware' => ['pointed_event_id' => 'pointed_session_id'],
        'import_links' => ['event_id' => 'session_id', 'event_registration_id' => 'registration_id', 'course_id' => 'program_id'],
        'instructor_applications' => ['course_id' => 'program_id'],
        'listed_items' => ['course_id' => 'program_id', 'event_id' => 'session_id'],
        'no_show_announcements' => ['event_registration_id' => 'registration_id'],
        'no_show_appeals' => ['event_registration_id' => 'registration_id'],
        'person_earnings' => ['event_id' => 'session_id'],
        'plans' => ['first_term_course_id' => 'first_term_program_id'],
        'pricing_level_change_charges' => ['event_registration_id' => 'registration_id', 'event_id' => 'session_id'],
        'pricing_level_change_purchases' => ['event_registration_id' => 'registration_id', 'event_id' => 'session_id'],
        'pricing_levels' => ['course_id' => 'program_id', 'event_id' => 'session_id'],
        'registration_blocks' => ['event_registration_id' => 'registration_id'],
        'reimbursement_requests' => ['event_id' => 'session_id'],
        'signature_requests' => ['event_check_in_id' => 'check_in_id'],
        'teacher_needed_announcements' => ['course_id' => 'program_id', 'event_id' => 'session_id'],
        'teaching_offers' => ['course_id' => 'program_id', 'event_id' => 'session_id'],
    ];

    /** The permission keys, old to new. */
    private const array PERMISSIONS = [
        'events.classRequest.delete' => 'events.sessionRequest.delete',
        'events.classRequest.edit' => 'events.sessionRequest.edit',
        'events.classRequest.mine.create' => 'events.sessionRequest.mine.create',
        'events.classRequest.mine.delete' => 'events.sessionRequest.mine.delete',
        'events.classRequest.mine.edit' => 'events.sessionRequest.mine.edit',
        'events.classRequest.mine.view' => 'events.sessionRequest.mine.view',
        'events.classRequest.view' => 'events.sessionRequest.view',
        'events.classReview.mine.edit' => 'events.sessionReview.mine.edit',
        'events.classReview.mine.submit' => 'events.sessionReview.mine.submit',
        'events.classReview.mine.view' => 'events.sessionReview.mine.view',
        'events.classReview.view' => 'events.sessionReview.view',
        'events.classReviewPicture.approve' => 'events.sessionReviewPicture.approve',
        'events.classReviewPicture.delete' => 'events.sessionReviewPicture.delete',
        'events.classReviewPicture.mine.create' => 'events.sessionReviewPicture.mine.create',
        'events.classReviewPicture.mine.delete' => 'events.sessionReviewPicture.mine.delete',
        'events.classReviewPicture.mine.view' => 'events.sessionReviewPicture.mine.view',
        'events.classReviewPicture.view' => 'events.sessionReviewPicture.view',
        'events.classReviewSummary.mine.view' => 'events.sessionReviewSummary.mine.view',
        'events.classReviewSummary.view' => 'events.sessionReviewSummary.view',
        'events.classScheduling.mine.view' => 'events.sessionScheduling.mine.view',
        'events.course.create' => 'events.program.create',
        'events.course.delete' => 'events.program.delete',
        'events.course.edit' => 'events.program.edit',
        'events.course.mine.view' => 'events.program.mine.view',
        'events.course.view' => 'events.program.view',
        'events.courseInstructor.create' => 'events.programInstructor.create',
        'events.courseInstructor.delete' => 'events.programInstructor.delete',
        'events.courseInstructor.edit' => 'events.programInstructor.edit',
        'events.courseInstructor.mine.edit' => 'events.programInstructor.mine.edit',
        'events.courseInstructor.view' => 'events.programInstructor.view',
        'events.courseText.edit' => 'events.programText.edit',
        'events.courseText.mine.edit' => 'events.programText.mine.edit',
        'events.event.cancel' => 'events.session.cancel',
        'events.event.create' => 'events.session.create',
        'events.event.edit' => 'events.session.edit',
        'events.event.message' => 'events.session.message',
        'events.event.mine.create' => 'events.session.mine.create',
        'events.event.mine.message' => 'events.session.mine.message',
        'events.event.mine.reset' => 'events.session.mine.reset',
        'events.event.mine.submitAttendance' => 'events.session.mine.submitAttendance',
        'events.event.mine.view' => 'events.session.mine.view',
        'events.event.publish' => 'events.session.publish',
        'events.event.repeat' => 'events.session.repeat',
        'events.event.submitAttendance' => 'events.session.submitAttendance',
        'events.event.view' => 'events.session.view',
        'events.eventArea.view' => 'events.sessionArea.view',
        'events.eventAttendance.edit' => 'events.attendance.edit',
        'events.eventAttendance.mine.edit' => 'events.attendance.mine.edit',
        'events.eventCategory.create' => 'events.category.create',
        'events.eventCategory.delete' => 'events.category.delete',
        'events.eventCategory.edit' => 'events.category.edit',
        'events.eventChangeRequest.approve' => 'events.sessionChangeRequest.approve',
        'events.eventChangeRequest.decline' => 'events.sessionChangeRequest.decline',
        'events.eventChangeRequest.mine.create' => 'events.sessionChangeRequest.mine.create',
        'events.eventChangeRequest.mine.delete' => 'events.sessionChangeRequest.mine.delete',
        'events.eventChangeRequest.mine.view' => 'events.sessionChangeRequest.mine.view',
        'events.eventChangeRequest.view' => 'events.sessionChangeRequest.view',
        'events.eventChangeRequestList.view' => 'events.sessionChangeRequestList.view',
        'events.eventCheckIn.create' => 'events.checkIn.create',
        'events.eventCheckIn.delete' => 'events.checkIn.delete',
        'events.eventCheckIn.edit' => 'events.checkIn.edit',
        'events.eventCheckIn.mine.create' => 'events.checkIn.mine.create',
        'events.eventCheckIn.mine.delete' => 'events.checkIn.mine.delete',
        'events.eventCheckIn.mine.edit' => 'events.checkIn.mine.edit',
        'events.eventPublisher.edit' => 'events.sessionPublisher.edit',
        'events.eventPublisher.view' => 'events.sessionPublisher.view',
        'events.eventPurchase.delete' => 'events.sessionPurchase.delete',
        'events.eventPurchase.view' => 'events.sessionPurchase.view',
        'events.eventRegistration.cancel' => 'events.registration.cancel',
        'events.eventRegistration.changePricingLevel' => 'events.registration.changePricingLevel',
        'events.eventRegistration.clearNoShowExcuse' => 'events.registration.clearNoShowExcuse',
        'events.eventRegistration.create' => 'events.registration.create',
        'events.eventRegistration.excuseNoShow' => 'events.registration.excuseNoShow',
        'events.eventRegistration.mine.acknowledgeNoShow' => 'events.registration.mine.acknowledgeNoShow',
        'events.eventRegistration.mine.cancel' => 'events.registration.mine.cancel',
        'events.eventRegistration.mine.changePricingLevel' => 'events.registration.mine.changePricingLevel',
        'events.eventRegistration.mine.confirmAddress' => 'events.registration.mine.confirmAddress',
        'events.eventRegistration.mine.create' => 'events.registration.mine.create',
        'events.eventRegistration.mine.reissuePass' => 'events.registration.mine.reissuePass',
        'events.eventRegistration.mine.view' => 'events.registration.mine.view',
        'events.eventRegistration.reissuePass' => 'events.registration.reissuePass',
        'events.eventRegistration.view' => 'events.registration.view',
        'events.eventRegistrationMessage.create' => 'events.registrationMessage.create',
        'events.eventRegistrationMessage.mine.create' => 'events.registrationMessage.mine.create',
        'events.eventRegistrationMessage.mine.view' => 'events.registrationMessage.mine.view',
        'events.eventRegistrationMessage.view' => 'events.registrationMessage.view',
        'events.eventRegistrationSearch.mine.view' => 'events.registrationSearch.mine.view',
        'events.eventRegistrationSearch.view' => 'events.registrationSearch.view',
        'events.eventRoster.mine.view' => 'events.roster.mine.view',
        'events.eventRoster.view' => 'events.roster.view',
        'events.eventText.edit' => 'events.sessionLink.edit',
        'events.eventText.mine.edit' => 'events.sessionLink.mine.edit',
        'events.eventWaitlistEntry.delete' => 'events.sessionWaitlistEntry.delete',
        'events.eventWaitlistEntry.mine.delete' => 'events.sessionWaitlistEntry.mine.delete',
        'events.eventWaitlistEntry.mine.view' => 'events.sessionWaitlistEntry.mine.view',
        'events.eventWaitlistEntry.view' => 'events.sessionWaitlistEntry.view',
        'events.eventWalkInCode.mine.create' => 'events.walkInCode.mine.create',
        'members.courseField.edit' => 'members.programField.edit',
    ];

    /** The hooks, old to new. */
    private const array HOOKS = [
        'session.started' => 'toolSession.started',
        'session.ended' => 'toolSession.ended',
        'event.published' => 'session.published',
        'event.changed' => 'session.changed',
        'event.canceled' => 'session.canceled',
        'event.attendanceDue' => 'session.attendanceDue',
        'event.attendanceSubmitted' => 'session.attendanceSubmitted',
        'classRequest.created' => 'sessionRequest.created',
        'classRequest.scheduled' => 'sessionRequest.scheduled',
        'classRequest.closed' => 'sessionRequest.closed',
        'course.teacherNeeded' => 'program.teacherNeeded',
        'event.teacherNeeded' => 'session.teacherNeeded',
    ];

    /** The task lists, old to new. */
    private const array TASK_LISTS = [
        'classDemand' => 'demand',
    ];

    /** The settings, old to new. */
    private const array SETTINGS = [
        'eventCancelHoursBefore' => 'sessionCancelHoursBefore',
        'eventCancellationFeePercent' => 'sessionCancellationFeePercent',
        'eventRegistrationClosesHoursBefore' => 'sessionRegistrationClosesHoursBefore',
        'eventPricingLevelChangeHoursBefore' => 'sessionPricingLevelChangeHoursBefore',
        'eventFewSeats' => 'sessionFewSeats',
        'eventEarlyCheckInMinutes' => 'sessionEarlyCheckInMinutes',
        'eventEarlyCheckInRefused' => 'sessionEarlyCheckInRefused',
        'eventInstructorDaysAfterEnd' => 'sessionInstructorDaysAfterEnd',
        'eventRecurrenceDaysAhead' => 'sessionRecurrenceDaysAhead',
        'eventWaitlistMode' => 'sessionWaitlistMode',
        'eventWaitlistWindowMinutes' => 'sessionWaitlistWindowMinutes',
        'eventSeatHoldSeconds' => 'sessionSeatHoldSeconds',
        'eventSeatsHeldPerAddress' => 'sessionSeatsHeldPerAddress',
        'eventHoldsLapsedPerAddress' => 'sessionHoldsLapsedPerAddress',
        'eventWaitlistOfferSeconds' => 'sessionWaitlistOfferSeconds',
        'eventWaitlistTogetherSeconds' => 'sessionWaitlistTogetherSeconds',
        'eventWaitlistReminderSeconds' => 'sessionWaitlistReminderSeconds',
        'eventWaitlistEntriesPerAddress' => 'sessionWaitlistEntriesPerAddress',
        'eventWalkInCodeSeconds' => 'walkInCodeSeconds',
        'signatureRequestEmailsPerEventPerHour' => 'signatureRequestEmailsPerSessionPerHour',
        'eventAttendanceDueDays' => 'sessionAttendanceDueDays',
        'eventSignRemindersEnabled' => 'sessionSignRemindersEnabled',
        'eventSignReminderSeconds' => 'sessionSignReminderSeconds',
        'eventMessageDaysAfterEnd' => 'sessionMessageDaysAfterEnd',
        'eventMessagesPerEventPerHour' => 'sessionMessagesPerSessionPerHour',
        'classDemandThreshold' => 'demandThreshold',
        'classDemandCountsExpiring' => 'demandCountsExpiring',
        'unmetDemandClasses' => 'unmetDemandSessions',
        'unmetDemandClassesWaiting' => 'unmetDemandSessionsWaiting',
        'classRequestsFrom' => 'sessionRequestsFrom',
        'classReviewsAsked' => 'reviewsAsked',
        'classReviewQuestions' => 'reviewQuestions',
        'classReviewOpenDays' => 'reviewOpenDays',
        'classReviewInstructorMinimum' => 'reviewInstructorMinimum',
        'importCourseCertificationMap' => 'importProgramCertificationMap',
        'importGeneralEventTags' => 'importEventTags',
        'importGeneralEventTitles' => 'importEventTitles',
    ];

    /** The notifications, old to new. */
    private const array NOTIFICATIONS = [
        'classRequest.closed' => 'sessionRequest.closed',
        'classRequest.messageFromMember' => 'sessionRequest.messageFromMember',
        'classRequest.messageFromSteward' => 'sessionRequest.messageFromSteward',
        'classRequest.scheduled' => 'sessionRequest.scheduled',
        'classRequest.suggested' => 'sessionRequest.suggested',
        'course.teacherNeeded' => 'program.teacherNeeded',
        'course.teacherNeededToChannel' => 'program.teacherNeededToChannel',
        'event.classCanceledByInstructor' => 'session.canceledByInstructor',
        'event.classMovedByInstructor' => 'session.movedByInstructor',
        'event.classScheduled' => 'session.sessionScheduled',
        'event.messageFromInstructor' => 'session.messageFromInstructor',
        'event.teacherNeeded' => 'session.teacherNeeded',
        'event.teacherNeededSoon' => 'session.teacherNeededSoon',
        'event.teacherNeededToChannel' => 'session.teacherNeededToChannel',
        'eventChangeRequest.approved' => 'sessionChangeRequest.approved',
        'eventChangeRequest.declined' => 'sessionChangeRequest.declined',
        'events.eventCanceled' => 'events.sessionCanceled',
        'events.eventChanged' => 'events.sessionChanged',
        'events.eventPosted' => 'events.sessionPosted',
        'registration.classReviewAsked' => 'registration.reviewAsked',
    ];

    /** The stems in the names of an index, a constraint or a sequence, longest first. */
    private const array STEMS = [
        'event_registration_certifications' => 'registration_certifications',
        'course_category_links' => 'program_categories',
        'event_registrations' => 'registrations',
        'event_registration' => 'registration',
        'first_of_run_event' => 'first_of_run_session',
        'event_walk_in_code' => 'walk_in_code',
        'class_reviews_asked' => 'reviews_asked',
        'event_check_ins' => 'check_ins',
        'event_check_in' => 'check_in',
        'event_no_shows' => 'no_shows',
        'event_no_show' => 'no_show',
        'event_time_entr' => 'time_entr',
        'event_categor' => 'categor',
        'class_request' => 'session_request',
        'class_review' => 'session_review',
        'class_pass' => 'session_pass',
        'event_type' => 'program_type',
        'course' => 'program',
        'event' => 'session',
    ];

    /** The values rows keep, by table and column: old to new. */
    private const array VALUES = [
        'session_publisher_defaults' => ['program_type' => ['generalEvent' => 'event']],
        'agreement_signatures' => ['credential_type' => ['classPass' => 'sessionPass']],
        'check_ins' => ['credential_type' => ['classPass' => 'sessionPass']],
        'signature_requests' => ['credential_type' => ['classPass' => 'sessionPass']],
        'access_records' => ['credential_type' => ['classPass' => 'sessionPass']],
        'hardware' => ['screen_layout' => ['upcomingEvents' => 'upcomingSessions', 'whosHereAndUpcomingEvents' => 'whosHereAndUpcomingSessions']],
        'role_grants' => ['limit_type' => ['course' => 'program']],
        'certifications' => ['permissions_within' => ['course' => 'program']],
        'import_links' => ['type' => ['course' => 'program']],
        'membership_periods' => ['recorded_by' => ['courseCompleted' => 'programCompleted']],
        'membership_period_corrections' => ['recorded_by' => ['courseCompleted' => 'programCompleted']],
        'charges' => ['origin' => ['eventPricingLevelChange' => 'sessionPricingLevelChange', 'eventRegistration' => 'registration']],
        'directory_syncs' => ['people_set' => self::PEOPLE_SETS],
        'mailing_lists' => ['people_set' => self::PEOPLE_SETS],
        'documents' => ['audience_set' => self::PEOPLE_SETS],
        'discount_redemptions' => ['order_type' => ['eventRegistration' => 'registration']],
        'purchase_made' => ['type' => ['eventRegistration' => 'registration']],
        'purchases' => ['type' => ['eventRegistration' => 'registration', 'eventPricingLevelChange' => 'sessionPricingLevelChange']],
        'registration_messages' => ['arrived_by' => ['classMessage' => 'sessionMessage']],
        'single_purpose_links' => ['type' => ['classReview' => 'sessionReview']],
        'task_assignments' => ['record_type' => self::TASK_RECORDS, 'task_list_key' => self::TASK_LISTS],
        'task_resolutions' => ['record_type' => self::TASK_RECORDS, 'task_list_key' => self::TASK_LISTS],
        'task_notes' => ['record_type' => self::TASK_RECORDS, 'task_list_key' => self::TASK_LISTS],
        'task_lists' => ['task_list_key' => self::TASK_LISTS],
        'tasks_counted' => ['task_list_key' => self::TASK_LISTS],
        'stored_files' => ['purpose' => ['coursePicture' => 'programPicture', 'classReviewPicture' => 'sessionReviewPicture']],
        'scheduled_jobs' => ['job' => self::JOB_KEYS],
        'scheduler_runs' => ['job' => self::JOB_KEYS],
        'hook_outbox' => ['name' => self::HOOKS],
        'settings' => ['name' => self::SETTINGS],
        'notification_preferences' => ['notification_key' => self::NOTIFICATIONS],
        'notification_wordings' => ['notification_key' => self::NOTIFICATIONS],
        'saved_views' => ['sort' => self::SORTS],
        'report_schedules' => ['sort' => self::SORTS],
    ];

    /** The sets of people a list, a sync or a document names. */
    private const array PEOPLE_SETS = ['completedCourse' => 'completedProgram', 'courseRegistrants' => 'programRegistrants', 'eventMembers' => 'sessionMembers', 'eventRegistrants' => 'sessionRegistrants'];

    /** The types of record a task names. */
    private const array TASK_RECORDS = ['course' => 'program', 'eventChangeRequest' => 'sessionChangeRequest', 'eventListing' => 'sessionListing'];

    /** The scheduled jobs' keys. */
    private const array JOB_KEYS = ['events.recordWhatClassesRanAt' => 'events.recordWhatSessionsRanAt', 'events.makeRecurringEvents' => 'events.makeRecurringSessions'];

    /** The orders a saved view or a schedule keeps. */
    private const array SORTS = ['lastClass' => 'lastSession', '-lastClass' => '-lastSession'];

    /** The filters a saved view or a schedule keeps, by their names. */
    private const array FILTERS = ['courseId' => 'programId', 'eventId' => 'sessionId', 'registeredForCourseId' => 'registeredForProgramId', 'completedCourseId' => 'completedProgramId', 'notCompletedCourseId' => 'notCompletedProgramId'];

    /** The words of a notification's wording that name a value, old to new. */
    private const array PLACEHOLDERS = ['{course}' => '{program}', '{eventLink}' => '{sessionLink}', '{madeCourses}' => '{madePrograms}'];

    /** The prefixes of the settings of a rate limit class, old to new. */
    private const array RATE_LIMIT_SETTINGS = ['rateLimitClassScheduling' => 'rateLimitSessionScheduling', 'rateLimitEventWalkInCode' => 'rateLimitWalkInCode'];

    /** The columns a session holds no more: its program's. */
    private const array SESSION_DROPPED = ['agreements_asked', 'pricing_level_change_hours_before', 'pricing_level_change_allowed', 'keeps_materials_fee'];

    /** The facts a program of type event takes from the latest session of its title: the program's column, then the session's. */
    private const array EVENT_FACTS = [
        'name' => 'title', 'description' => 'description', 'audience' => 'audience', 'seats' => 'seat_limit',
        'agreements_asked' => 'agreements_asked', 'pricing_level_change_hours_before' => 'pricing_level_change_hours_before',
        'pricing_level_change_allowed' => 'pricing_level_change_allowed', 'keeps_materials_fee' => 'keeps_materials_fee',
        'cancel_hours_before' => 'cancel_hours_before', 'cancellation_fee_percent' => 'cancellation_fee_percent',
        'registration_closes_hours_before' => 'registration_closes_hours_before',
        'access_starts_before_seconds' => 'access_starts_before_seconds', 'access_ends_after_seconds' => 'access_ends_after_seconds',
        'instructor_first_at_outside_doors' => 'instructor_first_at_outside_doors',
    ];

    /**
     * Refuse while a waiting job names a renamed job, rename what was a course and an event, make a program
     * of each title of the sessions that name none, and rewrite the names held in rows.
     *
     * @throws RuntimeException While a job waiting in the job queue names a renamed job.
     */
    public function up(): void
    {
        $waiting = 0;
        foreach (DB::table('jobs')->orderBy('id')->pluck('payload') as $payload) {
            // A payload is JSON, which writes each backslash of a class's name twice.
            $read = str_replace('\\\\', '\\', (string) $payload);
            $waiting += array_any(self::JOBS, static fn (string $job): bool => str_contains($read, $job)) ? 1 : 0;
        }
        if ($waiting > 0) {
            throw new RuntimeException("The job queue holds {$waiting} job(s) that name a job by its old name, which no code after this migration can work. Let the workers work them on the code before it, then upgrade again.");
        }

        // Laravel's table of sessions first, so that the name is free.
        DB::statement('ALTER TABLE sessions RENAME TO laravel_sessions');
        foreach (DB::select("SELECT indexname FROM pg_indexes WHERE schemaname = current_schema() AND tablename = 'laravel_sessions'") as $row) {
            DB::statement('ALTER INDEX '.$row->indexname.' RENAME TO laravel_'.$row->indexname);
        }

        foreach (self::TABLES as $old => $new) {
            DB::statement("ALTER TABLE {$old} RENAME TO {$new}");
            if ((bool) DB::scalar('SELECT EXISTS (SELECT 1 FROM pg_sequences WHERE schemaname = current_schema() AND sequencename = ?)', ["{$old}_id_seq"])) {
                DB::statement("ALTER SEQUENCE {$old}_id_seq RENAME TO {$new}_id_seq");
            }
        }
        foreach (self::COLUMNS as $table => $columns) {
            foreach ($columns as $old => $new) {
                DB::statement("ALTER TABLE {$table} RENAME COLUMN {$old} TO {$new}");
            }
        }
        $this->renameIndexesAndConstraints();

        DB::statement('ALTER TABLE programs ADD COLUMN type text');
        DB::statement('ALTER TABLE programs ADD COLUMN agreements_asked boolean');
        DB::update("UPDATE programs SET type = 'class', agreements_asked = true");

        // The checks that held a general event's own facts go before its sessions are given a program.
        foreach (['sessions_rules_of_a_general_session_alone', 'sessions_seats_of_a_general_session_alone', 'sessions_pricing_level_change_of_a_general_session_alone', 'sessions_pricing_level_change_hours_only_where_allowed', 'sessions_pricing_level_change_hours_before_range'] as $check) {
            DB::statement("ALTER TABLE sessions DROP CONSTRAINT IF EXISTS {$check}");
        }
        $made = $this->makeEventPrograms();

        DB::statement('ALTER TABLE programs ALTER COLUMN type SET NOT NULL');
        DB::statement('ALTER TABLE programs ALTER COLUMN agreements_asked SET NOT NULL');
        DB::statement("ALTER TABLE programs ADD CONSTRAINT programs_type_known CHECK (type IN ('class', 'event'))");
        DB::statement("ALTER TABLE programs ADD CONSTRAINT programs_class_facts_of_a_class_alone CHECK (type = 'class' OR (instructor_certification_id IS NULL AND reviews_asked IS FALSE))");
        DB::statement('ALTER TABLE sessions ALTER COLUMN program_id SET NOT NULL');
        foreach (self::SESSION_DROPPED as $column) {
            DB::statement("ALTER TABLE sessions DROP COLUMN {$column}");
        }
        DB::statement('ALTER TABLE sessions ADD CONSTRAINT sessions_copies_once_recorded CHECK ((recorded_at IS NOT NULL) = (title IS NOT NULL) AND (recorded_at IS NOT NULL) = (description IS NOT NULL) AND (recorded_at IS NOT NULL) = (audience IS NOT NULL) AND (recorded_at IS NOT NULL OR seat_limit IS NULL))');
        DB::statement('DROP TABLE event_pictures');
        DB::statement('DROP TABLE event_age_lines');
        DB::statement('DROP TABLE event_category_links');
        DB::delete('DELETE FROM listed_items WHERE program_id IS NULL');
        DB::statement('ALTER TABLE listed_items DROP COLUMN session_id');
        DB::statement('ALTER TABLE listed_items ALTER COLUMN program_id SET NOT NULL');

        $settings = (int) DB::scalar('SELECT count(*) FROM settings WHERE name IN ('.implode(', ', array_fill(0, count(self::SETTINGS), '?')).')', array_keys(self::SETTINGS));
        $this->rewriteValues();
        // A grant made by completing a session: by itself, since the old value, class, is a program's type too.
        DB::statement('ALTER TABLE certification_grants DROP CONSTRAINT certification_grants_method');
        DB::update("UPDATE certification_grants SET method = 'session' WHERE method = 'class'");
        DB::statement("ALTER TABLE certification_grants ADD CONSTRAINT certification_grants_method CHECK (method IN ('session', 'hand', 'import'))");

        foreach (self::PERMISSIONS as $old => $new) {
            foreach (['role_permissions', 'certification_permissions'] as $table) {
                DB::update("UPDATE {$table} SET permission = ? WHERE permission = ?", [$new, $old]);
            }
            // An integration key holds its permissions as a list of keys.
            DB::update('UPDATE integration_keys SET permissions = replace(permissions::text, ?, ?)::jsonb WHERE permissions::text LIKE ?', ['"'.$old.'"', '"'.$new.'"', '%"'.$old.'"%']);
        }

        DB::delete("DELETE FROM idempotency_keys WHERE operation_id ~ '(Event|Course|Class|Registration|CheckIn|WalkIn|Waitlist|Purchase|TimeEntr|Review|Request|Categor|Pass|Listing|Program|Session|Item|NoShow|Instructor|Attendance)'");
        DB::statement('DELETE FROM cache');

        if (app()->runningInConsole() && ! app()->runningUnitTests()) {
            (new ConsoleOutput)->writeln("  Programs of type event made: {$made['programs']}. Sessions moved: {$made['sessions']}. Registrations moved: {$made['registrations']}. Pricing levels dropped: {$made['levels']}. Pricing levels copied from a latest session over: {$made['copied']}. Pay arrangements and shares dropped: {$made['pay']}. Settings renamed: {$settings}.");
        }
    }

    /**
     * Make a program of type event for each title of the sessions that name no program, from the latest
     * session of the title, and bring every session of the title to it.
     *
     * @return array{programs: int, sessions: int, registrations: int, levels: int, copied: int, pay: int} What it made, moved, copied and dropped.
     */
    private function makeEventPrograms(): array
    {
        // A public id as the code makes one: 22 characters of base 62 from 128 random bits.
        DB::statement(<<<'SQL'
            CREATE FUNCTION pg_temp.made_public_id() RETURNS text LANGUAGE sql VOLATILE AS $$
                SELECT substr('01234567', 1 + floor(random() * 8)::int, 1)
                    || string_agg(substr('0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz', 1 + floor(random() * 62)::int, 1), '')
                FROM generate_series(1, 21)
            $$
            SQL);
        DB::statement(<<<'SQL'
            CREATE TEMPORARY TABLE titled ON COMMIT DROP AS
            SELECT DISTINCT ON (title) title, id AS latest_id FROM sessions WHERE program_id IS NULL ORDER BY title, starts_at DESC, id DESC
            SQL);
        $facts = implode(', ', array_keys(self::EVENT_FACTS));
        $from = implode(', ', array_map(static fn (string $column): string => 'latest.'.$column, self::EVENT_FACTS));
        $programs = DB::affectingStatement(<<<SQL
            INSERT INTO programs (public_id, type, {$facts}, roster_type, roster_scope, reviews_asked, created_at, updated_at)
            SELECT pg_temp.made_public_id(), 'event', {$from}, 'standard', 'registered', false, now(), now()
            FROM titled JOIN sessions latest ON latest.id = titled.latest_id
            SQL);
        DB::statement('ALTER TABLE titled ADD COLUMN program_id bigint');
        DB::update("UPDATE titled SET program_id = programs.id FROM sessions latest, programs WHERE latest.id = titled.latest_id AND programs.type = 'event' AND programs.name = titled.title AND programs.created_at = now()");
        $sessions = DB::update('UPDATE sessions SET program_id = titled.program_id FROM titled WHERE sessions.program_id IS NULL AND sessions.title = titled.title');

        // The latest session's age lines, picture, levels and items become the program's, and the categories of every session of the title.
        DB::insert(<<<'SQL'
            INSERT INTO program_age_lines (public_id, program_id, from_age, line, created_at, updated_at)
            SELECT pg_temp.made_public_id(), titled.program_id, lines.from_age, lines.line, now(), now()
            FROM titled JOIN event_age_lines lines ON lines.event_id = titled.latest_id
            SQL);
        DB::insert(<<<'SQL'
            INSERT INTO program_categories (public_id, program_id, category_id, created_at, updated_at)
            SELECT pg_temp.made_public_id(), program_id, category_id, now(), now()
            FROM (SELECT DISTINCT titled.program_id, links.event_category_id AS category_id FROM titled JOIN sessions ON sessions.program_id = titled.program_id JOIN event_category_links links ON links.event_id = sessions.id) AS named
            SQL);
        DB::insert(<<<'SQL'
            INSERT INTO program_pictures (public_id, program_id, width, height, created_at, updated_at)
            SELECT pg_temp.made_public_id(), titled.program_id, pictures.width, pictures.height, now(), now()
            FROM titled JOIN event_pictures pictures ON pictures.event_id = titled.latest_id
            SQL);
        DB::update(<<<'SQL'
            UPDATE stored_files SET purpose = 'programPicture', owner_id = program_pictures.id
            FROM event_pictures, titled, program_pictures
            WHERE stored_files.purpose = 'eventPicture' AND stored_files.owner_id = event_pictures.id
                AND event_pictures.event_id = titled.latest_id AND program_pictures.program_id = titled.program_id
            SQL);
        DB::delete("DELETE FROM stored_files WHERE purpose = 'eventPicture'");
        // A latest session still to come gives the program its levels; one over or canceled keeps its own as its recorded copy, and the program takes copies of them.
        $latestOver = 'latest.canceled_at IS NOT NULL OR latest.ends_at <= now()';
        $copied = DB::affectingStatement(<<<SQL
            INSERT INTO pricing_levels (public_id, program_id, position, name, description, member_price_amount, member_price_currency, nonmember_price_amount, nonmember_price_currency,
                materials_fee_amount, materials_fee_currency, registration_limit, retired_at, seat_tax_class_key, seat_tax_class_advised_by, materials_fee_tax_class_key, materials_fee_tax_class_advised_by, created_at, updated_at)
            SELECT pg_temp.made_public_id(), titled.program_id, own.position, own.name, own.description, own.member_price_amount, own.member_price_currency, own.nonmember_price_amount, own.nonmember_price_currency,
                own.materials_fee_amount, own.materials_fee_currency, own.registration_limit, own.retired_at, own.seat_tax_class_key, own.seat_tax_class_advised_by, own.materials_fee_tax_class_key, own.materials_fee_tax_class_advised_by, now(), now()
            FROM titled JOIN sessions latest ON latest.id = titled.latest_id JOIN pricing_levels own ON own.session_id = latest.id
            WHERE {$latestOver}
            ORDER BY own.session_id, own.position, own.id
            SQL);
        DB::update(<<<SQL
            UPDATE pricing_levels SET program_id = titled.program_id, session_id = NULL
            FROM titled JOIN sessions latest ON latest.id = titled.latest_id
            WHERE pricing_levels.session_id = titled.latest_id AND NOT ({$latestOver})
            SQL);
        DB::update('UPDATE listed_items SET program_id = titled.program_id FROM titled WHERE listed_items.session_id = titled.latest_id');

        // A session over or canceled keeps its copies, recorded at its end; one still to come reads the program's.
        $over = 'sessions.program_id IN (SELECT program_id FROM titled) AND (sessions.canceled_at IS NOT NULL OR sessions.ends_at <= now())';
        $coming = 'sessions.program_id IN (SELECT program_id FROM titled) AND sessions.canceled_at IS NULL AND sessions.ends_at > now()';
        DB::update("UPDATE sessions SET recorded_at = COALESCE(recorded_at, ends_at) WHERE {$over}");
        DB::update("UPDATE sessions SET title = NULL, description = NULL, audience = NULL, seat_limit = NULL WHERE {$coming}");
        $registrations = 0;
        foreach (['registrations', 'session_purchase_seats', 'session_waitlist_entries'] as $table) {
            $registrations += DB::update(<<<SQL
                UPDATE {$table} SET pricing_level_id = COALESCE(
                    (SELECT moved.id FROM pricing_levels moved WHERE moved.program_id = sessions.program_id AND moved.position = own.position ORDER BY moved.id LIMIT 1),
                    (SELECT moved.id FROM pricing_levels moved WHERE moved.program_id = sessions.program_id ORDER BY moved.position, moved.id LIMIT 1))
                FROM pricing_levels own, sessions
                WHERE {$table}.pricing_level_id = own.id AND own.session_id = sessions.id AND {$coming}
                SQL);
        }
        foreach (['pricing_level_change_purchases', 'pricing_level_change_charges'] as $table) {
            foreach (['from_pricing_level_id', 'to_pricing_level_id'] as $column) {
                DB::update(<<<SQL
                    UPDATE {$table} SET {$column} = COALESCE(
                        (SELECT moved.id FROM pricing_levels moved WHERE moved.program_id = sessions.program_id AND moved.position = own.position ORDER BY moved.id LIMIT 1),
                        (SELECT moved.id FROM pricing_levels moved WHERE moved.program_id = sessions.program_id ORDER BY moved.position, moved.id LIMIT 1))
                    FROM pricing_levels own, sessions
                    WHERE {$table}.{$column} = own.id AND own.session_id = sessions.id AND {$coming}
                    SQL);
            }
        }
        $levels = DB::delete("DELETE FROM pricing_levels USING sessions WHERE pricing_levels.session_id = sessions.id AND {$coming}");

        // Pay is a class's: the pay arrangements and shares of the sessions of an event go.
        $titledSessions = 'session_id IN (SELECT sessions.id FROM sessions JOIN titled ON titled.program_id = sessions.program_id)';
        $pay = DB::delete("DELETE FROM session_pay_shares WHERE {$titledSessions}");
        $pay += DB::delete("DELETE FROM session_pay_arrangements WHERE {$titledSessions}");

        return ['programs' => $programs, 'sessions' => $sessions, 'registrations' => $registrations, 'levels' => $levels, 'copied' => $copied, 'pay' => $pay];
    }

    /**
     * Rewrite the names rows hold, and the check constraints that list them.
     */
    private function rewriteValues(): void
    {
        $pairs = [];
        foreach (self::VALUES as $columns) {
            foreach ($columns as $values) {
                foreach ($values as $old => $new) {
                    $pairs["'{$old}'::text"] = "'{$new}'::text";
                }
            }
        }
        // A check constraint that lists a renamed value is dropped before the rows change and made again with the new value after.
        $remade = [];
        foreach (DB::select("SELECT conrelid::regclass::text AS table_name, conname, pg_get_constraintdef(oid) AS definition FROM pg_constraint WHERE contype = 'c' AND connamespace = current_schema()::regnamespace") as $row) {
            $definition = strtr($row->definition, $pairs);
            if ($definition !== $row->definition) {
                DB::statement("ALTER TABLE {$row->table_name} DROP CONSTRAINT {$row->conname}");
                $remade[] = "ALTER TABLE {$row->table_name} ADD CONSTRAINT {$row->conname} {$definition}";
            }
        }
        foreach (self::VALUES as $table => $columns) {
            foreach ($columns as $column => $values) {
                foreach ($values as $old => $new) {
                    DB::update("UPDATE {$table} SET {$column} = ? WHERE {$column} = ?", [$new, $old]);
                }
            }
        }
        foreach ($remade as $statement) {
            DB::statement($statement);
        }

        // A reader's credential types, a webhook's chosen hooks and the settings of a rate limit class or a sequence.
        DB::update(<<<'SQL'
            UPDATE hardware SET credential_types = replace(credential_types::text, '"classPass"', '"sessionPass"')::jsonb WHERE credential_types::text LIKE '%"classPass"%'
            SQL);
        foreach (self::HOOKS as $old => $new) {
            DB::update('UPDATE webhook_subscriptions SET hooks = replace(hooks::text, ?, ?)::jsonb WHERE hooks::text LIKE ?', ['"'.$old.'"', '"'.$new.'"', '%"'.$old.'"%']);
        }
        foreach (self::RATE_LIMIT_SETTINGS as $old => $new) {
            DB::update('UPDATE settings SET name = ? || substr(name, ?) WHERE name LIKE ?', [$new, strlen($old) + 1, $old.'%']);
        }
        foreach (self::NOTIFICATIONS as $old => $new) {
            DB::update('UPDATE settings SET name = ? WHERE name = ?', [self::sequenceSetting($new), self::sequenceSetting($old)]);
        }
        foreach (self::PLACEHOLDERS as $old => $new) {
            DB::update('UPDATE notification_wordings SET subject = replace(subject, ?, ?), body = replace(body, ?, ?) WHERE subject LIKE ? OR body LIKE ?', [$old, $new, $old, $new, '%'.$old.'%', '%'.$old.'%']);
        }
        foreach (['saved_views', 'report_schedules'] as $table) {
            foreach (self::FILTERS as $old => $new) {
                DB::update("UPDATE {$table} SET parameters = jsonb_set(parameters #- ?::text[], ?::text[], parameters -> ?) WHERE jsonb_typeof(parameters) = 'object' AND jsonb_exists(parameters, ?)", ['{'.$old.'}', '{'.$new.'}', $old, $old]);
            }
            DB::update("UPDATE {$table} SET parameters = jsonb_set(parameters, '{type}', '\"event\"') WHERE jsonb_typeof(parameters) = 'object' AND parameters ->> 'type' = 'generalEvent'");
        }
    }

    /**
     * The name of the setting that holds a notification's sequence of steps, as the code names it.
     *
     * @param  string  $key  The notification's key.
     */
    private static function sequenceSetting(string $key): string
    {
        return 'sequenceSteps'.implode('', array_map(ucfirst(...), explode('.', $key)));
    }

    /**
     * Rename each constraint, then each index left, of the tables renamed or whose columns were, whose name
     * holds an old stem. A constraint's index takes its constraint's new name.
     */
    private function renameIndexesAndConstraints(): void
    {
        $tables = array_values(array_unique([...array_values(self::TABLES), ...array_keys(self::COLUMNS), 'event_pictures', 'event_age_lines', 'event_category_links']));
        $list = implode(', ', array_map(static fn (string $table): string => "'{$table}'", $tables));
        $rename = static fn (string $name): string => substr(str_replace(array_keys(self::STEMS), array_values(self::STEMS), $name), 0, 63);

        foreach (DB::select("SELECT conrelid::regclass::text AS table_name, conname FROM pg_constraint WHERE conrelid::regclass::text IN ({$list})") as $row) {
            $new = $rename($row->conname);
            if ($new !== $row->conname) {
                DB::statement("ALTER TABLE {$row->table_name} RENAME CONSTRAINT {$row->conname} TO {$new}");
            }
        }
        foreach (DB::select("SELECT tablename, indexname FROM pg_indexes WHERE schemaname = current_schema() AND tablename IN ({$list})") as $row) {
            $new = $rename($row->indexname);
            if ($new !== $row->indexname) {
                DB::statement("ALTER INDEX {$row->indexname} RENAME TO {$new}");
            }
        }
    }
};
